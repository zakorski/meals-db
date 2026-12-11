<?php
/**
 * Tests for directive K24 ITEM 3: online orders (created_via 'store-api' /
 * 'checkout') get a default delivery date.
 *
 *   - MealsDB_Date_Calculator::next_delivery_date_after(): every weekday
 *     combination (1-7 days out, same weekday -> +7), Sun->Mon, month and
 *     year rollover, invalid inputs.
 *   - MealsDB_Online_Order_Defaults::handle():
 *       * a 23:30 Atlantic Tuesday order for a Wednesday client lands on the
 *         next day (placement date is taken in site time, not UTC);
 *       * skips non-online orders (Quick Order 'admin', clones, '');
 *       * never overwrites an existing _delivery_date;
 *       * idempotent (both hooks firing, a re-fire);
 *       * stamps _mealsdb_wallclock_created only when absent, never touches
 *         date_created;
 *       * audit-logs order_delivery_date_default (old null) and re-places the
 *         order in the ledger;
 *       * no customer / no active client / no day -> blank date, one private
 *         note, one warning/degraded event with the order id and no PII;
 *       * never throws.
 *   - resolve_delivery_prefill() output unchanged (it now shares the
 *     delivery-day precedence helper).
 *   - the badge helper (is_online / badge_text).
 *   - K26: the day is the order's EFFECTIVE day (its shipping zone's day when
 *     that zone differs from the profile's), and the five MealsDB-only slip
 *     fields are stamped from the profile when absent.
 *
 * Run: php tests/test-online-order-defaults-k24.php
 */
if (!defined('ABSPATH')) { define('ABSPATH', dirname(__DIR__) . '/'); }
if (!defined('ARRAY_A')) { define('ARRAY_A', 'ARRAY_A'); }
ini_set('error_log', '/dev/null');

if (!function_exists('__'))         { function __($t, $d = null) { return $t; } }
if (!function_exists('add_action')) { function add_action(...$a) { $GLOBALS['actions'][] = $a; } }
if (!function_exists('get_option')) {
    function get_option($k, $d = false) {
        return $k === 'mealsdb_zone_delivery_schedule' ? ($GLOBALS['schedule'] ?? $d) : $d;
    }
}
if (!function_exists('wp_date')) {
    // Site timezone, as WordPress resolves it.
    function wp_date($format, $ts = null, $tz = null) {
        $d = new DateTime('@' . (int) $ts);
        $d->setTimezone(new DateTimeZone('America/Halifax'));
        return $d->format($format);
    }
}

// --- Recording stand-ins for the logging/allocation collaborators -----------
// The handler's own logic is under test; these record what it asked for.
class MealsDB_Logger {
    public static array $audit = [];
    public static array $errors = [];
    public static function log(...$a) { self::$audit[] = $a; return true; }
    public static function error($m) { self::$errors[] = $m; }
}
class MealsDB_Event_Log {
    public const OUTCOME_SUCCEEDED = 'succeeded';
    public const OUTCOME_FAILED    = 'failed';
    public const OUTCOME_DEGRADED  = 'degraded';
    public static array $events = [];
    public static function record(array $e): int { self::$events[] = $e; return 1; }
}
class MealsDB_Hook_Logger {
    public const OUTCOME_PROCESSED = 'processed';
    public const OUTCOME_SKIPPED   = 'skipped';
    public const OUTCOME_ERRORED   = 'errored';
    public static array $rows = [];
    public static function record(...$a): void { self::$rows[] = $a; }
}
class MealsDB_Allocation_Engine {
    public static array $calls = [];
    public static bool $throw = false;
    public function reallocate_after_delivery_date_change(int $id): void {
        if (self::$throw) { throw new RuntimeException('ledger down'); }
        self::$calls[] = $id;
    }
}

class WC_DateTime {
    private int $ts;
    public function __construct(string $utc) { $this->ts = strtotime($utc . ' UTC'); }
    public function getTimestamp() { return $this->ts; }
}
class WC_Order {
    public array $meta = [];
    public array $notes = [];
    public int $saves = 0;
    public int $set_date_created_calls = 0;
    /** K26: the order's shipping address_2 (its zone, when it is one). */
    public string $shipping_address_2 = '';
    public function get_shipping_address_2() { return $this->shipping_address_2; }
    public function __construct(
        public int $id, public string $created_via, public int $customer_id,
        public string $created_utc, array $meta = []
    ) { $this->meta = $meta; }
    public function get_id() { return $this->id; }
    public function get_created_via() { return $this->created_via; }
    public function get_customer_id() { return $this->customer_id; }
    public function get_date_created() { return new WC_DateTime($this->created_utc); }
    public function get_meta($k, $single = true) { return $this->meta[$k] ?? ''; }
    public function update_meta_data($k, $v) { $this->meta[$k] = $v; }
    public function add_order_note($note, $is_customer = 0) { $this->notes[] = [$note, $is_customer]; return 1; }
    public function set_date_created($v) { $this->set_date_created_calls++; }
    public function save() { $this->saves++; return $this->id; }
}
$GLOBALS['orders'] = [];
function wc_get_order($id) { return $GLOBALS['orders'][(int) $id] ?? false; }

