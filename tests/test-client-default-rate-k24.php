<?php
/**
 * Tests for directive K24 ITEM 2: the client's default rate, visible and
 * editable in the client editor.
 *
 *   - Validation matrix (evaluate_default_rate_input + validate()): unchanged,
 *     valid change, 3 decimals, below min, above max, cleared, non-numeric.
 *   - MealsDB_Client_Rates::set_default_rate(): update IN PLACE keeps rate_id;
 *     create when unrated sets is_default + default_rate_id; Private refused;
 *     out-of-window refused; audit row written; DB failure -> event `failed`.
 *   - save() (add): client first, then rate; a failed rate write leaves the
 *     client saved with an error message. update() (edit): the same, and an
 *     invalid rate rejects the whole save before anything is written.
 *   - Draft notice: distinct billing months of status='draft' drafts in the
 *     client type's pipelines only.
 *   - resolve_rate_for_order() returns the new rate after an edit.
 *   - Program fallback helper shown beside a blank field matches billing.
 *
 * Run: php tests/test-client-default-rate-k24.php
 */
if (!defined('ABSPATH')) { define('ABSPATH', dirname(__DIR__) . '/'); }
if (!defined('ARRAY_A')) { define('ARRAY_A', 'ARRAY_A'); }
if (!defined('OBJECT'))  { define('OBJECT', 'OBJECT'); }
if (!defined('MEALS_DB_KEY')) { define('MEALS_DB_KEY', 'base64:' . base64_encode(str_repeat('k', 32))); }

require_once __DIR__ . '/../includes/class-autoloader.php';
MealsDB_Autoloader::register(dirname(__DIR__) . '/');

function __($t, $d = 'default') { return $t; }
function apply_filters($t, $v) { return $v; }
function wp_unslash($v) { return $v; }
function is_user_logged_in() { return true; }
function current_user_can($c) { return (bool) ($GLOBALS['cap_ok'] ?? true); }
function get_current_user_id() { return 9; }
function sanitize_email($v) { return trim((string) $v); }
function sanitize_text_field($v) { return trim(preg_replace('/\s{2,}/', ' ', preg_replace('/[\r\n\t]+/', ' ', (string) $v))); }
function sanitize_textarea_field($v) { return trim((string) $v); }
function current_time($type, $gmt = 0) { return $type === 'Y-m-d' ? '2026-12-07' : '2026-12-07 10:00:00'; }
function wp_json_encode($v, $f = 0, $d = 512) { return json_encode($v, $f, $d); }
function get_option($k, $d = false) {
    if ($k === 'mealsdb_zone_delivery_schedule') { return ['Zone 1' => ['day' => 'Wednesday', 'label' => '']]; }
    return $d;
}
class WP_User { public $ID = 0; }
function get_userdata($id) { $u = new WP_User(); $u->ID = (int) $id; return (int) $id > 0 ? $u : false; }

/**
 * In-memory $wpdb: meals_clients, meals_client_rates, meals_invoice_drafts,
 * the audit log and the event log. prepare() substitutes the arguments (so
 * callers that treat the result as a string still work) and remembers them.
 */
class wpdb {
    public $prefix = 'wp_'; public $insert_id = 0; public $last_error = '';
    public array $clients = []; public array $rates = []; public array $drafts = [];
    public array $audit = []; public array $events = [];
    public bool $fail_rate_write = false; public bool $fail_rate_read = false; public bool $fail_client_update = false;
    private array $prep = []; private int $next_client = 100; private int $next_rate = 1;

