<?php
/**
 * Tests for directive K24 ITEM 4: two-course SDNB billing.
 *
 *   billed meals = max(mains, sides) for a two-course SDNB client
 *   (meals_clients.allowance_sides > 0), else mains. SDNB only, both
 *   pipelines. VAC unchanged. HST unchanged (actual taxable sides × side rate
 *   × HST rate).
 *
 *   - billed_meals(): the table cases, strict two_course === true, missing key.
 *   - get_phase2_billing_data(): two_course on every SDNB row (and never on a
 *     VAC row); basic_cents = billed meals × rate; HST unchanged; the
 *     has-attribution gate unchanged.
 *   - Both SDNB collectors select allowance_sides.
 *   - Legacy: a two-course row is ONE line (units = billed meals, rate =
 *     resolved rate, HST as today, contribution on it, no line 2); null only
 *     at 0 billed meals; main-only rows (and pre-K24 rows with no key) keep the
 *     two-line logic byte-identically.
 *   - Portal: the build sets bill_units; the serializer emits bill_units, else
 *     allocated_mains, skipping only a 0; the draft grand total equals the sum
 *     of the CSV rows; pre-K24 rows serialize byte-identically.
 *   - VAC: rows carry no two_course key and bill mains.
 *
 * Run: php tests/test-two-course-billing-k24.php
 */
if (!defined('ABSPATH')) { define('ABSPATH', dirname(__DIR__) . '/'); }
if (!defined('ARRAY_A')) { define('ARRAY_A', 'ARRAY_A'); }
ini_set('error_log', '/dev/null');
if (!function_exists('get_option')) { function get_option($name, $default = false) { return $default; } }
if (!function_exists('wp_json_encode')) { function wp_json_encode($d, $f = 0, $depth = 512) { return json_encode($d, $f, $depth); } }
if (!function_exists('get_userdata')) { function get_userdata($id) { return false; } }
if (!function_exists('wp_timezone')) { function wp_timezone() { return new DateTimeZone('America/Halifax'); } }

if (!class_exists('WC_Tax')) {
    class WC_Tax {
        public static function get_rates($tax_class = '') { return [['rate' => 15.0]]; }
        public static function find_rates($args = []) {
            $match = ($args['country'] ?? '') === 'CA' && ($args['state'] ?? '') === 'NB' && ($args['tax_class'] ?? '') === 'hst';
            return $match ? [1 => ['rate' => 15.0, 'label' => 'HST', 'shipping' => 'yes', 'compound' => 'no']] : [];
        }
    }
}
// The dirty-month pre-rebuild is not under test here.
class MealsDB_Allocation_Rebuilder {
    public function rebuild_for_invoice($m, $ids) {}
}

require_once __DIR__ . '/../includes/class-autoloader.php';
MealsDB_Autoloader::register(dirname(__DIR__) . '/');

/** Scripted wpdb: clients, allocation summaries and per-client rates. */
class wpdb {
    public $prefix = 'wp_';
    public $insert_id = 0;
    public $last_error = '';
    public array $queries = [];
    public array $clients = [];   // rows returned for a clients SELECT
    public array $summaries = []; // client_id => used_* row
    public array $rates = [];     // client_id => rate
    public function insert($t, $d, $f = null) { return 1; }
    public function prepare($q, ...$a) {
        if (count($a) === 1 && is_array($a[0])) { $a = $a[0]; }
        $i = 0;
        return preg_replace_callback('/%[ds]/', function ($m) use (&$i, $a) {
            $v = $a[$i] ?? ''; $i++;
            return $m[0] === '%s' ? "'" . addslashes((string) $v) . "'" : (string) (int) $v;
        }, $q);
    }
    public function get_results($q, $o = null) {
        $this->queries[] = $q;
        if (stripos($q, 'meals_client_allocations') !== false) {
            return array_map(static fn($cid, $s) => ['client_id' => $cid] + $s, array_keys($this->summaries), $this->summaries);
        }
        if (stripos($q, 'meals_clients') !== false) {
            return $this->clients;
        }
        return [];
    }
    public function get_row($q, $o = null) {
        if (stripos($q, 'meals_client_rates') !== false && preg_match('/client_id = (\d+)/', $q, $m)) {
            $r = $this->rates[(int) $m[1]] ?? null;
            return $r === null ? null : ['rate' => $r];
        }
        return null;
    }
    public function get_var($q) { return null; }
    public function get_col($q) { return []; }
}
$GLOBALS['wpdb'] = $wpdb = new wpdb();

