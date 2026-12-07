<?php
/**
 * Shared fixture for the slip-batch tests (directive K25):
 *   tests/test-slip-batch.php, tests/test-ajax-slip-batch.php,
 *   tests/test-slip-batch-k25.php.
 *
 * Provides, all in memory:
 *   - WP function stubs + control globals (NONCE_OK / CAP_OK / RL_OK / JSON /
 *     AUDIT);
 *   - an order "world" ($GLOBALS['SLIP_WORLD']) and world-backed stand-ins for
 *     the two data-layer classes the PDF generator reads through
 *     (MealsDB_WC_Order_Query, MealsDB_Delivery_Slip_Generator), so the REAL
 *     MealsDB_Slip_PDF_Generator, MealsDB_Slip_Batch, MealsDB_Encryption and
 *     MealsDB_Ajax_Slip_Batch can be driven end to end;
 *   - SlipFakeWpdb: the meals_slip_batches table, the cascade DELETE, the
 *     weekend-children query and GET_LOCK / RELEASE_LOCK.
 *
 * The world's LIVE selection is deliberately simple — an order is on the slip
 * for a date when its client is active in the zone, its status is not
 * excluded, and its `delivery_date` (the _delivery_date meta) equals the date.
 * The real occurrence/override selection has its own tests; what K25 needs
 * from "live" is only that it can CHANGE between runs.
 *
 * A test that wants a stub MealsDB_Slip_PDF_Generator must declare it BEFORE
 * including this file (the autoloader then never loads the real one).
 */
if (!defined('ABSPATH')) { define('ABSPATH', dirname(__DIR__, 2) . '/'); }
if (!defined('ARRAY_A')) { define('ARRAY_A', 'ARRAY_A'); }
if (!defined('OBJECT'))  { define('OBJECT', 'OBJECT'); }

$GLOBALS['NONCE_OK'] = true;
$GLOBALS['CAP_OK']   = true;
$GLOBALS['RL_OK']    = true;
$GLOBALS['JSON']     = null;
$GLOBALS['AUDIT']    = [];
$GLOBALS['TEST_OPTIONS'] = [
    'mealsdb_settings' => ['encryption_key' => 'base64:' . base64_encode(str_repeat('k', 32))],
    'mealsdb_zone_delivery_schedule' => ['Moncton Downtown' => ['day' => 'Wednesday']],
];
$GLOBALS['SLIP_WORLD'] = ['clients' => [], 'orders' => []];

/** Thrown by the wp_die stub so a download handler can be driven in-process. */
class SlipTestDie extends Exception {}

// ---- WP stubs -----------------------------------------------------------
if (!function_exists('get_option')) { function get_option($n, $d = false) { return $GLOBALS['TEST_OPTIONS'][$n] ?? $d; } }
if (!function_exists('wp_json_encode')) { function wp_json_encode($d, $o = 0, $p = 512) { return json_encode($d, $o, $p); } }
if (!function_exists('get_current_user_id')) { function get_current_user_id(): int { return 7; } }
if (!function_exists('trailingslashit')) { function trailingslashit($s) { return rtrim((string) $s, '/\\') . '/'; } }
if (!function_exists('__')) { function __($t, $d = null) { return $t; } }
if (!function_exists('esc_html__')) { function esc_html__($t, $d = null) { return $t; } }
if (!function_exists('wp_unslash')) { function wp_unslash($v) { return is_string($v) ? stripslashes($v) : $v; } }
if (!function_exists('sanitize_text_field')) { function sanitize_text_field($v) { return is_string($v) ? trim($v) : $v; } }
if (!function_exists('absint')) { function absint($v) { return abs((int) $v); } }
if (!function_exists('check_ajax_referer')) { function check_ajax_referer($a, $n = false, $d = true) { return (bool) $GLOBALS['NONCE_OK']; } }
if (!function_exists('wp_verify_nonce')) { function wp_verify_nonce($n, $a = -1) { return (bool) $GLOBALS['NONCE_OK']; } }
if (!function_exists('current_user_can')) { function current_user_can($c) { return (bool) $GLOBALS['CAP_OK']; } }
if (!function_exists('wp_send_json_success')) {
    function wp_send_json_success($d = null, $s = null) { $GLOBALS['JSON'] = ['type' => 'success', 'data' => $d, 'status' => $s]; }
}
if (!function_exists('wp_send_json_error')) {
    function wp_send_json_error($d = null, $s = null) { $GLOBALS['JSON'] = ['type' => 'error', 'data' => $d, 'status' => $s]; }
}
if (!function_exists('wp_die')) { function wp_die($m = '', $t = '', $a = []) { throw new SlipTestDie((string) $m); } }
// Site timezone = the operation's (America/Halifax), as on the live site.
if (!function_exists('wp_timezone')) { function wp_timezone() { return new DateTimeZone('America/Halifax'); } }
if (!function_exists('add_action')) { function add_action() { return true; } }
if (!function_exists('add_query_arg')) { function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); } }
if (!function_exists('admin_url')) { function admin_url($p = '') { return 'http://t/wp-admin/' . $p; } }
if (!function_exists('wp_create_nonce')) { function wp_create_nonce($a = '') { return 'nonce'; } }