    public function prepare($sql, ...$args) {
        if (count($args) === 1 && is_array($args[0])) { $args = $args[0]; }
        $i = 0;
        $out = preg_replace_callback('/%[dsf]/', static function ($m) use (&$i, $args) {
            $v = $args[$i++] ?? null;
            return $m[0] === '%s' ? "'" . addslashes((string) $v) . "'" : (string) $v;
        }, str_replace('%%', '%', $sql));
        $this->prep[$out] = [$sql, $args];
        return $out;
    }
    private function parts($q): array { return $this->prep[$q] ?? [(string) $q, []]; }
    private function default_rate(int $cid): ?array {
        foreach ($this->rates as $r) { if ((int) $r['client_id'] === $cid && (int) $r['is_default'] === 1) { return $r; } }
        return null;
    }
    public function client(int $cid): ?array {
        foreach ($this->clients as $c) { if ((int) $c['client_id'] === $cid) { return $c; } }
        return null;
    }
    public function seed_client(int $cid, string $type, ?int $default_rate_id = null): void {
        $this->clients[] = ['client_id' => $cid, 'client_type' => $type, 'default_rate_id' => $default_rate_id, 'wp_user_id' => 500 + $cid];
    }
    public function seed_rate(int $cid, string $rate, int $is_default = 1, string $label = 'Standard'): int {
        $id = $this->next_rate++;
        $this->rates[$id] = ['rate_id' => $id, 'client_id' => $cid, 'label' => $label, 'rate' => $rate, 'is_default' => $is_default, 'effective_date' => '2026-01-01'];
        return $id;
    }

    public function get_var($q) {
        [$sql, $args] = $this->parts($q);
        $this->last_error = '';
        if (stripos($sql, 'information_schema') !== false) { return 1; }
        if (strpos($sql, 'SELECT client_type FROM') !== false) { return $this->client((int) $args[0])['client_type'] ?? null; }
        return null;
    }
    public function get_row($q, $o = null) {
        [$sql, $args] = $this->parts($q);
        $this->last_error = '';
        if (strpos($sql, 'SELECT rate_id, rate FROM') !== false) {
            if ($this->fail_rate_read) { $this->last_error = 'forced read failure'; return null; }
            $r = $this->default_rate((int) $args[0]);
            return $r === null ? null : ['rate_id' => $r['rate_id'], 'rate' => $r['rate']];
        }
        if (strpos($sql, 'SELECT client_id, client_type, default_rate_id FROM') !== false) {
            return $this->client((int) $args[0]);
        }
        if (strpos($sql, 'SELECT rate FROM') !== false) {
            if (strpos($sql, 'rate_id = %d') !== false) {
                $r = $this->rates[(int) $args[0]] ?? null;
                return ($r !== null && (int) $r['client_id'] === (int) $args[1]) ? ['rate' => $r['rate']] : null;
            }
            $r = $this->default_rate((int) $args[0]);
            return $r === null ? null : ['rate' => $r['rate']];
        }
        return null;
    }
    public function get_col($q) {
        [$sql, $args] = $this->parts($q);
        if (strpos($sql, 'SELECT DISTINCT billing_month') !== false) {
            $m = [];
            foreach ($this->drafts as $d) {
                if ($d['status'] === 'draft' && in_array($d['pipeline'], $args, true)) { $m[$d['billing_month']] = true; }
            }
            $m = array_keys($m); sort($m);
            return $m;
        }
        return [];
    }
    public function get_results($q, $o = null) { return []; }
    public function insert($table, $data, $f = null) {
        $this->last_error = '';
        if (strpos($table, 'meals_event_log') !== false) { $this->events[] = $data; $this->insert_id = 9000 + count($this->events); return 1; }
        if (strpos($table, 'meals_client_rates') !== false) {
            if ($this->fail_rate_write) { $this->last_error = 'forced write failure'; return false; }
            $id = $this->next_rate++;
            $this->rates[$id] = $data + ['rate_id' => $id];
            $this->insert_id = $id;
            return 1;
        }
        if (strpos($table, 'meals_clients') !== false) {
            $id = $this->next_client++;
            $this->clients[] = $data + ['client_id' => $id, 'default_rate_id' => null];
            $this->insert_id = $id;
            return 1;
        }
        return 1;
    }
    public function update($table, $data, $where, $f = null, $wf = null) {
        $this->last_error = '';
        if (strpos($table, 'meals_client_rates') !== false) {
            if ($this->fail_rate_write) { $this->last_error = 'forced write failure'; return false; }
            $id = (int) $where['rate_id'];
            if (!isset($this->rates[$id]) || (int) $this->rates[$id]['client_id'] !== (int) $where['client_id']) { return 0; }
            $this->rates[$id] = array_merge($this->rates[$id], $data);
            return 1;
        }
        if (strpos($table, 'meals_clients') !== false) {
            if ($this->fail_client_update) { $this->last_error = 'forced client update failure'; return false; }
            foreach ($this->clients as &$c) {
                if ((int) $c['client_id'] === (int) $where['client_id']) { $c = array_merge($c, $data); }
            }
            unset($c);
            return 1;
        }
        return 1;
    }
    public function query($q) {
        [$sql, $args] = $this->parts($q);
        if (strpos($sql, 'meals_audit_log') !== false) {
            $this->audit[] = ['action' => $args[1], 'target_id' => (int) $args[2], 'field' => $args[3],
                'old' => $args[4], 'new' => $args[5], 'source' => $args[6]];
            return 1;
        }
        return 0;
    }
    public function _real_escape($v) { return addslashes((string) $v); }
}