$failures = []; $passed = 0;
function chk($got, $exp, string $label): void {
    global $failures, $passed;
    if ($got === $exp) { $passed++; return; }
    $failures[] = "$label: expected " . var_export($exp, true) . ' got ' . var_export($got, true);
}
function p2(array $client_rows, string $month = '2026-11'): array {
    $rm = new ReflectionMethod(MealsDB_Invoice_Generator::class, 'get_phase2_billing_data');
    $rm->setAccessible(true);
    return $rm->invoke(null, $client_rows, $month);
}

$G = 'MealsDB_Invoice_Generator';

// ===========================================================================
// billed_meals
// ===========================================================================
$row = static fn($tc, int $m, int $t, int $n) => ['two_course' => $tc, 'allocated_mains' => $m,
    'allocated_tax_sides' => $t, 'allocated_nontax_sides' => $n];
foreach ([
    // two_course, mains, tax, nontax => billed
    [true, 20, 20, 0, 20, 'two-course, mains = sides'],
    [true, 20, 10, 15, 25, 'two-course, more sides than mains (tax + nontax counted)'],
    [true, 25, 10, 5, 25, 'two-course, more mains than sides'],
    [true, 0, 3, 2, 5, 'two-course, sides only (0 mains, 5 sides) -> 5'],
    [true, 7, 0, 0, 7, 'two-course, mains only'],
    [true, 0, 0, 0, 0, 'two-course, nothing'],
    [false, 20, 10, 15, 20, 'main-only bills mains even with more sides'],
    [false, 0, 3, 2, 0, 'main-only, sides only -> 0'],
    [1, 20, 30, 0, 20, 'two_course must be strictly true (1)'],
    ['1', 20, 30, 0, 20, "two_course must be strictly true ('1')"],
] as [$tc, $m, $t, $n, $want, $label]) {
    chk($G::billed_meals($row($tc, $m, $t, $n)), $want, "billed_meals: $label");
}
chk($G::billed_meals(['allocated_mains' => 12, 'allocated_tax_sides' => 30]), 12, 'billed_meals: no two_course key -> mains');
chk($G::billed_meals([]), 0, 'billed_meals: empty row -> 0');