// ---- collaborators stubbed BEFORE the autoloader ------------------------
class MealsDB_Rate_Limiter {
    public static function check_rate_limit(string $b, ?int $u = null): bool { return (bool) $GLOBALS['RL_OK']; }
}
class MealsDB_Logger {
    public static function log($action, $id, $field, $old, $new, $src = 'mealsdb') {
        $GLOBALS['AUDIT'][] = compact('action', 'id', 'field', 'old', 'new');
    }
    public static function error($m) { $GLOBALS['SLIP_ERRORS'][] = (string) $m; }
    public static function sanitize_for_log($m) { return (string) $m; }
    public static function sensitive_fields(): array { return []; }
}

/** Order statuses the world's live selection excludes (reprints ignore this). */
const SLIP_WORLD_EXCLUDED_STATUSES = ['wc-cancelled', 'wc-on-hold', 'wc-failed', 'wc-refunded', 'wc-pending'];

class MealsDB_WC_Order_Query {
    public function __construct($wpdb = null) {}
}

class MealsDB_Delivery_Slip_Generator {
    public function __construct($q = null) {}

    private function clients_in_zones(array $zones): array {
        $out = [];
        foreach ($GLOBALS['SLIP_WORLD']['clients'] as $uid => $c) {
            if (!empty($c['active']) && in_array((string) $c['delivery_area_name'], $zones, true)) {
                $out[(int) $uid] = $c;
            }
        }
        return $out;
    }
    public function get_clients_for_zones(array $zone_names): array { return $this->clients_in_zones($zone_names); }
    public function get_clients_for_zones_driver(array $zone_names): array { return $this->clients_in_zones($zone_names); }

    /** By-ID client load: no zone, no active filter. */
    public function get_clients_for_user_ids_driver(array $wp_user_ids): array {
        $out = [];
        foreach ($wp_user_ids as $uid) {
            if (isset($GLOBALS['SLIP_WORLD']['clients'][(int) $uid])) {
                $out[(int) $uid] = $GLOBALS['SLIP_WORLD']['clients'][(int) $uid];
            }
        }
        return $out;
    }

    /** The LIVE selection (see file header for the simplified rule). */
    public function get_orders_for_delivery_range(array $clients, string $start_date, string $end_date): array {
        $rows = [];
        foreach ($GLOBALS['SLIP_WORLD']['orders'] as $o) {
            if (!isset($clients[(int) $o['wp_user_id']])) { continue; }
            if (in_array((string) $o['status'], SLIP_WORLD_EXCLUDED_STATUSES, true)) { continue; }
            $d = (string) ($o['delivery_date'] ?? '');
            if ($d === '' || $d < $start_date || $d > $end_date) { continue; }
            $rows[] = $o;
        }
        usort($rows, static function ($a, $b) {
            return [$a['date_created_gmt'], $a['order_id']] <=> [$b['date_created_gmt'], $b['order_id']];
        });
        return $rows;
    }