/** wpdb fake: active-client lookup by wp_user_id and client row by client_id. */
class wpdb {
    public $prefix = 'wp_';
    public array $clients = [];
    public bool $throw = false;
    public function prepare($q, ...$a) { return [$q, $a]; }
    public function get_row($p, $o = null) {
        if ($this->throw) { throw new RuntimeException('db down'); }
        [$q, $a] = $p;
        foreach ($this->clients as $c) {
            if (strpos($q, 'wp_user_id = %d') !== false && (int) $c['wp_user_id'] === (int) $a[0] && (int) $c['active'] === 1) {
                return ['client_id' => $c['client_id']];
            }
            if (strpos($q, 'client_id = %d') !== false && (int) $c['client_id'] === (int) $a[0]) {
                // Only the columns the query SELECTs, like a real database:
                // a profile column the handler forgets to select (K26.1's
                // payment_method) must show up as a missing stamp here.
                if (preg_match('/SELECT\s+(.*?)\s+FROM/is', $q, $m) && trim($m[1]) !== '*') {
                    $cols = array_map('trim', explode(',', $m[1]));
                    return array_intersect_key($c, array_flip($cols));
                }
                return $c;
            }
        }
        return null;
    }
}
$GLOBALS['wpdb'] = new wpdb();

require_once __DIR__ . '/../includes/class-autoloader.php';
MealsDB_Autoloader::register(dirname(__DIR__) . '/');

$failures = []; $passed = 0;
function chk(bool $cond, string $label): void {
    global $failures, $passed;
    if ($cond) { $passed++; return; }
    $failures[] = $label;
}
function eq($actual, $expected, string $label): void {
    chk($actual === $expected, $label . ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')');
}
function reset_all(): void {
    MealsDB_Logger::$audit = []; MealsDB_Logger::$errors = [];
    MealsDB_Event_Log::$events = []; MealsDB_Hook_Logger::$rows = [];
    MealsDB_Allocation_Engine::$calls = []; MealsDB_Allocation_Engine::$throw = false;
    $GLOBALS['wpdb']->throw = false;
    MealsDB_Online_Order_Defaults::reset_request_state();
}

$C = 'MealsDB_Date_Calculator';
$O = 'MealsDB_Online_Order_Defaults';

// ===========================================================================
// next_delivery_date_after
// ===========================================================================
// 2026-12-06 is a Sunday; 2026-12-06..12 covers every weekday.
$days = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
for ($p = 0; $p < 7; $p++) {
    $placed = (new DateTimeImmutable('2026-12-06'))->modify("+{$p} days");
    foreach ($days as $t => $day) {
        $ahead = ($t - $p + 7) % 7 ?: 7;
        $want  = $placed->modify("+{$ahead} days")->format('Y-m-d');
        $got   = $C::next_delivery_date_after($placed->format('Y-m-d'), $day);
        eq($got, $want, "after {$placed->format('D Y-m-d')} on {$day}");
        $d = (int) ((strtotime((string) $got) - $placed->getTimestamp()) / 86400);
        chk($d >= 1 && $d <= 7, "after {$placed->format('D')} on {$day}: 1-7 days out");
    }
}
eq($C::next_delivery_date_after('2026-12-09', 'Wednesday'), '2026-12-16', 'same weekday -> +7 (never today)');
eq($C::next_delivery_date_after('2026-12-06', 'monday'), '2026-12-07', 'Sun -> Mon is the next day');
eq($C::next_delivery_date_after('2026-11-30', 'thursday'), '2026-12-03', 'month rollover');
eq($C::next_delivery_date_after('2026-12-31', 'friday'), '2027-01-01', 'year rollover (Thu Dec 31 -> Fri Jan 1)');
eq($C::next_delivery_date_after('2028-02-28', 'tuesday'), '2028-02-29', 'leap day');
eq($C::next_delivery_date_after('2026-12-07', ' FRIDAY '), '2026-12-11', 'day name is case/space-insensitive');
foreach ([['2026-02-30', 'monday'], ['2026-13-01', 'monday'], ['', 'monday'], ['12/07/2026', 'monday'],
          ['2026-12-07 10:00:00', 'monday'], ['2026-12-07', ''], ['2026-12-07', null], ['2026-12-07', 'mon'],
          ['2026-12-07', 'funday']] as [$d, $day]) {
    eq($C::next_delivery_date_after($d, $day), null, 'invalid input ' . var_export([$d, $day], true) . ' -> null');
}
// The following-week rule elsewhere is unchanged: Mon Aug 3 2026, Thursday client.
eq($C::next_week_delivery_date('2026-08-03', 'thursday'), '2026-08-13', 'next_week_delivery_date unchanged');