// ===========================================================================
// get_phase2_billing_data
// ===========================================================================
$wpdb->summaries = [
    1 => ['used_mains' => 20, 'used_sides' => 25, 'used_tax_sides' => 10, 'used_nontax_sides' => 15], // two-course, sides > mains
    2 => ['used_mains' => 20, 'used_sides' => 25, 'used_tax_sides' => 10, 'used_nontax_sides' => 15], // main-only, same counts
    3 => ['used_mains' => 0,  'used_sides' => 5,  'used_tax_sides' => 3,  'used_nontax_sides' => 2],  // two-course, sides only
    4 => ['used_mains' => 20, 'used_sides' => 25, 'used_tax_sides' => 10, 'used_nontax_sides' => 15], // veteran
    5 => ['used_mains' => 0,  'used_sides' => 0,  'used_tax_sides' => 0,  'used_nontax_sides' => 0],  // two-course, idle
];
$wpdb->rates = [1 => 14.66, 2 => 14.66, 3 => 14.66, 4 => 10.64, 5 => 14.66];
$base = ['wp_user_id' => 1, 'first_name' => 'A', 'last_name' => 'B', 'client_contribution' => '10.24', 'default_rate_id' => 9, 'delivery_area_zone' => 'M'];
$rows = p2([
    ['client_id' => 1, 'client_type' => 'SDNB', 'allowance_sides' => 30] + $base,
    ['client_id' => 2, 'client_type' => 'SDNB', 'allowance_sides' => 0] + $base,
    ['client_id' => 3, 'client_type' => 'SDNB', 'allowance_sides' => '20'] + $base,
    ['client_id' => 4, 'client_type' => 'Veteran', 'allowance_sides' => 30] + $base,
    ['client_id' => 5, 'client_type' => 'SDNB', 'allowance_sides' => 30] + $base,
    ['client_id' => 6, 'client_type' => 'SDNB', 'allowance_sides' => null] + $base,
]);
chk($rows[1]['two_course'] ?? null, true, 'phase2: allowance_sides > 0 -> two_course true');
chk($rows[2]['two_course'] ?? null, false, 'phase2: allowance_sides 0 -> two_course false');
chk($rows[3]['two_course'] ?? null, true, "phase2: allowance_sides '20' (string from DB) -> true");
chk(array_key_exists('two_course', $rows[4]), false, 'phase2: VAC row carries no two_course key');
chk($rows[1]['basic_cents'], 36650, 'phase2: two-course basic = 25 meals × 14.66');
chk($rows[2]['basic_cents'], 29320, 'phase2: main-only basic = 20 mains × 14.66 (unchanged)');
chk($rows[3]['basic_cents'], 7330, 'phase2: sides-only two-course basic = 5 × 14.66');
chk($rows[4]['basic_cents'], 21280, 'phase2: VAC basic = 20 mains × 10.64 (unchanged)');
// HST unchanged: 10 taxable sides × urban side rate × 15%, two-course or not.
$hst10 = MealsDB_Money::percent_of(MealsDB_Money::multiply(10, MealsDB_Operational_Constants::get_sdnb_side_rate(false)), 0.15);
chk([$rows[1]['tax_cents'], $rows[2]['tax_cents']], [$hst10, $hst10], 'phase2: HST = actual taxable sides, unchanged by two-course');
chk(isset($rows[5]), false, 'phase2: has-attribution gate unchanged (idle two-course client omitted)');
chk(isset($rows[6]), false, 'phase2: a client with no summary row is still omitted');

// Both SDNB collectors select allowance_sides.
$wpdb->queries = [];
$wpdb->clients = [];
$G::build_sdnb_legacy_draft_rows('M', '2026-11-01', '2026-11-30');
$G::build_sdnb_new_portal_draft_rows('2026-11-01', '2026-11-30');
$client_selects = array_values(array_filter($wpdb->queries, static fn($q) => stripos($q, '`wp_meals_clients`') !== false));
chk(count($client_selects), 2, 'collectors: both SDNB client SELECTs ran');
chk(count(array_filter($client_selects, static fn($q) => strpos($q, 'allowance_sides') !== false)), 2,
    'collectors: legacy and new-portal both select allowance_sides');

// Portal build sets bill_units.
$wpdb->clients = [
    ['client_id' => 1, 'client_type' => 'SDNB', 'allowance_sides' => 30, 'sdnb_service_request_id' => 'SR1'] + $base,
    ['client_id' => 2, 'client_type' => 'SDNB', 'allowance_sides' => 0, 'sdnb_service_request_id' => 'SR2'] + $base,
    ['client_id' => 3, 'client_type' => 'SDNB', 'allowance_sides' => 30, 'sdnb_service_request_id' => 'SR3'] + $base,
];
$portal = $G::build_sdnb_new_portal_draft_rows('2026-11-01', '2026-11-30');
chk([$portal[1]['bill_units'], $portal[2]['bill_units'], $portal[3]['bill_units']], [25, 20, 5],
    'portal build: bill_units = billed_meals (25 two-course, 20 main-only, 5 sides-only)');