$failures = []; $passed = 0;
function chk(bool $cond, string $label): void {
    global $failures, $passed;
    if ($cond) { $passed++; return; }
    $failures[] = $label;
}
function fresh(): wpdb { $db = new wpdb(); $GLOBALS['wpdb'] = $db; return $db; }
function event_names(wpdb $db): array { return array_column($db->events, 'event'); }

// Skip the deterministic-index DDL probe (not under test).
$flag = new ReflectionProperty('MealsDB_Client_Form', 'indexes_ensured');
$flag->setAccessible(true);
$flag->setValue(null, true);

$F = 'MealsDB_Client_Form';
$R = 'MealsDB_Client_Rates';

// ===========================================================================
// 1. Validation matrix (pure)
// ===========================================================================
$e = static fn (string $raw, ?int $cur) => $F::evaluate_default_rate_input($raw, $cur);
chk($e('11.40', 1140)['action'] === 'none', 'unchanged value: no action');
chk($e(' 11.4 ', 1140)['action'] === 'none', 'unchanged value written differently (11.4 vs 11.40): no action');
$r = $e('12.25', 1140);
chk($r['action'] === 'set' && $r['cents'] === 1225, 'valid change: set 1225 cents');
chk($e('12', null)['action'] === 'set' && $e('12', null)['cents'] === 1200, 'whole number accepted');
$r = $e('11.405', 1140);
chk($r['action'] === 'error' && strpos($r['error'], 'at most 2 decimal') !== false, '3 decimals: rejected');
$r = $e('0.99', null);
chk($r['action'] === 'error' && strpos($r['error'], 'between $1.00 and $50.00') !== false, 'below the minimum: rejected');
chk($e('1.00', null)['action'] === 'set', 'exactly the minimum: accepted');
$r = $e('50.01', null);
chk($r['action'] === 'error' && strpos($r['error'], 'between') !== false, 'above the maximum: rejected');
chk($e('50.00', null)['action'] === 'set', 'exactly the maximum: accepted');
$r = $e('', 1140);
chk($r['action'] === 'error' && $r['error'] === 'A rated client cannot be made unrated here.', 'cleared on a rated client: rejected with the directive text');
chk($e('   ', null)['action'] === 'none', 'blank on an unrated client: no action');
foreach (['abc', '$11.40', '11,40', '-11.40', '1e2', '11.', '.5'] as $bad) {
    $r = $e($bad, null);
    chk($r['action'] === 'error' && strpos($r['error'], 'must be a number') !== false, "non-numeric '$bad': rejected");
}

// K24.1: "unchanged" is decided BEFORE the range check. The editor prefills
// the stored rate, so a stored default outside $1-$50 (production: 0.00 and
// 23455.00) must not fail every save of that client.
foreach ([['0.00', 0], ['0', 0], ['23455.00', 2345500]] as [$raw, $cur]) {
    $r = $e($raw, $cur);
    chk($r === ['action' => 'none', 'cents' => null, 'error' => ''], "K24.1: unchanged out-of-range '$raw' over $cur cents -> none");
}
$r = $e('0.50', 0);
chk($r['action'] === 'error' && strpos($r['error'], 'between $1.00 and $50.00') !== false,
    'K24.1: out-of-range stored -> another out-of-range value is still a range error');