// ===========================================================================
// resolve_delivery_prefill output unchanged
// ===========================================================================
$GLOBALS['schedule'] = [
    'Zone 1' => ['day' => 'Thursday', 'label' => 'Thursday - Moncton Downtown'],
    'Zone 5' => ['day' => 'Friday',   'label' => 'Friday - Dieppe / Riverview'],
];
$Q = 'MealsDB_Quick_Order_Ajax';
eq($Q::resolve_delivery_prefill(['delivery_day' => 'Monday', 'delivery_area_name' => 'Zone 1'], '2026-08-03'),
    ['delivery_day' => 'monday', 'next_delivery_date' => '2026-08-10'], 'prefill: stored day wins over zone, following week');
eq($Q::resolve_delivery_prefill(['delivery_day' => '', 'delivery_area_name' => 'Zone 5'], '2026-08-03'),
    ['delivery_day' => 'friday', 'next_delivery_date' => '2026-08-14'], 'prefill: zone fallback');
eq($Q::resolve_delivery_prefill(['delivery_day' => '', 'delivery_area_name' => 'Nowhere'], '2026-08-03'),
    ['delivery_day' => null, 'next_delivery_date' => null], 'prefill: unresolvable day -> nulls');
eq($Q::resolve_delivery_prefill([], '2026-08-03'),
    ['delivery_day' => null, 'next_delivery_date' => null], 'prefill: empty client -> nulls');
eq(MealsDB_Zone_Day::delivery_day_for_client(['delivery_day' => '  ', 'delivery_area_name' => 'Zone 1']), 'thursday',
    'shared helper: blank stored day falls back to zone');

// ===========================================================================
// Badge helper
// ===========================================================================
$o = static fn(string $via, array $meta = []) => new WC_Order(1, $via, 0, '2026-12-07 15:00:00', $meta);
chk($O::is_online($o('store-api')) && $O::is_online($o('checkout')), 'is_online: store-api and checkout');
chk(!$O::is_online($o('admin')) && !$O::is_online($o('')) && !$O::is_online($o('rest-api')) && !$O::is_online(null)
    && !$O::is_online(new stdClass()), 'is_online: admin / blank / rest-api / null / non-order are not online');
eq($O::badge_text($o('store-api')), 'Online · no delivery date', 'badge: online with no date');
eq($O::badge_text($o('checkout', ['_delivery_date' => '2026-12-09'])), 'Online', 'badge: online with a date');
eq($O::badge_text($o('admin')), '', 'badge: Quick Order order has none');

// ===========================================================================
// Handler
// ===========================================================================
$db = $GLOBALS['wpdb'];
$db->clients = [
    ['client_id' => 10, 'wp_user_id' => 100, 'active' => 1, 'delivery_day' => 'Wednesday', 'delivery_area_name' => ''],
    ['client_id' => 20, 'wp_user_id' => 200, 'active' => 1, 'delivery_day' => '', 'delivery_area_name' => 'Zone 5'],
    ['client_id' => 30, 'wp_user_id' => 300, 'active' => 1, 'delivery_day' => '', 'delivery_area_name' => 'Nowhere'],
    ['client_id' => 40, 'wp_user_id' => 400, 'active' => 0, 'delivery_day' => 'Monday', 'delivery_area_name' => ''],
];