// ===========================================================================
// Legacy pipeline
// ===========================================================================
$legacy_row = static fn(array $over) => array_merge([
    'client_id' => 1, 'wp_user_id' => 1, 'first_name' => 'Ann', 'last_name' => 'Lee', 'service_id' => '356029',
    'requisition_id' => 'R1', 'individual_id' => 'I1', 'delivery_area_zone' => 'M', 'resolved_rate' => 14.66,
    'contribution_cents' => 1024, 'allocated_mains' => 20, 'allocated_tax_sides' => 10, 'allocated_nontax_sides' => 15,
], $over);

$two = $G::recompute_sdnb_legacy_lines($legacy_row(['two_course' => true]));
chk(count($two), 1, 'legacy two-course: exactly one line (no line 2)');
chk([$two[0]['units'], $two[0]['rate'], $two[0]['basic_cost_cents']], [25, 14.66, 36650],
    'legacy two-course: units = billed meals at the resolved rate');
chk($two[0]['client_contribution_cents'], 1024, 'legacy two-course: contribution on the line');
chk($two[0]['tax_cents'], $hst10, 'legacy two-course: HST = actual taxable sides × side rate × HST (as today)');
chk($two[0]['line_total_cents'], 36650 + $hst10 - 1024, 'legacy two-course: line total = basic + tax − contribution');

$so = $G::recompute_sdnb_legacy_lines($legacy_row(['two_course' => true, 'allocated_mains' => 0, 'allocated_tax_sides' => 3, 'allocated_nontax_sides' => 2]));
chk([count($so), $so[0]['units'] ?? null], [1, 5], 'legacy two-course sides-only: one line, 5 units');
chk($G::recompute_sdnb_legacy_lines($legacy_row(['two_course' => true, 'allocated_mains' => 0, 'allocated_tax_sides' => 0, 'allocated_nontax_sides' => 0])),
    [], 'legacy two-course: null/[] only at 0 billed meals');
$more_mains = $G::recompute_sdnb_legacy_lines($legacy_row(['two_course' => true, 'allocated_mains' => 30]));
chk([count($more_mains), $more_mains[0]['units']], [1, 30], 'legacy two-course, more mains: one line, units = mains');

// Main-only rows: two_course false and a pre-K24 row (no key) give identical
// lines — the unchanged two-line split.
$pre  = $G::recompute_sdnb_legacy_lines($legacy_row([]));
$main = $G::recompute_sdnb_legacy_lines($legacy_row(['two_course' => false]));
chk($main, $pre, 'legacy main-only (two_course false) == pre-K24 row (no key)');
chk(count($pre), 2, 'legacy main-only with more sides than mains still splits into 2 lines');
chk([$pre[0]['units'], $pre[1]['units']], [20, 5], 'legacy main-only: line 1 = 20 mains, line 2 = 5 leftover sides');
chk($G::recompute_sdnb_legacy_lines($legacy_row(['allocated_mains' => 0, 'allocated_tax_sides' => 3, 'allocated_nontax_sides' => 2])),
    [], 'legacy main-only sides-only: still no line (pre-K24 behaviour)');

// Serializer: byte-identical for main-only/pre-K24 rows; header total equals
// the draft grand total.
$ctx = ['zone' => 'M', 'start_date' => '2026-11-01', 'end_date' => '2026-11-30'];
chk($G::serialize_sdnb_legacy([1 => $legacy_row(['two_course' => false])], $ctx),
    $G::serialize_sdnb_legacy([1 => $legacy_row([])], $ctx), 'legacy CSV: main-only row byte-identical to the pre-K24 row');