$r = $e('16.40', 0);
chk($r === ['action' => 'set', 'cents' => 1640, 'error' => ''], 'K24.1: out-of-range stored -> valid value is set');
$r = $e('23455.01', 2345500);
chk($r['action'] === 'error' && strpos($r['error'], 'between') !== false, 'K24.1: a changed out-of-range value is still an error');
// Unchanged behaviour: blank on a rated client and malformed input stay
// errors even when the stored rate is out of range.
chk($e('', 0)['error'] === 'A rated client cannot be made unrated here.', 'K24.1: blank over a stored 0.00 is still refused');
$r = $e('0.000', 0);
chk($r['action'] === 'error' && strpos($r['error'], 'at most 2 decimal') !== false, 'K24.1: 3 decimals over a stored 0.00 still rejected');
foreach ([['abc', 0], ['23,455.00', 2345500], ['-0', 0]] as [$bad, $cur]) {
    $r = $e($bad, $cur);
    chk($r['action'] === 'error' && strpos($r['error'], 'must be a number') !== false, "K24.1: malformed '$bad' over an out-of-range stored rate still rejected");
}

// validate(): the error goes through the form's existing mechanism, and the
// posted value is kept for redisplay. Edit mode (ignore_client_id) skips the
// create-only required-field checks.
$db = fresh();
$db->seed_client(1, 'SDNB');
$rid = $db->seed_rate(1, '11.40');
$v = $F::validate(['client_type' => 'SDNB', 'default_rate' => '11.405'], 1);
chk($v['valid'] === false && isset($v['error_details']['invalid_format']['default_rate']), 'validate: bad rate is a named field error');
chk(($v['sanitized']['default_rate'] ?? null) === '11.405', 'validate: posted value kept for redisplay');
$v = $F::validate(['client_type' => 'SDNB', 'default_rate' => ''], 1);
chk($v['valid'] === false && in_array('A rated client cannot be made unrated here.', $v['errors'], true), 'validate: clearing a rated client rejected');
$v = $F::validate(['client_type' => 'SDNB', 'default_rate' => '12.00', 'delivery_initials' => 'ABC'], 1);
chk($v['valid'] === true, 'validate: valid change passes');
$v = $F::validate(['client_type' => 'Private', 'default_rate' => 'garbage'], 1);
chk(!isset($v['error_details']['invalid_format']['default_rate']), 'validate: Private ignores the field (it never reaches an invoice)');
$v = $F::validate(['client_type' => 'SDNB'], 1);
chk(!isset($v['error_details']['invalid_format']['default_rate']), 'validate: field not posted -> no rate check');
$db->fail_rate_read = true;
$v = $F::validate(['client_type' => 'SDNB', 'default_rate' => ''], 1);
chk($v['valid'] === false && isset($v['error_details']['invalid_format']['default_rate']), 'validate: unreadable current rate blocks rather than treating the client as unrated');
$db->fail_rate_read = false;

// ===========================================================================
// 2. set_default_rate()
// ===========================================================================
// Update in place keeps rate_id.
$db = fresh();
$db->seed_client(1, 'SDNB');
$rid   = $db->seed_rate(1, '11.40');
$other = $db->seed_rate(1, '9.00', 0, 'Holiday');
$db->clients[0]['default_rate_id'] = $rid;
$out = $R::set_default_rate(1, 1225);
chk($out['status'] === 'updated' && $out['rate_id'] === $rid && $out['old_rate'] === '11.40' && $out['rate'] === '12.25', 'update: status, stable rate_id, old/new rate');
chk(count($db->rates) === 2 && $db->rates[$rid]['rate'] === '12.25' && (int) $db->rates[$rid]['is_default'] === 1, 'update: rate changed in place, no new row');
chk($db->rates[$other]['rate'] === '9.00', 'update: the client\'s other rate rows untouched');
chk($db->rates[$rid]['effective_date'] === '2026-01-01', 'update: only `rate` is written');
chk($db->client(1)['default_rate_id'] === $rid, 'update: default_rate_id still points at the same row');
$a = end($db->audit);
chk($a['action'] === 'rate_default_updated' && $a['target_id'] === 1 && $a['field'] === 'default_rate'
    && $a['old'] === '11.40' && $a['new'] === '12.25' && $a['source'] === 'client_form', 'update: audit row with client, field, old and new');