// 23:30 Atlantic on Tuesday 2026-12-08 = 03:30 UTC Wednesday 2026-12-09.
reset_all();
$ord = new WC_Order(501, 'store-api', 100, '2026-12-09 03:30:00');
$r = $O::handle($ord, $O::HOOK_STORE_API);
eq($r['status'], 'applied', 'tz case: applied');
eq($ord->meta['_delivery_date'] ?? null, '2026-12-09', 'tz case: Tuesday 23:30 Atlantic order for a Wednesday client delivers the next day');
chk(preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) ($ord->meta['_mealsdb_wallclock_created'] ?? '')) === 1,
    'wallclock stamped (UTC Y-m-d H:i:s)');
eq($ord->set_date_created_calls, 0, 'date_created never touched');
eq(MealsDB_Logger::$audit, [['order_delivery_date_default', 501, '_delivery_date', null, '2026-12-09', 'online_checkout']],
    'audit: order_delivery_date_default, old null, new date');
eq(MealsDB_Allocation_Engine::$calls, [501], 'ledger: order re-placed once');
eq(MealsDB_Event_Log::$events, [], 'applied: no warning event');
eq($ord->notes, [], 'applied: no note');
eq(MealsDB_Hook_Logger::$rows[0][4] ?? null, 'processed', 'hook logged as processed');

// Idempotent: the classic hook firing for the same order, and a re-fire in a
// later request, change nothing.
$O::on_checkout_order_processed(501, [], $ord);
reset_all();
$stamp = $ord->meta['_mealsdb_wallclock_created'];
$saves = $ord->saves;
$r = $O::handle($ord, $O::HOOK_STORE_API);
eq($r['status'], 'skipped_has_date', 'second request: date already set -> skipped');
eq([$ord->meta['_delivery_date'], $ord->meta['_mealsdb_wallclock_created'], $ord->saves], ['2026-12-09', $stamp, $saves],
    'second request: nothing rewritten, no save');
chk(MealsDB_Logger::$audit === [] && MealsDB_Allocation_Engine::$calls === [], 'second request: no audit, no re-placement');

// Same weekday -> +7: placed Wednesday afternoon, Wednesday client.
reset_all();
$ord = new WC_Order(502, 'checkout', 100, '2026-12-09 18:00:00');
$O::on_checkout_order_processed(502, [], $ord);
eq($ord->meta['_delivery_date'] ?? null, '2026-12-16', 'classic checkout, same weekday -> next week');
$O::on_store_api_order_processed($ord); // both hooks in one request
eq(count(MealsDB_Logger::$audit), 1, 'both hooks in one request: one write');

// Zone fallback day, and the classic hook given only an id.
reset_all();
$GLOBALS['orders'][503] = $ord = new WC_Order(503, 'checkout', 200, '2026-12-07 15:00:00'); // Mon
$O::on_checkout_order_processed(503, [], null);
eq($ord->meta['_delivery_date'] ?? null, '2026-12-11', 'zone fallback (Friday), order loaded by id');

// Never overwrite an existing date; wallclock still stamped if absent, and an
// existing wallclock is never replaced.
reset_all();
$ord = new WC_Order(504, 'store-api', 100, '2026-12-07 15:00:00', ['_delivery_date' => '2026-12-20']);
eq($O::handle($ord, $O::HOOK_STORE_API)['status'], 'skipped_has_date', 'existing date: skipped');
eq($ord->meta['_delivery_date'], '2026-12-20', 'existing date never overwritten');
chk(($ord->meta['_mealsdb_wallclock_created'] ?? '') !== '' && $ord->saves === 1, 'existing date: wallclock still stamped');
chk(MealsDB_Logger::$audit === [] && MealsDB_Allocation_Engine::$calls === [] && $ord->notes === [], 'existing date: no audit/ledger/note');
reset_all();
$ord = new WC_Order(505, 'store-api', 100, '2026-12-07 15:00:00', ['_mealsdb_wallclock_created' => '2026-12-07 15:00:07']);
$O::handle($ord, $O::HOOK_STORE_API);
eq($ord->meta['_mealsdb_wallclock_created'], '2026-12-07 15:00:07', 'existing wallclock never replaced');

// Non-online orders are skipped outright.
foreach (['admin', '', 'rest-api'] as $via) {
    reset_all();
    $ord = new WC_Order(510, $via, 100, '2026-12-07 15:00:00');
    eq($O::handle($ord, $O::HOOK_CLASSIC)['status'], 'skipped_not_online', "created_via '{$via}': skipped");
    chk($ord->meta === [] && $ord->saves === 0 && MealsDB_Hook_Logger::$rows === [], "created_via '{$via}': untouched");
}
reset_all();
eq($O::handle(null, $O::HOOK_CLASSIC)['status'], 'skipped_not_online', 'no order object: skipped');
$O::on_checkout_order_processed(999999, [], null); // wc_get_order -> false
chk(MealsDB_Hook_Logger::$rows === [], 'unknown order id: nothing recorded');