$mixed = [
    1 => $legacy_row(['two_course' => true]),
    2 => $legacy_row(['client_id' => 2, 'first_name' => 'Bo', 'two_course' => false]),
    3 => $legacy_row(['client_id' => 3, 'first_name' => 'Cy', 'two_course' => true, 'allocated_mains' => 0, 'allocated_tax_sides' => 3, 'allocated_nontax_sides' => 2]),
];
$csv   = $G::serialize_sdnb_legacy($mixed, $ctx);
$lines = explode("\n", $csv);
$data  = array_values(array_filter($lines, static fn($l) => strncmp($l, '3,', 2) === 0));
chk(count($data), 4, 'legacy CSV: 1 (two-course) + 2 (main-only) + 1 (sides-only) data lines');
$hdr = str_getcsv($lines[3]); // row 5: invoice metadata values
chk((int) $hdr[23], 4, 'legacy CSV: header line count matches');
chk(MealsDB_Money::to_cents($hdr[17]), $G::draft_grand_total_cents('sdnb_legacy', $mixed),
    'legacy: draft grand total = CSV header Total Invoice Amount');
chk(MealsDB_Money::to_cents($hdr[16]), $hst10 * 2 + MealsDB_Money::percent_of(MealsDB_Money::multiply(3, MealsDB_Operational_Constants::get_sdnb_side_rate(false)), 0.15),
    'legacy: header HST = actual taxable sides across clients (unchanged rule)');

// ===========================================================================
// Portal pipeline
// ===========================================================================
$prow = static fn(array $over) => array_merge([
    'client_id' => 1, 'first_name' => 'Ann', 'last_name' => 'Lee', 'sdnb_service_request_id' => 'SR1',
    'resolved_rate' => 14.66, 'contribution_cents' => 1024, 'tax_cents' => 672,
    'allocated_mains' => 20, 'allocated_tax_sides' => 10, 'allocated_nontax_sides' => 15,
], $over);
$units_of = static function (string $csv): array {
    $out = [];
    foreach (array_slice(explode("\n", $csv), 1) as $l) { $c = str_getcsv($l); $out[$c[2]] = $c[4]; }
    return $out;
};
chk($units_of($G::serialize_sdnb_new_portal([1 => $prow(['two_course' => true, 'bill_units' => 25])])), ['SR1' => '25'],
    'portal CSV: emits bill_units');
chk($G::serialize_sdnb_new_portal([1 => $prow(['two_course' => false, 'bill_units' => 20])]),
    $G::serialize_sdnb_new_portal([1 => $prow([])]), 'portal CSV: main-only K24 row byte-identical to the pre-K24 row');
chk($units_of($G::serialize_sdnb_new_portal([1 => $prow(['allocated_mains' => 0, 'bill_units' => 5])])), ['SR1' => '5'],
    'portal CSV: sides-only two-course row (0 mains, 5 units) is billed, not skipped');
chk($units_of($G::serialize_sdnb_new_portal([1 => $prow(['bill_units' => 0])])), [], 'portal CSV: skips a row only at 0 units');
chk($units_of($G::serialize_sdnb_new_portal([1 => $prow(['allocated_mains' => 0])])), [], 'portal CSV: pre-K24 0-mains row still skipped');

