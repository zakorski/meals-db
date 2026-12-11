<?php
/**
 * DIRECTIVE K26 ITEM 3 — the order is filled from the profile at creation,
 * and the MealsDB-only slip fields are editable on the order.
 *
 *   - MealsDB_Order_Zone::stamp_order(): writes the five keys from the
 *     profile, only non-blank values, never over an existing value.
 *   - Quick Order: the REAL create_wc_order() stamps a new order (a Quick
 *     Order clone is a new order built from the CURRENT profile — the source
 *     order's values are not copied) and does not overwrite a reopened
 *     draft's values.
 *   - MealsDB_Order_Slip_Fields::apply_edits() (the order-edit box): writes
 *     only changed keys, deletes a cleared key, audit-logs each change
 *     (order_slip_field_override), refuses a non-ENUM client type, and never
 *     touches meals_clients.
 *
 * The online-checkout stamping is in tests/test-online-order-defaults-k24.php.
 *
 * Run: php tests/test-order-stamping-k26.php
 */
if (!defined('ABSPATH')) { define('ABSPATH', dirname(__DIR__) . '/'); }
if (!defined('ARRAY_A')) { define('ARRAY_A', 'ARRAY_A'); }
ini_set('error_log', '/dev/null');

if (!function_exists('__')) { function __($t, $d = null) { return $t; } }
if (!function_exists('is_wp_error')) { function is_wp_error($v) { return $v instanceof WP_Error; } }
if (!function_exists('wp_json_encode')) { function wp_json_encode($d) { return json_encode($d); } }
class WP_Error { public function __construct(public string $code = '', public string $message = '') {} }

// --- recording collaborators (declared before the autoloader) ---------------
class MealsDB_Logger {
    public static array $audit = [];
    public static function log(...$a) { self::$audit[] = $a; return true; }
    public static function error($m) {}
}
class MealsDB_Event_Log {
    public const OUTCOME_DEGRADED = 'degraded';
    public static function record(array $e): int { return 1; }
}
/** The client profile store. Any write to it is a test failure. */
class MealsDB_Clients_Repository {
    public static array $rows = [];
    public static int $writes = 0;
    public function get_client_by_id(int $id): ?array { return self::$rows[$id] ?? null; }
    public function update_client(...$a) { self::$writes++; return true; }
    public function create_client(...$a) { self::$writes++; return 1; }
}
/** Any direct DB write is a test failure too. */
class wpdb {
    public $prefix = 'wp_';
    public int $writes = 0;
    public function prepare($q, ...$a) { return $q; }
    public function get_row($q, $o = null) { return null; }
    public function get_results($q, $o = null) { return []; }
    public function get_var($q) { return null; }
    public function update(...$a) { $this->writes++; return 1; }
    public function insert(...$a) { $this->writes++; return 1; }
    public function query($q) { $this->writes++; return 1; }
}
$GLOBALS['wpdb'] = new wpdb();

class WC_DateTime { public function __construct(...$a) {} }
class WC_Product {
    public function __construct(public int $id) {}
    public function get_status() { return 'publish'; }
}
class WC_Order {
    public array $meta = [];
    public array $set = [];
    public array $items = [];
    public int $saves = 0;
    public function __construct(public int $id = 0) {}
    public function __call($name, $args) {
        if (strpos($name, 'set_') === 0) { $this->set[substr($name, 4)] = $args[0] ?? null; }
        return null;
    }
    public function set_shipping_phone($v) { $this->set['shipping_phone'] = $v; }
    public function get_id() { return $this->id; }
    public function get_items() { return $this->items; }
    public function remove_item($id) { unset($this->items[$id]); }
    public function add_product($product, $qty, $args = []) { $this->items[] = [$product->id, $qty]; }
    public function calculate_totals() {}
    public function get_total() { return 20.0; }
    public function get_meta($k, $single = true) { return $this->meta[$k] ?? ''; }
    public function update_meta_data($k, $v) { $this->meta[$k] = $v; }
    public function delete_meta_data($k) { unset($this->meta[$k]); }
    public function save() { $this->saves++; return $this->id; }
    public function delete($force = false) {}
}
$GLOBALS['next_order_id'] = 5000;
function wc_create_order() { return new WC_Order(++$GLOBALS['next_order_id']); }
function wc_get_product($id) { return new WC_Product((int) $id); }