$audits = count($db->audit);
chk($R::set_default_rate(1, 1225)['status'] === 'unchanged' && count($db->audit) === $audits, 'same amount: unchanged, nothing audited');

// A stale pointer is repaired on update.
$db->clients[0]['default_rate_id'] = $other;
$R::set_default_rate(1, 1300);
chk($db->client(1)['default_rate_id'] === $rid, 'update: stale default_rate_id re-pointed at the default row');

// Create when unrated.
$db = fresh();
$db->seed_client(2, 'Veteran');
$out = $R::set_default_rate(2, 950);
$new = $db->rates[$out['rate_id']] ?? [];
chk($out['status'] === 'created' && ($new['rate'] ?? '') === '9.50' && (int) ($new['is_default'] ?? 0) === 1
    && ($new['label'] ?? '') === MealsDB_Client_Rates::DEFAULT_LABEL && ($new['effective_date'] ?? '') === '2026-12-07',
    'create: Standard, is_default = 1, effective today (site time)');
chk($db->client(2)['default_rate_id'] === $out['rate_id'], 'create: default_rate_id linked');
$a = end($db->audit);
chk($a['action'] === 'rate_default_created' && $a['old'] === null && $a['new'] === '9.50' && $a['field'] === 'default_rate', 'create: audit row, old null');

// Refusals.
$db = fresh();
$db->seed_client(3, 'Private');
chk($R::set_default_rate(3, 950)['status'] === 'not_billed_type' && $db->rates === [] && $db->audit === [], 'Private refused, nothing written');
$db->seed_client(4, 'SDNB');
chk($R::set_default_rate(4, 99)['status'] === 'invalid_rate' && $R::set_default_rate(4, 5001)['status'] === 'invalid_rate' && $db->rates === [],
    'out-of-window refused, nothing written');
chk($R::set_default_rate(999, 1000)['status'] === 'skipped', 'unknown client: skipped');
$GLOBALS['cap_ok'] = false;
chk($R::set_default_rate(4, 1000)['status'] === 'forbidden' && $db->rates === [], 'no plugin capability: forbidden (service-layer re-check)');
$GLOBALS['cap_ok'] = true;

// DB failure -> `failed` event, no audit row.
$db->fail_rate_write = true;
$out = $R::set_default_rate(4, 1000);
$ev = end($db->events);
chk($out['status'] === 'error' && $db->audit === [], 'failed write: error status, no audit row');
chk(($ev['event'] ?? '') === 'rate.set_default_failed' && ($ev['outcome'] ?? '') === 'failed', 'failed write: event log outcome failed');
$db->fail_rate_write = false;

// ===========================================================================
// 3. Draft notice
// ===========================================================================
$db = fresh();
$db->drafts = [
    ['pipeline' => 'sdnb_legacy',     'billing_month' => '2026-11', 'status' => 'draft'],
    ['pipeline' => 'sdnb_new_portal', 'billing_month' => '2026-10', 'status' => 'draft'],
    ['pipeline' => 'sdnb_new_portal', 'billing_month' => '2026-11', 'status' => 'draft'],
    ['pipeline' => 'sdnb_legacy',     'billing_month' => '2026-09', 'status' => 'finalized'],
    ['pipeline' => 'vac',             'billing_month' => '2026-08', 'status' => 'draft'],
];
chk($R::unfinalized_draft_months('SDNB') === ['2026-10', '2026-11'], 'SDNB: distinct draft months from both SDNB pipelines, finalized excluded');
chk($R::unfinalized_draft_months('Veteran') === ['2026-08'], 'Veteran: vac drafts only');
chk($R::unfinalized_draft_months('Private') === [], 'Private: none');
chk($F::draft_months_notice(['2026-10', '2026-11']) ===
    'Unfinalized invoice drafts exist for: Oct 2026, Nov 2026. Regenerating them will bill this client at the new rate. Finalized invoices are not affected.',
    'notice text and month formatting');