// No customer / no active client / no day -> note + warning event, date blank.
foreach ([
    [0,   'no_customer',      'the order has no customer account'],
    [400, 'no_active_client', 'the customer has no active Meals DB client'], // client exists but inactive
    [999, 'no_active_client', 'the customer has no active Meals DB client'],
    [300, 'no_delivery_day',  'the client has no delivery day'],
] as [$cust, $code, $text]) {
    reset_all();
    $ord = new WC_Order(600 + $cust, 'store-api', $cust, '2026-12-07 15:00:00');
    $r = $O::handle($ord, $O::HOOK_STORE_API);
    eq([$r['status'], $r['reason']], ['no_date', $code], "$code: no_date with reason");
    chk(!isset($ord->meta['_delivery_date']), "$code: date left blank");
    chk(($ord->meta['_mealsdb_wallclock_created'] ?? '') !== '', "$code: wallclock still stamped");
    chk(count($ord->notes) === 1 && $ord->notes[0][1] === 0
        && strpos($ord->notes[0][0], 'No delivery date set automatically: ' . $text) === 0
        && substr($ord->notes[0][0], -1) === '.', "$code: one private note with the reason");
    $ev = MealsDB_Event_Log::$events;
    chk(count($ev) === 1 && $ev[0]['severity'] === 'warning' && $ev[0]['outcome'] === 'degraded'
        && $ev[0]['entity_type'] === 'wc_order' && $ev[0]['entity_id'] === 600 + $cust
        && $ev[0]['context'] === ['order_id' => 600 + $cust, 'reason' => $code], "$code: one warning/degraded event, order id + reason only");
    chk(MealsDB_Logger::$audit === [] && MealsDB_Allocation_Engine::$calls === [], "$code: no audit, no ledger");

    // A later re-fire (new request) does not add a second note or event.
    reset_all();
    $O::handle($ord, $O::HOOK_STORE_API);
    chk(count($ord->notes) === 1 && MealsDB_Event_Log::$events === [], "$code: re-fire adds no second note/event");
}
// No PII: the event for a resolved-but-dayless client carries no name/address.
$ev_json = json_encode(MealsDB_Event_Log::$events);
chk(strpos((string) $ev_json, 'Nowhere') === false, 'event carries no client data');

// Never throws: a DB failure and a ledger failure are swallowed and logged.
reset_all();
$db->throw = true;
$ord = new WC_Order(700, 'store-api', 100, '2026-12-07 15:00:00');
$threw = false;
try { $r = $O::handle($ord, $O::HOOK_STORE_API); } catch (\Throwable $e) { $threw = true; }
chk(!$threw && $r['status'] === 'error', 'DB failure: no exception, status error');
eq(MealsDB_Hook_Logger::$rows[0][4] ?? null, 'errored', 'DB failure: hook logged as errored');
chk(MealsDB_Logger::$errors !== [], 'DB failure: error_log breadcrumb');
reset_all();
MealsDB_Allocation_Engine::$throw = true;
$ord = new WC_Order(701, 'store-api', 100, '2026-12-07 15:00:00');
$threw = false;
try { $r = $O::on_store_api_order_processed($ord); } catch (\Throwable $e) { $threw = true; }
chk(!$threw, 'ledger failure: no exception reaches checkout');

// ===========================================================================
// K26: the day comes from the ORDER's effective zone; the order is stamped
// from the profile.
// ===========================================================================
// Schedule here: Zone 1 Thursday, Zone 5 Friday. Client 50 is in Zone 1 with a
// STORED day of Wednesday (stale against the schedule, and it still wins while
// the order is in the client's own zone).
$db->clients[] = [
    'client_id' => 50, 'wp_user_id' => 500, 'active' => 1, 'delivery_day' => 'Wednesday', 'delivery_area_name' => 'Zone 1',
    'delivery_initials' => 'ABC', 'client_type' => 'SDNB', 'payment_method' => 'cash', 'alternate_contact_name' => 'Pat Doe',
    'alternate_contact_phone_1' => '506-555-0001', 'alternate_contact_phone_2' => '',
];
$k26_stamps = [
    '_mealsdb_delivery_initials' => 'ABC', '_mealsdb_alt_contact_name' => 'Pat Doe',
    '_mealsdb_alt_contact_phone_1' => '506-555-0001', '_mealsdb_client_type' => 'SDNB',
    '_mealsdb_payment_method' => 'cash', // K26.1: the profile's, never the gateway id
];
$k26_meta = static fn(WC_Order $o) => array_intersect_key($o->meta, MealsDB_Order_Zone::ORDER_META);