require_once __DIR__ . '/../includes/class-autoloader.php';
MealsDB_Autoloader::register(dirname(__DIR__) . '/');

$failures = []; $passed = 0;
function eq($actual, $expected, string $label): void {
    global $failures, $passed;
    if ($actual === $expected) { $passed++; return; }
    $failures[] = $label . "\n    expected " . var_export($expected, true) . "\n    got      " . var_export($actual, true);
}
$k26 = static fn(WC_Order $o) => array_intersect_key($o->meta, MealsDB_Order_Zone::ORDER_META);

$profile = [
    'client_id' => 7, 'wp_user_id' => 70, 'first_name' => 'Pat', 'last_name' => 'Profile',
    'street_name' => '1 Main St', 'city' => 'Moncton', 'province' => 'NB', 'postal_code' => 'E1C 1A1',
    'delivery_area_name' => 'Zone 1', 'client_phone_1' => '506-555-0101',
    'delivery_initials' => 'PRF', 'client_type' => 'SDNB', 'payment_method' => 'cash', 'alternate_contact_name' => 'Alt Profile',
    'alternate_contact_phone_1' => '506-555-0103', 'alternate_contact_phone_2' => '506-555-0104',
];
$all_five = [
    '_mealsdb_delivery_initials' => 'PRF', '_mealsdb_alt_contact_name' => 'Alt Profile',
    '_mealsdb_alt_contact_phone_1' => '506-555-0103', '_mealsdb_alt_contact_phone_2' => '506-555-0104',
    '_mealsdb_client_type' => 'SDNB', '_mealsdb_payment_method' => 'cash',
];

// ===========================================================================
// stamp_order()
// ===========================================================================
$o = new WC_Order(1);
eq(MealsDB_Order_Zone::stamp_order($o, $profile), array_keys($all_five), 'stamp_order: reports every key written');
eq($k26($o), $all_five, 'stamp_order: every key from the profile, incl. _mealsdb_payment_method (K26.1)');

$o = new WC_Order(2);
MealsDB_Order_Zone::stamp_order($o, ['alternate_contact_name' => '  ', 'alternate_contact_phone_2' => '', 'alternate_contact_phone_1' => null, 'payment_method' => ' '] + $profile);
eq($k26($o), ['_mealsdb_delivery_initials' => 'PRF', '_mealsdb_client_type' => 'SDNB'], 'stamp_order: blank / whitespace / null profile values are not written (a blank payment method stamps nothing)');

$o = new WC_Order(3);
$o->meta = ['_mealsdb_delivery_initials' => 'KEEP', '_mealsdb_client_type' => 'Private', '_mealsdb_payment_method' => 'e-transfer'];
eq(MealsDB_Order_Zone::stamp_order($o, $profile),
    ['_mealsdb_alt_contact_name', '_mealsdb_alt_contact_phone_1', '_mealsdb_alt_contact_phone_2'], 'stamp_order: only the absent keys are written');
eq([$o->meta['_mealsdb_delivery_initials'], $o->meta['_mealsdb_client_type'], $o->meta['_mealsdb_payment_method']], ['KEEP', 'Private', 'e-transfer'], 'stamp_order: existing meta is never overwritten');
eq(MealsDB_Order_Zone::stamp_order($o, $profile), [], 'stamp_order: a second call writes nothing');
eq(MealsDB_Order_Zone::stamp_order(null, $profile), [], 'stamp_order: no order object -> nothing, no error');
eq(MealsDB_Order_Zone::stamp_order(new WC_Order(4), []), [], 'stamp_order: empty profile -> nothing');