// Grand total = the sum of the CSV rows (units × rate + tax − contribution).
$pmixed = [
    1 => $prow(['two_course' => true, 'bill_units' => 25]),
    2 => $prow(['client_id' => 2, 'sdnb_service_request_id' => 'SR2', 'first_name' => 'Bo', 'two_course' => false, 'bill_units' => 20]),
    3 => $prow(['client_id' => 3, 'sdnb_service_request_id' => 'SR3', 'first_name' => 'Cy', 'allocated_mains' => 0, 'bill_units' => 5, 'tax_cents' => 0, 'contribution_cents' => 0]),
    4 => $prow(['client_id' => 4, 'sdnb_service_request_id' => 'SR4', 'first_name' => 'Di']), // pre-K24 row: 20 mains
    5 => $prow(['client_id' => 5, 'sdnb_service_request_id' => 'SR5', 'first_name' => 'Ed', 'bill_units' => 0]), // skipped
];
$sum = 0;
foreach (array_slice(explode("\n", $G::serialize_sdnb_new_portal($pmixed)), 1) as $l) {
    $c = str_getcsv($l);
    $sum += MealsDB_Money::multiply((int) $c[4], (float) $c[6])
        + ($c[17] === '' ? 0 : MealsDB_Money::to_cents($c[17]))
        - ($c[15] === '' ? 0 : MealsDB_Money::to_cents($c[15]));
}
chk($G::draft_grand_total_cents('sdnb_new_portal', $pmixed), $sum, 'portal: draft grand total = sum of the CSV rows');
chk($sum, (25 + 20 + 5 + 20) * 1466 + 672 * 3 - 1024 * 3, 'portal: CSV sum is the expected figure');
// A pre-K24 portal row with more sides than mains: the total is now the
// portal CSV's one row (20 × rate), no legacy line 2.
chk($G::draft_grand_total_cents('sdnb_new_portal', [4 => $prow([])]), 20 * 1466 + 672 - 1024,
    'portal: pre-K24 row total = its CSV row (no phantom line 2)');

// ===========================================================================
// VAC unchanged
// ===========================================================================
$vac = ['allocated_mains' => 20, 'allocated_tax_sides' => 10, 'allocated_nontax_sides' => 15, 'resolved_rate' => 10.64,
    'vac_side_rate' => 4.25, 'vac_coverage_rate' => 10.64, 'vac_hst_rate' => 0.15, 'info_mains_allowance' => 30];
$d = $G::compute_vac_row_derived($vac);
chk($d['vet_mains_cost_cents'], 21280, 'VAC: mains cost = 20 mains × rate (billed_meals not applied)');
chk($G::draft_grand_total_cents('vac', [1 => $vac]), (int) $d['vac_total_cents'], 'VAC: grand total unchanged path');

// ===========================================================================
// Draft grid + edit endpoint
// ===========================================================================
if (!function_exists('__'))          { function __($t, $d = null) { return $t; } }
if (!function_exists('esc_attr'))    { function esc_attr($t) { return htmlspecialchars((string) $t, ENT_QUOTES); } }
if (!function_exists('esc_html'))    { function esc_html($t) { return htmlspecialchars((string) $t, ENT_QUOTES); } }
if (!function_exists('esc_html__'))  { function esc_html__($t, $d = null) { return $t; } }
$classify = new ReflectionMethod('MealsDB_Ajax_Invoice_Draft', 'classify_field');
$classify->setAccessible(true);
chk($classify->invoke(null, 'bill_units'), 'count', 'edit endpoint: bill_units validates as a count');
chk($classify->invoke(null, 'tax_cents'), 'money', 'edit endpoint: tax_cents still money');

$cell = new ReflectionMethod('MealsDB_Invoice_Draft_Page', 'render_curated_cell');
$cell->setAccessible(true);
$units_col = array_values(array_filter(MealsDB_Invoice_Draft_Page::column_map('sdnb_new_portal'),
    static fn($c) => $c['field'] === 'bill_units'))[0];
$render = static function (array $row) use ($cell, $units_col): string {
    ob_start();
    $cell->invoke(null, '1', $units_col, $row, $row, [], true);
    return (string) ob_get_clean();
};
$html = $render(['allocated_mains' => 20, 'bill_units' => 25]);
chk(strpos($html, 'data-field="bill_units"') !== false && strpos($html, 'value="25"') !== false, true,
    'grid: a K24 row shows and edits bill_units');
$html = $render(['allocated_mains' => 20]);
chk(strpos($html, 'data-field="allocated_mains"') !== false && strpos($html, 'value="20"') !== false, true,
    'grid: a pre-K24 row (no bill_units) shows and edits allocated_mains');

echo 'Ran ' . ($passed + count($failures)) . " checks: {$passed} passed, " . count($failures) . " failed\n";
foreach ($failures as $f) { echo "FAIL: {$f}\n"; }
exit($failures === [] ? 0 : 1);