// Same zone on the order -> the client's stored day (Mon 12-07 -> Wed 12-09).
reset_all();
$ord = new WC_Order(801, 'store-api', 500, '2026-12-07 15:00:00');
$ord->shipping_address_2 = 'Zone 1';
$O::handle($ord, $O::HOOK_STORE_API);
eq($ord->meta['_delivery_date'] ?? null, '2026-12-09', 'K26: order in the client zone uses the client stored day');
eq($k26_meta($ord), $k26_stamps, 'K26: the non-blank profile values are stamped; the blank phone 2 is not written');

// No zone on the order -> same.
reset_all();
$ord = new WC_Order(802, 'checkout', 500, '2026-12-07 15:00:00');
$O::handle($ord, $O::HOOK_CLASSIC);
eq($ord->meta['_delivery_date'] ?? null, '2026-12-09', 'K26: no order zone falls back to the client day');

// A different zone on the order -> THAT zone's scheduled day (Friday 12-11),
// not the profile's Wednesday.
reset_all();
$ord = new WC_Order(803, 'store-api', 500, '2026-12-07 15:00:00');
$ord->shipping_address_2 = ' zone 5 ';
$O::handle($ord, $O::HOOK_STORE_API);
eq($ord->meta['_delivery_date'] ?? null, '2026-12-11', 'K26: order shipping zone differs -> its scheduled day, not the profile day');
eq(MealsDB_Allocation_Engine::$calls, [803], 'K26: order re-placed in the ledger on the zone-day date');

// An unscheduled order zone -> no date (the profile day is NOT used for a
// zone it does not belong to), note + event as for any no-day order.
reset_all();
$ord = new WC_Order(804, 'store-api', 500, '2026-12-07 15:00:00');
$ord->shipping_address_2 = 'Zone 9';
$r = $O::handle($ord, $O::HOOK_STORE_API);
eq([$r['status'], $r['reason'] ?? null], ['no_date', 'no_delivery_day'], 'K26: unscheduled order zone -> no date');
chk(!isset($ord->meta['_delivery_date']) && count($ord->notes) === 1, 'K26: unscheduled order zone -> blank date, one note');
eq($k26_meta($ord), $k26_stamps, 'K26: stamped even when no date could be set');

// Existing meta is never overwritten; an order that already has a date is
// still stamped.
reset_all();
$ord = new WC_Order(805, 'store-api', 500, '2026-12-07 15:00:00',
    ['_delivery_date' => '2026-12-20', '_mealsdb_delivery_initials' => 'ZZZ', '_mealsdb_payment_method' => 'e-transfer']);
eq($O::handle($ord, $O::HOOK_STORE_API)['status'], 'skipped_has_date', 'K26: existing date still skipped');
eq($k26_meta($ord), ['_mealsdb_delivery_initials' => 'ZZZ', '_mealsdb_payment_method' => 'e-transfer'] + $k26_stamps, 'K26: existing initials and payment method kept, the rest stamped');
eq($ord->saves, 1, 'K26: stamps saved once');
// A re-fire in a later request writes nothing more.
reset_all();
$O::handle($ord, $O::HOOK_STORE_API);
eq($ord->saves, 1, 'K26: re-fire stamps nothing and does not save');

// No active client -> nothing to stamp from.
reset_all();
$ord = new WC_Order(806, 'store-api', 999, '2026-12-07 15:00:00');
$O::handle($ord, $O::HOOK_STORE_API);
eq($k26_meta($ord), [], 'K26: no client -> no stamps');

// Registration: both hooks, one handler each, right arities.
$GLOBALS['actions'] = [];
$O::register_hooks();
$reg = array_map(static fn($a) => [$a[0], $a[1][1], $a[3]], $GLOBALS['actions']);
eq($reg, [
    ['woocommerce_store_api_checkout_order_processed', 'on_store_api_order_processed', 1],
    ['woocommerce_checkout_order_processed', 'on_checkout_order_processed', 3],
], 'register_hooks: store-api (1 arg) and classic (3 args)');

$total = $passed + count($failures);
echo "Ran {$total} checks: {$passed} passed, " . count($failures) . " failed\n";
foreach ($failures as $f) { echo "FAIL: {$f}\n"; }
exit($failures === [] ? 0 : 1);