    /** By-ID order load: no status / date / zone filter, input order kept. */
    public function get_orders_by_ids(array $order_ids): array {
        $rows = [];
        foreach ($order_ids as $oid) {
            if (isset($GLOBALS['SLIP_WORLD']['orders'][(int) $oid])) {
                $rows[] = $GLOBALS['SLIP_WORLD']['orders'][(int) $oid];
            }
        }
        return $rows;
    }

    public function get_order_meta_map(array $order_ids, string $meta_key): array {
        $map = [];
        if ($meta_key !== '_mealsdb_wallclock_created') { return $map; }
        foreach ($order_ids as $oid) {
            $w = (string) ($GLOBALS['SLIP_WORLD']['orders'][(int) $oid]['wallclock'] ?? '');
            if ($w !== '') { $map[(int) $oid] = $w; }
        }
        return $map;
    }
}

// ---- WC_Order stand-in (reads the world) --------------------------------
if (!class_exists('WC_Order')) {
    class WC_Order {
        public int $id;
        public function __construct(int $id) { $this->id = $id; }
        private function row(): array { return $GLOBALS['SLIP_WORLD']['orders'][$this->id] ?? []; }
        public function get_subtotal(): float { return 0.0; }
        public function get_total_tax(): float { return 0.0; }
        public function get_total(): float { return 0.0; }
        public function get_payment_method(): string { return 'cash'; }
        public function get_customer_note(): string { return (string) ($this->row()['note'] ?? ''); }
        public function get_meta($key, $single = false) {
            return $key === '_delivery_date' ? (string) ($this->row()['delivery_date'] ?? '') : '';
        }
        public function get_order_number(): string { return (string) $this->id; }
    }
}
if (!function_exists('wc_get_order')) {
    function wc_get_order($id) {
        $id = (int) $id;
        return isset($GLOBALS['SLIP_WORLD']['orders'][$id]) ? new WC_Order($id) : null;
    }
}

require_once dirname(__DIR__, 2) . '/includes/class-autoloader.php';
MealsDB_Autoloader::register(dirname(__DIR__, 2) . '/');

if (!class_exists('wpdb')) { class wpdb {} }

class SlipFakeWpdb extends wpdb {
    public $prefix = 'wp_';
    public $postmeta = 'wp_postmeta';
    public $insert_id = 0;
    public $last_error = '';
    /** @var array<int,array> meals_slip_batches rows, keyed by batch_id */
    public array $rows = [];
    /** @var array<int,array> rows written to any other table (event log etc.) */
    public array $other_inserts = [];
    /** Lock names held by "another request" — GET_LOCK on these returns 0. */
    public array $foreign_locks = [];
    /** Lock names this connection holds. */
    public array $held_locks = [];
    /** Every GET_LOCK / RELEASE_LOCK seen, in order. */
    public array $lock_log = [];
    private int $next_id = 1;

    public function prepare($q, ...$a) {
        if (count($a) === 1 && is_array($a[0])) { $a = $a[0]; }
        $i = 0;
        return preg_replace_callback('/%[ds]/', function ($m) use (&$i, $a) {
            $v = $a[$i] ?? ''; $i++;
            return $m[0] === '%s' ? "'" . addslashes((string) $v) . "'" : (string) (int) $v;
        }, $q);
    }

    public function insert($t, $d, $f = null) {
        if (strpos($t, 'meals_slip_batches') === false) {
            $this->other_inserts[] = ['table' => $t, 'data' => $d];
            return 1;
        }
        $id = $this->next_id++;
        $d['batch_id'] = $id;
        $this->rows[$id] = $d;
        $this->insert_id = $id;
        return 1;
    }

    public function get_row($q, $o = null) {
        if (stripos($q, 'meals_slip_batches') !== false && preg_match('/batch_id = (\d+)/', $q, $m)) {
            return $this->rows[(int) $m[1]] ?? null;
        }
        return null;
    }