// ===========================================================================
// Quick Order: the real create_wc_order()
// ===========================================================================
MealsDB_Clients_Repository::$rows[7] = $profile;
$create = new ReflectionMethod('MealsDB_Quick_Order_Ajax', 'create_wc_order');
$create->setAccessible(true);
$items   = [['product_id' => 1001, 'variation_id' => 0, 'quantity' => 2]];
$dropped = [];
$invoke  = static function (?WC_Order $existing = null) use ($create, $items, &$dropped) {
    return $create->invokeArgs(null, [$items, new DateTimeImmutable('2026-12-07'), 70, 7, &$dropped, $existing]);
};

$new = $invoke();
eq($new instanceof WC_Order, true, 'Quick Order create: an order comes back');
eq($k26($new), $all_five, 'Quick Order create: all five keys stamped from the profile');
eq($new->set['shipping_address_2'] ?? null, 'Zone 1', 'Quick Order create: the native zone (shipping address_2) is still written by the creating path');

// A clone: Quick Order loads the source order into the form and creates a NEW
// order through this same builder. It is filled from the CURRENT profile — the
// source order's per-order overrides are not carried over.
$source = $new;
$source->meta['_mealsdb_delivery_initials'] = 'ONE-OFF';
MealsDB_Clients_Repository::$rows[7]['delivery_initials'] = 'NEW';
$clone = $invoke();
eq($clone->id !== $source->id, true, 'Quick Order clone: a new order');
eq($k26($clone), ['_mealsdb_delivery_initials' => 'NEW'] + $all_five, 'Quick Order clone: all five keys rebuilt from the current profile');
eq($source->meta['_mealsdb_delivery_initials'], 'ONE-OFF', 'Quick Order clone: the source order is untouched');

// Completing a reopened draft: the same order, its existing values kept.
$draft = new WC_Order(6000);
$draft->meta = ['_mealsdb_delivery_initials' => 'DRAFT', '_mealsdb_payment_method' => 'cheque'];
$done = $invoke($draft);
eq($done === $draft, true, 'Quick Order reopened draft: the same order');
eq($k26($done), ['_mealsdb_delivery_initials' => 'DRAFT', '_mealsdb_payment_method' => 'cheque'] + $all_five, 'Quick Order reopened draft: existing value kept, absent keys stamped');

// No client record -> nothing to stamp from, and no error.
$create2 = $create->invokeArgs(null, [$items, null, 70, 0, &$dropped, null]);
eq($k26($create2), [], 'Quick Order with no client record: no stamps');

// ===========================================================================
// The order-edit box: apply_edits()
// ===========================================================================
$F = 'MealsDB_Order_Slip_Fields';
MealsDB_Logger::$audit = [];
$o = new WC_Order(8001);
$o->meta = $all_five + ['_delivery_date' => '2026-12-09'];
$changes = $F::apply_edits($o, [
    '_mealsdb_delivery_initials'   => 'XYZ',            // changed
    '_mealsdb_alt_contact_name'    => 'Alt Profile',    // unchanged
    '_mealsdb_alt_contact_phone_1' => '',               // cleared
    '_mealsdb_client_type'         => 'Veteran',        // changed
    '_delivery_date'               => '2030-01-01',     // not one of ours
    // _mealsdb_alt_contact_phone_2 absent from the request
]);
eq(array_keys($changes), ['_mealsdb_delivery_initials', '_mealsdb_alt_contact_phone_1', '_mealsdb_client_type'], 'edit: only the changed keys are reported');
eq($o->meta, [
    '_mealsdb_delivery_initials' => 'XYZ', '_mealsdb_alt_contact_name' => 'Alt Profile',
    '_mealsdb_alt_contact_phone_2' => '506-555-0104', '_mealsdb_client_type' => 'Veteran', '_mealsdb_payment_method' => 'cash',
    '_delivery_date' => '2026-12-09',
], 'edit: changed keys written, cleared key deleted (reverts to the profile), absent and foreign keys untouched');
eq($o->saves, 1, 'edit: one save');
eq(MealsDB_Logger::$audit, [
    ['order_slip_field_override', 8001, '_mealsdb_delivery_initials', 'PRF', 'XYZ'],
    ['order_slip_field_override', 8001, '_mealsdb_alt_contact_phone_1', '506-555-0103', null],
    ['order_slip_field_override', 8001, '_mealsdb_client_type', 'SDNB', 'Veteran'],
], 'edit: one audit row per changed key — action, order id, key, old, new');