chk($F::draft_months_notice([]) === '', 'no drafts: no notice');

// ===========================================================================
// 4. save() / update() through the form
// ===========================================================================
function sdnb_payload(array $over = []): array {
    return array_merge([
        'client_type' => 'SDNB', 'first_name' => 'Ann', 'last_name' => 'Client',
        'phone_primary' => '(506)-555-1234', 'delivery_area_name' => 'Zone 1',
        'payment_method' => 'Cheque', 'delivery_initials' => 'ACL', 'wordpress_user_id' => '500',
    ], $over);
}

// Add: client first, then rate.
$db = fresh();
$db->drafts = [['pipeline' => 'sdnb_legacy', 'billing_month' => '2026-11', 'status' => 'draft']];
chk($F::save(sdnb_payload(['default_rate' => '11.40'])) === true, 'add: save succeeds');
$cid = (int) $db->clients[0]['client_id'];
chk(!array_key_exists('default_rate', $db->clients[0]), 'add: default_rate is never written to meals_clients');
$def = MealsDB_Client_Rates::get_default_rate($cid);
chk(is_array($def) && $def['rate'] === '11.40' && $db->client($cid)['default_rate_id'] === $def['rate_id'], 'add: default row created and linked');
$m = $F::last_rate_messages();
chk($m['errors'] === [] && count($m['notices']) === 1 && strpos($m['notices'][0], 'Nov 2026') !== false, 'add: unfinalized-draft notice');

// Add with a failing rate write: client saved, rate not, error shown.
$db = fresh();
$db->fail_rate_write = true;
chk($F::save(sdnb_payload(['default_rate' => '11.40'])) === true && count($db->clients) === 1, 'add, rate write fails: client still saved');
$m = $F::last_rate_messages();
chk(count($m['errors']) === 1 && strpos($m['errors'][0], 'was NOT saved') !== false, 'add, rate write fails: operator told the rate was not saved');
chk(in_array('rate.set_default_failed', event_names($db), true), 'add, rate write fails: failed event recorded');

// Add with an invalid rate: whole save rejected, nothing written.
$db = fresh();
chk($F::save(sdnb_payload(['default_rate' => '0.50'])) === false && $db->clients === [] && $db->rates === [], 'add, invalid rate: save rejected before any write');
chk(strpos($F::last_save_error(), 'between') !== false, 'add, invalid rate: error message surfaced');

// Add without the field, or a Private client: no rate row.
$db = fresh();
$F::save(sdnb_payload());
$F::save(sdnb_payload(['client_type' => 'Private', 'default_rate' => '9.50', 'delivery_initials' => 'PRV']));
chk($db->rates === [] && count($db->clients) === 2, 'add without the field / Private: no rate row');

// Edit: update in place keeps rate_id; order resolution sees the new rate.
$db = fresh();
$db->seed_client(7, 'SDNB');
$rid = $db->seed_rate(7, '11.40');
$db->clients[0]['default_rate_id'] = $rid;
$oq = new MealsDB_WC_Order_Query($db);
chk(abs($oq->resolve_rate_for_order($rid, 7, 'SDNB', 'M') - 11.40) < 0.0001, 'before edit: order resolves 11.40');
chk($F::update(7, sdnb_payload(['default_rate' => '12.10'])) === true, 'edit: update succeeds');
chk(count($db->rates) === 1 && $db->rates[$rid]['rate'] === '12.10', 'edit: rate updated in place, rate_id kept');
chk(abs($oq->resolve_rate_for_order($rid, 7, 'SDNB', 'M') - 12.10) < 0.0001, 'after edit: order carrying the rate_id resolves 12.10');
chk(abs($oq->resolve_rate_for_order(0, 7, 'SDNB', 'M') - 12.10) < 0.0001, 'after edit: order with no rate_id (default fallback) resolves 12.10');
$m = $F::last_rate_messages();
chk($m['errors'] === [] && $m['notices'] === [], 'edit with no drafts: no notice');
$audits = count($db->audit);
$F::update(7, sdnb_payload(['default_rate' => '12.1']));
chk($db->rates[$rid]['rate'] === '12.10' && count(array_filter($db->audit, static fn ($a) => $a['field'] === 'default_rate')) === 1, 'edit, unchanged value: no write, no extra audit');