    public function get_results($q, $o = null) {
        if (stripos($q, 'meals_slip_batches') === false) { return []; }

        // find_weekend_children(): oldest first, meta only.
        if (preg_match("/parent_batch_id = (\d+) AND batch_type = 'weekend'/", $q, $m)) {
            $out = [];
            foreach ($this->rows as $r) {
                if ((int) ($r['parent_batch_id'] ?? 0) === (int) $m[1] && ($r['batch_type'] ?? '') === 'weekend') {
                    unset($r['doc4_payload']);
                    $out[] = $r;
                }
            }
            usort($out, static function ($a, $b) {
                return [$a['created_at'], $a['batch_id']] <=> [$b['created_at'], $b['batch_id']];
            });
            return $out;
        }

        // list_batches(): optional status / zone filters, meta only.
        $st = preg_match("/status = '([^']*)'/", $q, $m1) ? $m1[1] : null;
        $zn = preg_match("/zone_name = '([^']*)'/", $q, $m2) ? $m2[1] : null;
        $out = [];
        foreach ($this->rows as $r) {
            if ($st !== null && (string) ($r['status'] ?? '') !== $st) { continue; }
            if ($zn !== null && (string) ($r['zone_name'] ?? '') !== $zn) { continue; }
            unset($r['doc4_payload']);
            $out[] = $r;
        }
        return $out;
    }

    /** The cascade DELETE issued by MealsDB_Slip_Batch::cancel(). */
    public function query($q) {
        if (stripos($q, 'DELETE FROM') === false || stripos($q, 'meals_slip_batches') === false) { return 0; }
        if (!preg_match('/batch_id = (\d+) OR \(parent_batch_id = (\d+)/', $q, $m)) { return false; }
        $n = 0;
        foreach ($this->rows as $id => $r) {
            $is_child = (int) ($r['parent_batch_id'] ?? 0) === (int) $m[2] && ($r['batch_type'] ?? '') === 'weekend';
            if ($id === (int) $m[1] || $is_child) { unset($this->rows[$id]); $n++; }
        }
        return $n;
    }

    public function get_var($q, $x = 0, $y = 0) {
        if (preg_match("/GET_LOCK\('([^']+)', (\d+)\)/", $q, $m)) {
            $this->lock_log[] = 'get:' . $m[1];
            if (in_array($m[1], $this->foreign_locks, true)) { return '0'; }
            $this->held_locks[$m[1]] = true;
            return '1';
        }
        if (preg_match("/RELEASE_LOCK\('([^']+)'\)/", $q, $m)) {
            $this->lock_log[] = 'release:' . $m[1];
            unset($this->held_locks[$m[1]]);
            return '1';
        }
        return null;
    }
}

// ---- helpers ------------------------------------------------------------
function slip_reset_env(): SlipFakeWpdb {
    $GLOBALS['NONCE_OK'] = true; $GLOBALS['CAP_OK'] = true; $GLOBALS['RL_OK'] = true;
    $GLOBALS['JSON'] = null; $GLOBALS['AUDIT'] = []; $GLOBALS['SLIP_ERRORS'] = [];
    $_POST = []; $_FILES = []; $_REQUEST = [];
    $GLOBALS['SLIP_WORLD'] = ['clients' => [], 'orders' => []];
    $w = new SlipFakeWpdb();
    $GLOBALS['wpdb'] = $w;
    return $w;
}