MealsDB_Logger::$audit = [];
eq($F::apply_edits($o, ['_mealsdb_delivery_initials' => ' XYZ ', '_mealsdb_client_type' => 'Veteran']), [], 'edit: nothing changed -> no change');
eq([$o->saves, MealsDB_Logger::$audit], [1, []], 'edit: nothing changed -> no save, no audit row');

eq($F::apply_edits($o, ['_mealsdb_client_type' => 'Extra Mural']), [], 'edit: a client type outside the ENUM is refused');
eq($o->meta['_mealsdb_client_type'], 'Veteran', 'edit: the stored client type survives a bad value');

// K26.1: the payment method is edited through the same path.
MealsDB_Logger::$audit = [];
$o = new WC_Order(8003);
$o->meta = ['_mealsdb_payment_method' => 'cash'];
eq($F::apply_edits($o, ['_mealsdb_payment_method' => 'e-transfer']), ['_mealsdb_payment_method' => ['old' => 'cash', 'new' => 'e-transfer']], 'edit payment method: the change is reported');
eq([$o->meta, $o->saves], [['_mealsdb_payment_method' => 'e-transfer'], 1], 'edit payment method: meta written, one save');
eq(MealsDB_Logger::$audit, [['order_slip_field_override', 8003, '_mealsdb_payment_method', 'cash', 'e-transfer']], 'edit payment method: exactly one audit row');
MealsDB_Logger::$audit = [];
$F::apply_edits($o, ['_mealsdb_payment_method' => '']);
eq([$o->meta, MealsDB_Logger::$audit], [[], [['order_slip_field_override', 8003, '_mealsdb_payment_method', 'e-transfer', null]]], 'edit payment method: clearing deletes the meta (back to the profile) with one audit row');

// The datalist suggestions: a read of meals_clients, never a write.
class SuggestWpdb extends wpdb {
    public string $sql = '';
    public function get_col($q) { $this->sql = $q; return ['cash', ' cheque ', 'cash', '', null, 'e-transfer']; }
}
$real_wpdb = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = $sw = new SuggestWpdb();
eq($F::payment_method_suggestions(), ['cash', 'cheque', 'e-transfer'], 'payment-method suggestions: distinct, trimmed, non-blank');
eq([stripos($sw->sql, 'SELECT DISTINCT') !== false, stripos($sw->sql, 'meals_clients') !== false, $sw->writes], [true, true, 0], 'payment-method suggestions: one DISTINCT read of meals_clients, no write');
$GLOBALS['wpdb'] = $real_wpdb;

// Setting a key the order never had (a pre-K26 order): old is null.
MealsDB_Logger::$audit = [];
$o = new WC_Order(8002);
$F::apply_edits($o, ['_mealsdb_alt_contact_name' => 'Neighbour', '_mealsdb_client_type' => '']);
eq($o->meta, ['_mealsdb_alt_contact_name' => 'Neighbour'], 'edit: a first value on an unstamped order; a blank on a blank writes nothing');
eq(MealsDB_Logger::$audit, [['order_slip_field_override', 8002, '_mealsdb_alt_contact_name', null, 'Neighbour']], 'edit: audit old value is null for a first value');

// Nothing above wrote to the client profile.
eq([MealsDB_Clients_Repository::$writes, $GLOBALS['wpdb']->writes], [0, 0], 'meals_clients is never written: no repository write, no direct DB write');

$total = $passed + count($failures);
echo "Ran {$total} checks: {$passed} passed, " . count($failures) . " failed\n";
foreach ($failures as $f) { echo "FAIL: {$f}\n"; }
exit($failures === [] ? 0 : 1);