// Edit: clearing a rated client rejects the whole save before the client row is written.
$before = $db->clients;
chk($F::update(7, sdnb_payload(['default_rate' => '', 'first_name' => 'Changed'])) === false, 'edit, cleared: save rejected');
chk($db->clients === $before && $db->rates[$rid]['rate'] === '12.10', 'edit, cleared: nothing written');
chk($F::last_save_error() === 'A rated client cannot be made unrated here.', 'edit, cleared: directive message');

// Edit: unrated -> rated creates the row.
$db = fresh();
$db->seed_client(8, 'Veteran');
$F::update(8, sdnb_payload(['client_type' => 'Veteran', 'default_rate' => '9.50']));
$def = MealsDB_Client_Rates::get_default_rate(8);
chk(is_array($def) && $def['rate'] === '9.50' && $db->client(8)['default_rate_id'] === $def['rate_id'], 'edit unrated Veteran: default row created and linked');

// K24.1: a client whose stored default is 0.00 (out of range, pre-K22) can be
// saved: the form prefills 0.00, the operator changes other fields only.
$db = fresh();
$db->seed_client(9, 'SDNB');
$rid = $db->seed_rate(9, '0.00');
$db->clients[0]['default_rate_id'] = $rid;
$rates_before = $db->rates;
chk($F::update(9, sdnb_payload(['default_rate' => '0.00', 'first_name' => 'Changed'])) === true, 'K24.1 edit, stored 0.00 posted back unchanged: save succeeds');
chk($db->client(9)['first_name'] === 'Changed', 'K24.1 edit, stored 0.00: the client change is written');
chk($db->rates === $rates_before, 'K24.1 edit, stored 0.00: no rate written');
chk(array_filter($db->audit, static fn ($a) => $a['field'] === 'default_rate' || strpos((string) $a['action'], 'rate_') === 0) === [],
    'K24.1 edit, stored 0.00: no rate audit row');
chk($F::last_rate_messages() === ['errors' => [], 'notices' => []], 'K24.1 edit, stored 0.00: no rate error or notice');

// K24.1 ITEM 2: a failed default_rate_id link is `failed` (billing reads the
// pointer first, so a stale one can bill the wrong rate), not `degraded`.
$db = fresh();
$db->seed_client(10, 'SDNB');
$stale = $db->seed_rate(10, '9.00', 0, 'Old');
$rid   = $db->seed_rate(10, '11.40');
$db->clients[0]['default_rate_id'] = $stale;
$db->fail_client_update = true;
$R::set_default_rate(10, 1225);
$link = array_values(array_filter($db->events, static fn ($ev) => ($ev['event'] ?? '') === 'rate.default_link_failed'));
chk(count($link) === 1 && $link[0]['outcome'] === 'failed', 'K24.1: failed default_rate_id link recorded as failed');
chk(abs((new MealsDB_WC_Order_Query($db))->resolve_rate_for_order($stale, 10, 'SDNB', 'M') - 9.00) < 0.0001,
    'K24.1: why — billing still resolves the stale pointer\'s row');

// ===========================================================================
// 5. Program fallback shown beside a blank field = what billing uses
// ===========================================================================
$db = fresh();
$oq = new MealsDB_WC_Order_Query($db);
foreach ([['SDNB', 'M'], ['SDNB', 'S'], ['SDNB', null], ['Veteran', null]] as [$type, $zone]) {
    chk(abs(MealsDB_WC_Order_Query::program_fallback_rate($type, $zone) - $oq->resolve_rate_for_order(0, 55, $type, $zone)) < 0.0001,
        "program_fallback_rate($type, " . var_export($zone, true) . ') matches the billing fallback');
}

$total = $passed + count($failures);
echo "Ran {$total} checks: {$passed} passed, " . count($failures) . " failed\n";
foreach ($failures as $f) { echo "FAIL: {$f}\n"; }
exit($failures === [] ? 0 : 1);