function slip_world_client(int $uid, string $initials, string $zone = 'Moncton Downtown'): void {
    $GLOBALS['SLIP_WORLD']['clients'][$uid] = [
        'client_id' => $uid, 'wp_user_id' => $uid, 'active' => 1,
        'delivery_initials' => $initials, 'delivery_area_zone' => 'M', 'delivery_area_name' => $zone,
        'delivery_city' => 'Moncton', 'delivery_street_name' => $uid . ' Main St',
        'first_name' => 'First' . $uid, 'last_name' => 'Last' . $uid, 'client_phone_1' => '506-555-' . $uid,
        'delivery_fee' => 0, 'client_contribution' => 0, 'payment_method' => 'cash', 'client_type' => 'Private',
        'delivery_postal_code' => 'E1C 1A1', 'client_phone_2' => '', 'alternate_contact_name' => '',
        'alternate_contact_phone_1' => '', 'alternate_contact_phone_2' => '',
        'delivery_day' => 'wednesday', 'delivery_frequency' => 'weekly',
    ];
}

/**
 * @param string $created   date_created_gmt (UTC)
 * @param string $wallclock _mealsdb_wallclock_created ('' = meta absent)
 */
function slip_world_order(int $id, int $uid, string $delivery_date, string $created, string $wallclock = '', int $item_count = 2, string $status = 'wc-processing'): void {
    $items = [];
    for ($i = 1; $i <= $item_count; $i++) {
        $items[] = ['order_id' => $id, 'wc_product_id' => 1000 + $i, 'quantity' => 1, 'order_item_name' => 'Meal ' . $i];
    }
    $GLOBALS['SLIP_WORLD']['orders'][$id] = [
        'order_id' => $id, 'wp_user_id' => $uid, 'status' => $status,
        'date_created_gmt' => $created, 'delivery_date' => $delivery_date,
        'wallclock' => $wallclock, 'note' => '', 'items' => $items,
    ];
}

/** A doc 4 snapshot entry carrying only what MealsDB_Slip_Batch needs. */
function slip_entry(int $order_id, string $initials = 'AAA', bool $hold = false): array {
    return ['order_id' => $order_id, 'order_number' => '#' . $order_id, 'initials' => $initials,
            'take_from_hold' => $hold, 'client_name' => 'Client ' . $order_id];
}

/**
 * Insert a LEGACY (payload schema 1, pre-K25) batch row directly — exactly the
 * shape the old create() wrote: no order_ids, no order_id on the entries.
 */
function slip_insert_legacy_batch(string $zone, string $date, array $orders, string $type = 'full', int $parent = 0, string $created_at = '2026-09-04 14:30:00'): int {
    global $wpdb;
    $encoded = MealsDB_Encryption::encode_payload(['schema' => 1, 'orders' => array_values($orders)]);
    $wpdb->insert(MealsDB_DB::get_table_name(MealsDB_Tables::SLIP_BATCHES), [
        'zone_name' => $zone, 'delivery_date' => $date, 'order_count' => count($orders),
        'doc4_payload' => $encoded, 'status' => 'generated', 'batch_type' => $type,
        'parent_batch_id' => $parent > 0 ? $parent : null, 'created_by' => 7,
        'created_at' => $created_at, 'updated_at' => $created_at,
    ]);
    return (int) $wpdb->insert_id;
}

$GLOBALS['SLIP_FAILURES'] = []; $GLOBALS['SLIP_PASSED'] = 0;
function chk($got, $exp, $label) {
    if ($got === $exp) { $GLOBALS['SLIP_PASSED']++; return; }
    $GLOBALS['SLIP_FAILURES'][] = "$label: expected " . var_export($exp, true) . " got " . var_export($got, true);
}
function chk_true($c, $l) { chk((bool) $c, true, $l); }
function jtype() { return $GLOBALS['JSON']['type'] ?? null; }
function jdata() { return $GLOBALS['JSON']['data'] ?? null; }
function slip_finish(string $title): void {
    echo "\n=== {$title} ===\n";
    if (empty($GLOBALS['SLIP_FAILURES'])) { echo "PASS — {$GLOBALS['SLIP_PASSED']} checks\n"; exit(0); }
    echo "FAIL — {$GLOBALS['SLIP_PASSED']} passed, " . count($GLOBALS['SLIP_FAILURES']) . " failed:\n";
    foreach ($GLOBALS['SLIP_FAILURES'] as $f) { echo "  - $f\n"; }
    exit(1);
}
