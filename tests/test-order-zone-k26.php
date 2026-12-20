<?php
/**
 * DIRECTIVE K26 — slips read the order; the order is filled from the profile;
 * warn about orders on no slip.
 *
 * Drives the REAL MealsDB_Order_Zone, MealsDB_Delivery_Slip_Generator,
 * MealsDB_Slip_PDF_Generator and MealsDB_Unslipped_Orders over an in-memory
 * world: a fake order query (the SQL's job — creation window, override
 * window, status exclusion — re-expressed in PHP) and a wpdb stub that answers
 * the generator's own meals_clients queries from their WHERE clause.
 *
 *   1. order_zone() normalisation.
 *   2. effective_zone() / effective_day().
 *   3. The 31570 case (client Zone 1 / Wed, order Zone 6 / Fri Dec 11).
 *   4. The 31369 case (client Zone 6, order Zone 3 / Thu Dec 3).
 *   5. Computed date from the order zone.
 *   6. No leak: an extra owner's home-zone orders stay out.
 *   7. Unchanged behaviour when the order zone is absent / equal.
 *   8. slip_fields(): every row of the table, on every printed surface.
 *   9. The unslipped classifier and the panel list.
 *  + attach_slip_columns(): two batched queries, first meta row wins.
 *
 * Stamping (8b) is in tests/test-order-stamping-k26.php; the online default
 * (11) in tests/test-online-order-defaults-k24.php.
 *
 * Calendar (2026): Nov 24 Tue · Nov 30 Mon · Dec 1 Tue · Dec 2 Wed · Dec 3 Thu
 *   Dec 4 Fri · Dec 9 Wed · Dec 10 Thu · Dec 11 Fri · Dec 12 Sat
 *
 * Run: php tests/test-order-zone-k26.php
 */
require_once __DIR__ . '/fixtures/pdf-slip-bootstrap.php';
pdf_slip_reset_globals();
ini_set('error_log', '/dev/null');

if (!function_exists('__')) { function __($t, $d = null) { return $t; } }
if (!function_exists('current_time')) { function current_time($f, $gmt = 0) { return gmdate($f); } }

$GLOBALS['_pdf_slip_options']['mealsdb_zone_delivery_schedule'] = [
    'Zone 1' => ['day' => 'Wednesday', 'label' => 'Wednesday'],
    'Zone 3' => ['day' => 'Thursday',  'label' => 'Thursday'],
    'Zone 6' => ['day' => 'Friday',    'label' => 'Friday'],
];

$FEE     = MealsDB_Invoice_Generator::get_fee_product_ids();
$FEE_ID  = (int) $FEE['delivery_fee'];
$CONT_ID = (int) $FEE['client_contribution'];

$eq = 'pdf_slip_assert_equal';
$ok = 'pdf_slip_assert_true';
function ids_sorted(array $orders): array {
    $ids = array_map(static fn($o) => (int) $o['order_id'], $orders);
    sort($ids);
    return $ids;
}

// ---------------------------------------------------------------------------
// 1. order_zone()
// ---------------------------------------------------------------------------
$Z = 'MealsDB_Order_Zone';
foreach (['Zone 6', ' zone 6 ', 'ZONE  6', "zone\t6"] as $raw) {
    $eq('Zone 6', $Z::order_zone($raw), 'order_zone(' . var_export($raw, true) . ') -> Zone 6');
}
$eq('Zone 12', $Z::order_zone('zone 12'), 'order_zone: multi-digit zone');
foreach (['', 'Apt 4', 'Zone', 'Zone 6B', 'Zone6', 'Zone 6 rear', 'Unit Zone 6', null] as $raw) {
    $eq(null, $Z::order_zone($raw), 'order_zone(' . var_export($raw, true) . ') -> null');
}

// ---------------------------------------------------------------------------
// 2. effective_zone() / effective_day()
// ---------------------------------------------------------------------------
$c_wed   = ['delivery_area_name' => 'Zone 1', 'delivery_day' => 'wednesday'];
$c_stale = ['delivery_area_name' => 'Zone 1', 'delivery_day' => 'Thursday']; // stored day != schedule (Wed)
$c_blank = ['delivery_area_name' => 'Zone 3', 'delivery_day' => ''];

$eq('Zone 6', $Z::effective_zone('zone 6', $c_wed), 'effective_zone: the order zone wins');
$eq('Zone 1', $Z::effective_zone('', $c_wed), 'effective_zone: no order zone -> client zone');
$eq('Zone 1', $Z::effective_zone('Apt 4', $c_wed), 'effective_zone: a non-zone address line -> client zone');
$eq('Zone 1', $Z::effective_zone(null, $c_wed), 'effective_zone: null -> client zone');
$eq('', $Z::effective_zone(null, []), 'effective_zone: nothing anywhere -> blank');

$eq('thursday', $Z::effective_day('Zone 1', $c_stale), 'effective_day: same zone uses the client STORED day, even off-schedule');
$eq('thursday', $Z::effective_day(' ZONE  1 ', $c_stale), 'effective_day: same zone, case/space-insensitive');
$eq('thursday', $Z::effective_day(null, $c_stale), 'effective_day: no order zone -> client day');
$eq('thursday', $Z::effective_day(null, $c_blank), 'effective_day: blank stored day -> client zone schedule (today\'s precedence)');
$eq('friday', $Z::effective_day('Zone 6', $c_stale), 'effective_day: a different zone uses the SCHEDULE day, not the client day');
$eq('friday', $Z::effective_day('zone 6', $c_wed), 'effective_day: different zone, lowercase input');
$eq(null, $Z::effective_day('Zone 9', $c_wed), 'effective_day: unscheduled order zone -> null (never the client day)');
$eq(null, $Z::effective_day(null, ['delivery_area_name' => 'Nowhere', 'delivery_day' => '']), 'effective_day: no day anywhere -> null');

// ---------------------------------------------------------------------------
// The world
// ---------------------------------------------------------------------------
const K26_EXCLUDED = ['wc-cancelled', 'wc-on-hold', 'wc-draft', 'draft', 'wc-trash', 'trash',
    'wc-failed', 'wc-refunded', 'wc-checkout-draft', 'wc-pending'];

$GLOBALS['K26'] = ['clients' => [], 'orders' => []];

function k26_client(int $uid, string $zone, string $day, array $extra = []): void {
    $GLOBALS['K26']['clients'][$uid] = $extra + [
        'client_id' => $uid, 'wp_user_id' => $uid, 'active' => 1,
        'delivery_initials' => 'C' . $uid, 'delivery_area_zone' => 'M', 'delivery_area_name' => $zone,
        'delivery_city' => 'Moncton', 'delivery_street_name' => $uid . ' Profile St',
        'first_name' => 'Prof' . $uid, 'last_name' => 'Client', 'client_phone_1' => '506-555-01' . $uid,
        'delivery_fee' => '5.00', 'client_contribution' => '25.00', 'payment_method' => 'cheque',
        'client_type' => 'Private', 'delivery_postal_code' => 'E1C 0P0', 'client_phone_2' => '',
        'alternate_contact_name' => '', 'alternate_contact_phone_1' => '', 'alternate_contact_phone_2' => '',
        'delivery_day' => $day, 'delivery_frequency' => 1,
    ];
}

/** @param array<string,mixed> $extra shipping/billing/meta columns, status, items */
function k26_order(int $id, int $uid, string $created, string $zone_raw = '', string $override = '', array $extra = []): void {
    $row = $extra + [
        'order_id' => $id, 'wp_user_id' => $uid, 'status' => 'wc-processing',
        'date_created_gmt' => $created . ' 03:00:00', 'total_amount' => '40.00', 'tax_amount' => '0.00',
        'items' => [['order_item_id' => $id * 10, 'order_id' => $id, 'wc_product_id' => 1001,
                     'quantity' => 2, 'order_item_name' => 'Meal', 'line_total' => '20.00']],
        'shipping_first_name' => '', 'shipping_last_name' => '', 'shipping_address_1' => '',
        'shipping_zone_raw' => $zone_raw, 'shipping_city' => '', 'shipping_postcode' => '', 'shipping_phone' => '',
        'billing_first_name' => '', 'billing_last_name' => '', 'billing_phone' => '', 'payment_method' => '',
        'mealsdb_delivery_initials' => '', 'mealsdb_alt_contact_name' => '', 'mealsdb_alt_contact_phone_1' => '',
        'mealsdb_alt_contact_phone_2' => '', 'mealsdb_client_type' => '', 'mealsdb_payment_method' => '',
    ];
    $row['_override'] = $override;
    $GLOBALS['K26']['orders'][$id] = $row;

    $wc = new WC_Order();
    $wc->id = $id;
    $wc->total = 40.0;
    $wc->payment_method = '';
    if ($override !== '') { $wc->meta['_delivery_date'] = $override; }
    $GLOBALS['_pdf_slip_wc_orders'][$id] = $wc;
}

/** The order query's SQL, re-expressed over the world. */
class K26FakeOrderQuery extends MealsDB_WC_Order_Query {
    public int $zone_lookups = 0;
    public function __construct() {}

    private static function live(array $o): bool { return !in_array($o['status'], K26_EXCLUDED, true); }
    private static function out(array $o): array { $r = $o; unset($r['_override']); return $r; }

    public function get_orders_with_items_for_users(array $wp_user_ids, string $start_date, string $end_date, array $exclude_statuses = []): array {
        $out = [];
        foreach ($GLOBALS['K26']['orders'] as $o) {
            $day = substr($o['date_created_gmt'], 0, 10);
            if (in_array((int) $o['wp_user_id'], array_map('intval', $wp_user_ids), true) && self::live($o)
                && $day >= $start_date && $day <= $end_date) {
                $out[] = self::out($o);
            }
        }
        return $out;
    }
    public function get_orders_with_items_for_users_by_delivery_date(array $wp_user_ids, string $start_date, string $end_date, array $exclude_statuses = []): array {
        $out = [];
        foreach ($GLOBALS['K26']['orders'] as $o) {
            if (in_array((int) $o['wp_user_id'], array_map('intval', $wp_user_ids), true) && self::live($o)
                && $o['_override'] !== '' && $o['_override'] >= $start_date && $o['_override'] <= $end_date) {
                $out[] = self::out($o) + ['delivery_date_override' => $o['_override']];
            }
        }
        return $out;
    }
    public function get_delivery_date_overrides(array $order_ids): array {
        $map = [];
        foreach ($order_ids as $id) {
            $ovr = (string) ($GLOBALS['K26']['orders'][(int) $id]['_override'] ?? '');
            if ($ovr !== '') { $map[(int) $id] = $ovr; }
        }
        return $map;
    }
    public function get_user_ids_with_delivery_date_override(string $start_date, string $end_date): array {
        $uids = [];
        foreach ($GLOBALS['K26']['orders'] as $o) {
            if (self::live($o) && $o['_override'] !== '' && $o['_override'] >= $start_date && $o['_override'] <= $end_date) {
                $uids[(int) $o['wp_user_id']] = (int) $o['wp_user_id'];
            }
        }
        return array_values($uids);
    }
    public function get_shipping_zones_by_user(string $created_from, string $start_date, string $end_date): array {
        $this->zone_lookups++;
        $map = [];
        foreach ($GLOBALS['K26']['orders'] as $o) {
            $day     = substr($o['date_created_gmt'], 0, 10);
            $created = $day >= $created_from && $day <= $end_date;
            $dated   = $o['_override'] !== '' && $o['_override'] >= $start_date && $o['_override'] <= $end_date;
            if (self::live($o) && $o['shipping_zone_raw'] !== '' && ($created || $dated)) {
                $map[(int) $o['wp_user_id']][] = $o['shipping_zone_raw'];
            }
        }
        return $map;
    }
    public function get_orders_with_items_by_ids(array $order_ids): array {
        $out = [];
        foreach ($order_ids as $id) {
            if (isset($GLOBALS['K26']['orders'][(int) $id])) { $out[] = self::out($GLOBALS['K26']['orders'][(int) $id]); }
        }
        return $out;
    }
    public function get_order_meta_map(array $order_ids, string $meta_key): array { return []; }
}

/** Answer the generators' meals_clients queries from their WHERE clause. */
$GLOBALS['wpdb']->get_results_handler = static function ($query, $args) {
    if (strpos($query, 'meals_clients') === false) {
        return []; // postmeta (SKUs, freezer order) etc.
    }
    if (count($args) === 1 && is_array($args[0])) { $args = $args[0]; }
    $clients = $GLOBALS['K26']['clients'];
    $active  = strpos($query, 'active = 1') !== false;

    $match = static function (array $c) { return false; };
    if (strpos($query, 'LOWER(delivery_day) = %s') !== false) {            // date mode
        $day  = (string) array_shift($args);
        $uids = array_map('intval', $args);
        $match = static fn(array $c) => strtolower((string) $c['delivery_day']) === $day || in_array((int) $c['wp_user_id'], $uids, true);
    } elseif (preg_match('/delivery_area_name IN \(([^)]*)\)/', $query, $m)) { // zone mode
        $n     = substr_count($m[1], '%s');
        $zones = array_slice($args, 0, $n);
        $uids  = array_map('intval', array_slice($args, $n));
        $match = static fn(array $c) => in_array((string) $c['delivery_area_name'], $zones, true) || in_array((int) $c['wp_user_id'], $uids, true);
    } elseif (strpos($query, 'wp_user_id IN') !== false) {                 // by user id
        $uids  = array_map('intval', $args);
        $match = static fn(array $c) => in_array((int) $c['wp_user_id'], $uids, true);
    }
    $rows = [];
    foreach ($clients as $c) {
        if ($active && (int) $c['active'] !== 1) { continue; }
        if ($match($c)) { $rows[] = $c; }
    }
    return $rows;
};

function k26_query(): K26FakeOrderQuery { return $GLOBALS['K26_QUERY']; }
function k26_slips(): MealsDB_Delivery_Slip_Generator { return new MealsDB_Delivery_Slip_Generator(k26_query()); }
function k26_pdf(): MealsDB_Slip_PDF_Generator { return new MealsDB_Slip_PDF_Generator(k26_slips(), new MealsDB_Collection_Calculator()); }
function k26_priv(string $method, ...$args) {
    $m = new ReflectionMethod('MealsDB_Slip_PDF_Generator', $method);
    $m->setAccessible(true);
    return $m->invoke(k26_pdf(), ...$args);
}
/** Zone mode — the exact calls generate_*_slips_by_zones() makes. */
function k26_zone_run(array $zones, string $start, string $end): array {
    $g       = k26_slips();
    $clients = $g->get_clients_for_zones_driver($zones, $start, $end);
    return $g->get_orders_for_delivery_range($clients, $start, $end, $zones);
}
/** Date mode — the exact calls generate_*_slips_for_date() makes. */
function k26_date_run(string $date): array {
    $g       = k26_slips();
    $clients = $g->get_clients_for_driver_slips($date);
    return $g->get_orders_for_delivery_range($clients, $date, $date);
}
/** The Midland batch for a zone + date. */
function k26_batch(string $zone, string $date): array { return k26_pdf()->build_batch_data([$zone], $date, $date); }

$GLOBALS['K26_QUERY'] = new K26FakeOrderQuery();

k26_client(10, 'Zone 1', 'wednesday'); // owner of 31570
k26_client(11, 'Zone 6', 'friday');    // owner of 31369
k26_client(12, 'Zone 6', 'friday');    // ordinary Zone 6 client
k26_client(13, 'Zone 1', 'wednesday'); // ordinary Zone 1 client
k26_client(15, 'Zone 1', 'wednesday'); // only order was moved to Zone 6, no date set
k26_client(16, 'Zone 1', 'wednesday', ['active' => 0]); // inactive: never pulled in

k26_order(31570, 10, '2026-12-01', 'Zone 6', '2026-12-11');   // the 31570 case
k26_order(31369, 11, '2026-11-24', 'Zone 3', '2026-12-03');   // the 31369 case
k26_order(500, 10, '2026-12-02', ' zone 6 ');                 // moved, no date: Wed Dec 2 -> Fri Dec 11
k26_order(501, 10, '2026-12-01', 'Zone 1');                   // same owner, HOME zone: Wed Dec 9
k26_order(502, 12, '2026-11-30', 'Zone 6');                   // ordinary Zone 6: Fri Dec 11
k26_order(503, 13, '2026-12-01', '');                         // no order zone: Wed Dec 9
k26_order(504, 13, '2026-12-01', 'Apt 4');                    // address line, not a zone: Wed Dec 9
k26_order(505, 15, '2026-12-02', 'ZONE  6');                  // moved, no date, owner has no override
k26_order(506, 16, '2026-12-02', 'Zone 6');                   // inactive owner
k26_order(507, 12, '2026-12-01', 'Zone 6', '', ['status' => 'wc-cancelled']); // excluded status

// ---------------------------------------------------------------------------
// 3. The 31570 case
// ---------------------------------------------------------------------------
$z6 = k26_zone_run(['Zone 6'], '2026-12-11', '2026-12-11');
$ok(in_array(31570, ids_sorted($z6), true), '31570: on the Zone 6 zone run for Fri 2026-12-11');
$batch6 = k26_batch('Zone 6', '2026-12-11');
$ok(in_array(31570, $batch6['order_ids'], true), '31570: in the Zone 6 batch for 2026-12-11');
$ok(!in_array(31570, ids_sorted(k26_zone_run(['Zone 1'], '2026-12-09', '2026-12-09')), true), '31570: absent from the Zone 1 run for Wed 2026-12-09');
$ok(!in_array(31570, k26_batch('Zone 1', '2026-12-09')['order_ids'], true), '31570: absent from the Zone 1 batch for 2026-12-09');
$ok(!in_array(31570, ids_sorted(k26_zone_run(['Zone 1'], '2026-12-11', '2026-12-11')), true), '31570: not on a Zone 1 run for its own date either (zone is the order\'s)');
$ok(in_array(31570, ids_sorted(k26_date_run('2026-12-11')), true), '31570: on the date-mode Friday 2026-12-11 slips');
$ok(!in_array(31570, ids_sorted(k26_date_run('2026-12-09')), true), '31570: not on the date-mode Wednesday slips');

$row31570 = array_values(array_filter($z6, static fn($o) => (int) $o['order_id'] === 31570))[0];
$eq('Zone 6', $row31570['effective_zone'], '31570: the selected row carries effective_zone');
$slip31570 = k26_priv('build_slips', [$row31570], k26_slips()->get_clients_for_zones_driver(['Zone 6'], '2026-12-11', '2026-12-11'), true)[0];
$eq('Zone 6', $slip31570['zone'], '31570: its slip prints Zone 6');
$eq('Friday, December 11, 2026', $slip31570['delivery_date'], '31570: its slip prints the order date');
$ok(strpos(k26_priv('render_html', [$slip31570], false), 'Zone 6') !== false, '31570: Zone 6 is in the rendered packer slip');

// ---------------------------------------------------------------------------
// 4. The 31369 case
// ---------------------------------------------------------------------------
$eq([31369], ids_sorted(k26_zone_run(['Zone 3'], '2026-12-03', '2026-12-03')), '31369: on Zone 3 for Thu 2026-12-03 (no Zone 3 client at all)');
$eq([31369], k26_batch('Zone 3', '2026-12-03')['order_ids'], '31369: in the Zone 3 batch for 2026-12-03');
$ok(!in_array(31369, ids_sorted(k26_zone_run(['Zone 6'], '2026-12-04', '2026-12-04')), true), '31369: absent from Zone 6 for Fri 2026-12-04');
$ok(!in_array(31369, ids_sorted(k26_zone_run(['Zone 6'], '2026-12-03', '2026-12-03')), true), '31369: absent from Zone 6 on its own date');
$eq([31369], ids_sorted(k26_date_run('2026-12-03')), '31369: on the date-mode Thursday slips');

// ---------------------------------------------------------------------------
// 5. Computed date from the order zone
// ---------------------------------------------------------------------------
$z6ids = ids_sorted($z6);
$ok(in_array(500, $z6ids, true), 'computed: client Zone 1/Wed, order Zone 6, no date, created Wed Dec 2 -> on Zone 6 Fri Dec 11');
$row500 = array_values(array_filter($z6, static fn($o) => (int) $o['order_id'] === 500))[0];
$eq('2026-12-11', $row500['delivery_occurrence'], 'computed: the occurrence is Fri 2026-12-11 (the order zone\'s day)');
$ok(!in_array(500, ids_sorted(k26_zone_run(['Zone 1'], '2026-12-09', '2026-12-09')), true), 'computed: it left the Zone 1 Wednesday run');
$ok(!in_array(500, ids_sorted(k26_date_run('2026-12-09')), true), 'computed: it left the date-mode Wednesday slips');
$ok(in_array(505, ids_sorted(k26_date_run('2026-12-11')), true), 'computed: an owner with NO override is pulled onto Friday by the order shipping zone alone');
$ok(in_array(505, $z6ids, true), 'computed: and onto the Zone 6 zone run');

// ---------------------------------------------------------------------------
// 6. No leak, and who is never pulled in
// ---------------------------------------------------------------------------
$eq([500, 502, 505, 31570], $z6ids, 'Zone 6 / Dec 11 = the Zone 6 orders only');
$week6 = ids_sorted(k26_zone_run(['Zone 6'], '2026-12-07', '2026-12-13'));
$eq([500, 502, 505, 31570], $week6, 'no leak: over the whole week the extra owner\'s Zone 1 order 501 is not on Zone 6');
$ok(!in_array(506, $week6, true), 'an inactive owner is not pulled in by an order zone');
$ok(!in_array(507, $week6, true), 'an excluded-status order is not selected');
$eq([500, 502, 505, 31570], $batch6['order_ids'] === [] ? [] : ids_sorted(array_map(static fn($id) => ['order_id' => $id], $batch6['order_ids'])),
    'the Zone 6 batch has exactly the same membership as the zone run');

// ---------------------------------------------------------------------------
// 7. Unchanged behaviour
// ---------------------------------------------------------------------------
$eq([501, 503, 504], ids_sorted(k26_zone_run(['Zone 1'], '2026-12-09', '2026-12-09')), 'unchanged: order zone equal / absent / not a zone -> the Zone 1 Wednesday run as before');
$eq([501, 503, 504], ids_sorted(k26_date_run('2026-12-09')), 'unchanged: the date-mode Wednesday slips as before');
$eq([501, 503, 504], k26_batch('Zone 1', '2026-12-09')['order_ids'], 'unchanged: the Zone 1 batch');
// Without the K26 arguments the range is the pre-K26 selection (no zone filter).
$g = k26_slips();
$eq([501, 503, 504], ids_sorted($g->get_orders_for_delivery_range($g->get_clients_for_zones(['Zone 1']), '2026-12-09', '2026-12-09')),
    'unchanged: a caller passing no zones / dates gets the profile-zone clients and no zone filter');
// One zone lookup per client query — never one per client.
k26_query()->zone_lookups = 0;
k26_zone_run(['Zone 6'], '2026-12-11', '2026-12-11');
$eq(1, k26_query()->zone_lookups, 'the shipping-zone owner lookup is ONE order query for the run');

// ---------------------------------------------------------------------------
// 8. slip_fields()
// ---------------------------------------------------------------------------
$profile = [
    'delivery_area_name' => 'Zone 1', 'delivery_day' => 'wednesday', 'delivery_initials' => 'PRF',
    'delivery_street_name' => '1 Profile St', 'delivery_city' => 'Moncton', 'delivery_postal_code' => 'E1C 0P0',
    'first_name' => 'Pat', 'last_name' => 'Profile', 'client_phone_1' => '506-555-0101', 'client_phone_2' => '506-555-0102',
    'payment_method' => 'cheque', 'delivery_fee' => '5.00', 'client_contribution' => '25.00', 'client_type' => 'Private',
    'alternate_contact_name' => 'Alt Profile', 'alternate_contact_phone_1' => '506-555-0103', 'alternate_contact_phone_2' => '506-555-0104',
];
$meal = ['wc_product_id' => 1001, 'quantity' => 2, 'order_item_name' => 'Meal', 'line_total' => '20.00'];
$all_order = [
    'order_id' => 900, 'items' => [
        $meal,
        ['wc_product_id' => $FEE_ID,  'quantity' => 1, 'order_item_name' => 'Delivery Fee', 'line_total' => '3.50'],
        ['wc_product_id' => $CONT_ID, 'quantity' => 1, 'order_item_name' => 'Contribution', 'line_total' => '20.00'],
    ],
    'shipping_first_name' => 'Olive', 'shipping_last_name' => 'Order', 'shipping_address_1' => '9 Order Ave',
    'shipping_zone_raw' => 'zone 6', 'shipping_city' => 'Dieppe', 'shipping_postcode' => 'E1A 9Z9', 'shipping_phone' => '506-555-0202',
    'billing_first_name' => 'Bill', 'billing_last_name' => 'Payer', 'billing_phone' => '506-555-0201', 'payment_method' => 'cod', 'mealsdb_payment_method' => 'cash',
    'mealsdb_delivery_initials' => 'ORD', 'mealsdb_alt_contact_name' => 'Alt Order',
    'mealsdb_alt_contact_phone_1' => '506-555-0203', 'mealsdb_alt_contact_phone_2' => '506-555-0204', 'mealsdb_client_type' => 'SDNB',
];
$eq([
    'zone' => 'Zone 6', 'street' => '9 Order Ave', 'city' => 'Dieppe', 'postal' => 'E1A 9Z9',
    'client_name' => 'Olive Order', 'phone' => '506-555-0201', 'phone_secondary' => '506-555-0202',
    'payment_method' => 'cash', 'delivery_fee' => 3.5, 'client_contribution' => 20.0, 'contribution_line_present' => true,
    'initials' => 'ORD', 'alt_contact_name' => 'Alt Order', 'alt_contact_phone_1' => '506-555-0203',
    'alt_contact_phone_2' => '506-555-0204', 'client_type' => 'SDNB',
], $Z::slip_fields($all_order, $profile, $FEE), 'slip_fields: every field comes from the order when the order has a value');

$eq([
    'zone' => 'Zone 1', 'street' => '1 Profile St', 'city' => 'Moncton', 'postal' => 'E1C 0P0',
    'client_name' => 'Pat Profile', 'phone' => '506-555-0101', 'phone_secondary' => '506-555-0102',
    'payment_method' => 'cheque', 'delivery_fee' => 5.0, 'client_contribution' => 25.0, 'contribution_line_present' => false,
    'initials' => 'PRF', 'alt_contact_name' => 'Alt Profile', 'alt_contact_phone_1' => '506-555-0103',
    'alt_contact_phone_2' => '506-555-0104', 'client_type' => 'Private',
], $Z::slip_fields(['order_id' => 901, 'items' => [$meal]], $profile, $FEE), 'slip_fields: an order with none of them set resolves every field from the profile (pre-K26)');

// Each field alone: only that field moves off the profile.
$base = $Z::slip_fields(['items' => [$meal]], $profile, $FEE);
foreach ([
    ['shipping_zone_raw', 'Zone 3', 'zone', 'Zone 3'],
    ['billing_phone', '111-222-3333', 'phone', '111-222-3333'],
    ['shipping_phone', '111-222-4444', 'phone_secondary', '111-222-4444'],
    ['mealsdb_payment_method', 'cash', 'payment_method', 'cash'],
    ['mealsdb_delivery_initials', 'XYZ', 'initials', 'XYZ'],
    ['mealsdb_alt_contact_name', 'Someone', 'alt_contact_name', 'Someone'],
    ['mealsdb_alt_contact_phone_1', '111-222-5555', 'alt_contact_phone_1', '111-222-5555'],
    ['mealsdb_alt_contact_phone_2', '111-222-6666', 'alt_contact_phone_2', '111-222-6666'],
    ['mealsdb_client_type', 'Veteran', 'client_type', 'Veteran'],
] as [$order_key, $value, $field, $want]) {
    $got = $Z::slip_fields(['items' => [$meal], $order_key => $value], $profile, $FEE);
    $eq(array_merge($base, [$field => $want]), $got, "slip_fields: order {$order_key} -> {$field}, nothing else changes");
    $eq($base, $Z::slip_fields(['items' => [$meal], $order_key => '   '], $profile, $FEE), "slip_fields: blank order {$order_key} falls back to the profile");
}

// Name: shipping, then billing, then profile.
$eq('Bill Payer', $Z::slip_fields(['billing_first_name' => 'Bill', 'billing_last_name' => 'Payer'], $profile, $FEE)['client_name'], 'name: billing when shipping is blank');
$eq('Olive', $Z::slip_fields(['shipping_first_name' => 'Olive', 'billing_first_name' => 'Bill'], $profile, $FEE)['client_name'], 'name: shipping wins over billing');

// Address: all or nothing.
$addr = $Z::slip_fields(['shipping_address_1' => '9 Order Ave', 'shipping_city' => '', 'shipping_postcode' => ''], $profile, $FEE);
$eq(['9 Order Ave', '', ''], [$addr['street'], $addr['city'], $addr['postal']], 'address: an order street takes the order city/postal even when blank — never the profile\'s');
$addr = $Z::slip_fields(['shipping_address_1' => '', 'shipping_city' => 'Dieppe', 'shipping_postcode' => 'E1A 9Z9'], $profile, $FEE);
$eq(['1 Profile St', 'Moncton', 'E1C 0P0'], [$addr['street'], $addr['city'], $addr['postal']], 'address: no order street -> the whole profile address, order city/postal ignored');

// Delivery fee: the order line wins even at $0; the profile only with no line.
$fee_line = static fn($total) => ['items' => [$meal, ['wc_product_id' => $FEE_ID, 'quantity' => 1, 'line_total' => $total]]];
$eq(0.0, $Z::slip_fields($fee_line('0.00'), $profile, $FEE)['delivery_fee'], 'delivery fee: a $0 delivery-fee line -> 0, not the profile fee');
$eq(7.25, $Z::slip_fields($fee_line('7.25'), $profile, $FEE)['delivery_fee'], 'delivery fee: the line total');
$eq(5.0, $Z::slip_fields(['items' => [$meal]], $profile, $FEE)['delivery_fee'], 'delivery fee: no line -> the profile fee');

// Contribution: amount from the line; the profile amount only for a line with none.
$cont_line = static fn($total) => ['items' => [$meal, ['wc_product_id' => $CONT_ID, 'quantity' => 1, 'line_total' => $total]]];
$f = $Z::slip_fields($cont_line('18.00'), $profile, $FEE);
$eq([18.0, true], [$f['client_contribution'], $f['contribution_line_present']], 'contribution: the line total, line present');
$f = $Z::slip_fields($cont_line(''), $profile, $FEE);
$eq([25.0, true], [$f['client_contribution'], $f['contribution_line_present']], 'contribution: a line with no amount -> the profile amount, still collected');
$f = $Z::slip_fields(['items' => [$meal]], $profile, $FEE);
$eq(false, $f['contribution_line_present'], 'contribution: no line -> not collected on this order');

// --- on every printed surface ---------------------------------------------
$clients900 = [90 => $profile + ['wp_user_id' => 90, 'client_id' => 90]];
$wc = new WC_Order(); $wc->id = 900; $wc->total = 40.0; $wc->tax = 0.0; $wc->payment_method = '';
$GLOBALS['_pdf_slip_wc_orders'][900] = $wc;
$wc = new WC_Order(); $wc->id = 901; $wc->total = 40.0; $wc->tax = 0.0; $wc->payment_method = '';
$GLOBALS['_pdf_slip_wc_orders'][901] = $wc;

$o900 = $all_order + ['wp_user_id' => 90, 'date_created_gmt' => '2026-12-02 03:00:00'];
$slip = k26_priv('build_slips', [$o900], $clients900, true)[0];
$eq(['ORD', 'Zone 6'], [$slip['initials'], $slip['zone']], 'packer slip data: order initials + order zone');
$d = $slip['driver'];
$eq(['Olive Order', '9 Order Ave', 'Dieppe', 'E1A 9Z9', '506-555-0201', '506-555-0202', 'Alt Order', '506-555-0203', 'SDNB'],
    [$d['client_name'], $d['street'], $d['city'], $d['postal'], $d['phone'], $d['phone_secondary'], $d['contact_name'], $d['contact_phone'], $d['client_type']],
    'driver block data: the order\'s name, address, phones, alternate contact and client type');
// SDNB collect from the ORDER's fee (3.50) and contribution (20.00): 23.50 — the profile says 5 + 25.
$eq(23.5, $d['collect_amount'], 'SDNB collect uses the order fee line + order contribution line');

$packer_html = k26_priv('render_html', [$slip], false);
$ok(strpos($packer_html, 'ORD') !== false && strpos($packer_html, 'Zone 6') !== false && strpos($packer_html, 'PRF') === false,
    'packer slip HTML prints the order initials and zone, not the profile\'s');
$driver_html = k26_priv('render_html', [$slip], true);
foreach (['Olive Order', '9 Order Ave', 'Dieppe', '506-555-0201', 'Collect: $23.50'] as $needle) {
    $ok(strpos($driver_html, $needle) !== false, "driver slip HTML prints the order value: {$needle}");
}
foreach (['Pat Profile', '1 Profile St', '506-555-0101'] as $needle) {
    $ok(strpos($driver_html, $needle) === false, "driver slip HTML does not print the profile value: {$needle}");
}
$snapshot = k26_priv('batch_data_from_slips', [$slip])['doc4_orders'][0];
$eq(['ORD', 'Olive Order', '9 Order Ave', 'Dieppe', 'E1A 9Z9', '506-555-0201', '506-555-0202', 'Alt Order', '506-555-0203', 23.5],
    [$snapshot['initials'], $snapshot['client_name'], $snapshot['street'], $snapshot['city'], $snapshot['postal'], $snapshot['phone'],
     $snapshot['phone_secondary'], $snapshot['contact_name'], $snapshot['contact_phone'], $snapshot['collect_amount']],
    'persisted doc 4 snapshot holds the order\'s values');
$doc4 = MealsDB_Slip_PDF_Generator::driver_block_inner_html($snapshot);
foreach (['Olive Order', '9 Order Ave', 'Dieppe E1A 9Z9', '506-555-0201', '506-555-0202', '(Alt Order) 506-555-0203', 'Collect: $23.50'] as $needle) {
    $ok(strpos($doc4, $needle) !== false, "doc 4 block prints the order value: {$needle}");
}
$ok(strpos($doc4, 'Profile') === false, 'doc 4 block prints nothing from the profile');

// The same order with nothing set prints the profile — the pre-K26 output.
$slip = k26_priv('build_slips', [['order_id' => 901, 'wp_user_id' => 90, 'items' => [$meal], 'date_created_gmt' => '2026-12-02 03:00:00']], $clients900, true)[0];
$d = $slip['driver'];
// K26.1 precedence: the order's stamped _mealsdb_payment_method, then the
// profile, and the WooCommerce gateway id ONLY when both are blank.
$pm = static fn(array $order, array $client) => $Z::slip_fields($order + ['items' => [$meal]], $client + $profile, $FEE)['payment_method'];
$eq('cash', $pm(['mealsdb_payment_method' => 'cash', 'payment_method' => 'cod'], ['payment_method' => 'cheque']), 'payment method: meta cash + gateway cod -> cash');
$eq('cash', $pm(['payment_method' => 'cod'], ['payment_method' => 'cash']), 'payment method: no meta, profile cash, gateway cod -> cash');
$eq('e-transfer', $pm(['payment_method' => 'cod'], ['payment_method' => 'e-transfer']), 'payment method: no meta, profile e-transfer, gateway cod -> e-transfer');
$eq('cod', $pm(['payment_method' => 'cod'], ['payment_method' => '']), 'payment method: no meta, no profile value, gateway cod -> cod (pre-K26)');
$eq('cod', $pm(['mealsdb_payment_method' => '  ', 'payment_method' => 'cod'], ['payment_method' => '  ']), 'payment method: whitespace meta and profile count as blank');
$eq('', $pm([], ['payment_method' => '']), 'payment method: nothing anywhere -> blank');
$eq($base, $Z::slip_fields(['items' => [$meal], 'payment_method' => 'cod'], $profile, $FEE), 'payment method: a gateway id alone never moves a field off the profile');

$eq(['PRF', 'Zone 1', 'Pat Profile', '1 Profile St', 'Moncton', 'E1C 0P0', '506-555-0101', '506-555-0102', 'Alt Profile', '506-555-0103', 'Private'],
    [$slip['initials'], $slip['zone'], $d['client_name'], $d['street'], $d['city'], $d['postal'], $d['phone'], $d['phone_secondary'], $d['contact_name'], $d['contact_phone'], $d['client_type']],
    'an order with no order-sourced values prints the profile on the slip');
// Private, profile payment method cheque, profile fee 5.00, no fee line: collect the fee only.
$eq(5.0, $d['collect_amount'], 'Private collect (pre-K26): non-cash -> the profile delivery fee');

// --- the collect formulas receive the order's inputs ------------------------
$collect = static function (array $order_extra, array $client_extra = []) use ($profile, $meal) {
    static $n = 950;
    $n++;
    $wc = new WC_Order(); $wc->id = $n; $wc->total = 40.0; $wc->tax = 0.0; $wc->payment_method = '';
    $GLOBALS['_pdf_slip_wc_orders'][$n] = $wc;
    $order = $order_extra + ['order_id' => $n, 'wp_user_id' => 90, 'items' => [$meal], 'date_created_gmt' => '2026-12-02 03:00:00'];
    $slip  = k26_priv('build_slips', [$order], [90 => $client_extra + $profile + ['wp_user_id' => 90]], true)[0];
    return $slip['driver']['collect_amount'];
};
$fee_item  = static fn($t) => ['wc_product_id' => $FEE_ID, 'quantity' => 1, 'line_total' => $t];
$cont_item = static fn($t) => ['wc_product_id' => $CONT_ID, 'quantity' => 1, 'line_total' => $t];

// Private (K26.1): the order's stamped MealsDB payment method, then the
// profile; the WooCommerce gateway id never outranks either.
$eq(45.0, $collect(['mealsdb_payment_method' => 'cash', 'payment_method' => 'cod']), 'Private: meta cash + gateway cod (profile cheque) -> total + profile fee');
$eq(42.0, $collect(['mealsdb_payment_method' => 'cash', 'items' => [$meal, $fee_item('2.00')]]), 'Private: meta cash + order fee line -> total + ORDER fee');
$eq(5.0, $collect(['mealsdb_payment_method' => 'cheque'], ['payment_method' => 'cash']), 'Private: meta cheque (profile cash) -> the order wins, fee only');
$eq(45.0, $collect(['payment_method' => 'cod'], ['payment_method' => 'cash']), 'Private: no meta, profile cash, gateway cod -> cash: total + fee (the K26 regression)');
$eq(45.0, $collect(['payment_method' => 'cheque'], ['payment_method' => 'cash']), 'Private: no meta, profile cash, gateway cheque -> still cash');
$eq(5.0, $collect(['payment_method' => 'cod'], ['payment_method' => 'e-transfer']), 'Private: no meta, profile e-transfer, gateway cod -> fee only');
$eq(5.0, $collect(['payment_method' => 'cod'], ['payment_method' => '']), 'Private: no meta, no profile value, gateway cod -> cod, fee only (pre-K26)');
$eq(45.0, $collect(['payment_method' => 'cash'], ['payment_method' => '']), 'Private: no meta, no profile value, gateway cash -> the last resort still counts');
$eq(45.0, $collect(['mealsdb_payment_method' => ' Cash ']), 'Private: a hand-typed " Cash " on the order takes the cash branch');
$eq(0.0, $collect(['mealsdb_payment_method' => 'cheque', 'items' => [$meal, $fee_item('0.00')]]), 'Private: a $0 fee line on a non-cash order -> nothing to collect');
// SDNB / Veteran by the ORDER's client type, on a Private profile.
$eq(5.0, $collect(['mealsdb_client_type' => 'SDNB']), 'SDNB (order client type): no fee/contribution line -> profile fee, no contribution');
$eq(23.5, $collect(['mealsdb_client_type' => 'SDNB', 'items' => [$meal, $fee_item('3.50'), $cont_item('20.00')]]), 'SDNB: order fee + order contribution');
$eq(28.5, $collect(['mealsdb_client_type' => 'Veteran', 'items' => [$meal, $fee_item('3.50'), $cont_item('')]]), 'VAC: contribution line with no amount -> profile contribution');
$eq(20.0, $collect(['mealsdb_client_type' => 'Veteran', 'items' => [$meal, $fee_item('0.00'), $cont_item('20.00')]]), 'VAC: $0 fee line + order contribution');
// And the other way: a government profile, the order says Private.
$eq(45.0, $collect(['mealsdb_client_type' => 'Private', 'mealsdb_payment_method' => 'cash'], ['client_type' => 'SDNB']), 'order client type Private on an SDNB profile -> the Private formula');

// ---------------------------------------------------------------------------
// 9. The unslipped classifier
// ---------------------------------------------------------------------------
$nd   = MealsDB_Delivery_Slip_Generator::non_deliverable_product_id_set();
$excl = MealsDB_WC_Order_Query::excluded_order_statuses();
$cl   = ['active' => 1, 'delivery_area_name' => 'Zone 1', 'delivery_day' => 'wednesday'];
$ord  = static fn(array $extra = []) => $extra + ['status' => 'wc-processing', 'date_created_gmt' => '2026-12-01 03:00:00',
    'shipping_zone_raw' => '', 'items' => [$meal]];
$why  = static fn(array $order, ?array $client, ?string $override = null) => $Z::unslipped_reason($order, $client, $override, $excl, $nd);

$eq('Zone 9 has no delivery day', $why($ord(['shipping_zone_raw' => 'Zone 9']), $cl), 'unslipped (a): the effective zone has no scheduled day');
$eq('Zone 9 has no delivery day', $why($ord(['shipping_zone_raw' => 'Zone 9']), $cl, '2026-12-11'), 'unslipped (a): even with a delivery date set');
$eq('Nowhere has no delivery day', $why($ord(), ['delivery_area_name' => 'Nowhere', 'delivery_day' => 'wednesday'] + $cl), 'unslipped (a): the client\'s own zone is unscheduled');
$eq('No delivery date could be worked out', $why($ord(['date_created_gmt' => '']), $cl), 'unslipped (b): no override and no usable creation date');
$eq('No delivery date could be worked out', $why($ord(), ['delivery_day' => 'someday'] + $cl), 'unslipped (b): the stored day is not a weekday');
$eq('Delivery date is a Friday; Zone 1 delivers Wednesday', $why($ord(), $cl, '2026-12-11'), 'unslipped (c): the date is off the zone\'s day');
$eq('Delivery date is a Saturday; Zone 6 delivers Friday', $why($ord(['shipping_zone_raw' => 'Zone 6']), $cl, '2026-12-12'), 'unslipped (c): judged against the ORDER zone');
$eq('Delivery date is a Thursday; Zone 1 delivers Wednesday', $why($ord(), ['delivery_day' => 'thursday'] + $cl), 'unslipped (c): a computed date on a stale stored day');

$eq(null, $why($ord(), $cl), 'not unslipped: computed Wednesday date in a Wednesday zone');
$eq(null, $why($ord(['shipping_zone_raw' => 'Zone 6']), $cl, '2026-12-11'), 'not unslipped: the 31570 shape (order Zone 6, Friday date)');
$eq(null, $why($ord(['shipping_zone_raw' => 'Zone 6']), $cl), 'not unslipped: moved order, computed Friday date');
foreach (['wc-cancelled', 'wc-pending', 'wc-refunded', 'wc-checkout-draft'] as $status) {
    $eq(null, $why($ord(['status' => $status, 'shipping_zone_raw' => 'Zone 9']), $cl), "never listed: status {$status}");
}
$eq(null, $why($ord(['shipping_zone_raw' => 'Zone 9', 'items' => [$fee_item('5.00'), $cont_item('20.00')]]), $cl), 'never listed: fee/contribution lines only (nothing deliverable)');
$eq(null, $why($ord(['shipping_zone_raw' => 'Zone 9', 'items' => []]), $cl), 'never listed: no items');
$eq(null, $why($ord(['shipping_zone_raw' => 'Zone 9']), null), 'never listed: no client');
$eq(null, $why($ord(['shipping_zone_raw' => 'Zone 9']), ['active' => 0] + $cl), 'never listed: inactive client');

// --- the panel list ---------------------------------------------------------
/** Panel world: the slip-check query + the active-client query. */
class K26PanelQuery {
    public static array $orders = [];
    public static int $calls = 0;
}
$GLOBALS['wpdb']->get_results_handler = static function ($query, $args) {
    if (count($args) === 1 && is_array($args[0])) { $args = $args[0]; }
    if (strpos($query, 'meals_clients') !== false) {
        $uids = array_map('intval', $args);
        // "Any record" lookup (active or not) vs the active-client loader.
        $any = strpos($query, 'DISTINCT wp_user_id') !== false;
        return array_values(array_filter($GLOBALS['K26']['clients'], static fn($c) => ($any || (int) $c['active'] === 1) && in_array((int) $c['wp_user_id'], $uids, true)));
    }
    K26PanelQuery::$calls++;
    if (strpos($query, 'wc_order_addresses') !== false) {            // attach_slip_columns: addresses
        return array_values(array_map(static fn($o) => [
            'order_id' => $o['order_id'], 'payment_method' => '', 'shipping_zone_raw' => $o['zone'],
            'shipping_first_name' => $o['ship_first'] ?? '', 'shipping_last_name' => '',
        ], array_filter(K26PanelQuery::$orders, static fn($o) => in_array((int) $o['order_id'], array_map('intval', $args), true))));
    }
    if (strpos($query, 'woocommerce_order_items') !== false) {       // get_order_items
        return array_values(array_map(static fn($o) => [
            'order_item_id' => $o['order_id'] * 10, 'order_id' => $o['order_id'], 'order_item_name' => 'Meal',
            'wc_product_id' => $o['pid'] ?? 1001, 'quantity' => 1, 'line_subtotal' => '10', 'line_tax' => '0', 'line_total' => '10',
        ], K26PanelQuery::$orders));
    }
    if (strpos($query, 'meta_key IN') !== false) {                   // attach_slip_columns: meta
        return [];
    }
    if (strpos($query, 'delivery_date_override') !== false) {        // the candidate query
        return array_values(array_map(static fn($o) => [
            'order_id' => $o['order_id'], 'wp_user_id' => $o['uid'], 'status' => 'wc-processing',
            'date_created_gmt' => $o['created'] . ' 03:00:00', 'total_amount' => '10', 'tax_amount' => '0',
            'delivery_date_override' => $o['override'] ?? null,
        ], K26PanelQuery::$orders));
    }
    return [];
};
// "Today" = Wed 2026-12-09. Window: Dec 2 .. Dec 23; undated orders from Nov 25.
K26PanelQuery::$orders = [
    ['order_id' => 701, 'uid' => 10, 'created' => '2026-12-01', 'zone' => 'Zone 9'],                              // (a), no date -> created 8 days ago: listed
    ['order_id' => 702, 'uid' => 13, 'created' => '2026-12-01', 'zone' => '', 'override' => '2026-12-11'],          // (c) Friday in Zone 1
    ['order_id' => 703, 'uid' => 13, 'created' => '2026-12-01', 'zone' => ''],                                     // fine (Wed Dec 9)
    ['order_id' => 704, 'uid' => 10, 'created' => '2026-12-01', 'zone' => 'Zone 6', 'override' => '2026-12-11', 'ship_first' => 'Olive'], // 31570 shape: fine
    ['order_id' => 705, 'uid' => 13, 'created' => '2026-10-01', 'zone' => '', 'override' => '2026-12-30'],          // (c) but outside the window
    ['order_id' => 706, 'uid' => 13, 'created' => '2026-11-20', 'zone' => 'Zone 9'],                               // (a) undated but 19 days old
    ['order_id' => 707, 'uid' => 16, 'created' => '2026-12-01', 'zone' => 'Zone 9'],                               // inactive client
    ['order_id' => 708, 'uid' => 13, 'created' => '2026-12-01', 'zone' => 'Zone 9', 'pid' => $FEE_ID],             // nothing deliverable
    ['order_id' => 709, 'uid' => 99, 'created' => '2026-12-01', 'zone' => 'Zone 9', 'ship_first' => 'Newcomer'],   // NO client record: listed
    ['order_id' => 710, 'uid' => 13, 'created' => '2026-12-01', 'zone' => '', 'override' => '2026-12-04'],          // (c) Friday, inside the window (5 days ago)
];
K26PanelQuery::$calls = 0;
$panel = MealsDB_Unslipped_Orders::find('2026-12-09');
$eq([710, 702, 701, 709], array_column($panel, 'order_id'), 'panel: the unslipped orders in the window — dated first (soonest first), undated last');
$eq(['Newcomer', 'Zone 9', '', 'The customer has no Meals DB client record'],
    [$panel[3]['client_name'], $panel[3]['zone'], $panel[3]['delivery_date'], $panel[3]['reason']],
    'panel row: a customer with no client record is listed, named from the order (707, an INACTIVE record, is still not)');
$eq([
    'order_id' => 702, 'client_name' => 'Prof13 Client', 'zone' => 'Zone 1', 'delivery_date' => '2026-12-11',
    'reason' => 'Delivery date is a Friday; Zone 1 delivers Wednesday',
], $panel[1], 'panel row: order, client, effective zone, delivery date, reason');
$eq(['', 'Zone 9', 'Zone 9 has no delivery day'], [$panel[2]['delivery_date'], $panel[2]['zone'], $panel[2]['reason']], 'panel row: an undated order shows its effective zone and reason');
$eq(4, K26PanelQuery::$calls, 'panel: a fixed four order queries for ten candidates (candidates, items, addresses, meta) — not one per order');
K26PanelQuery::$orders = [K26PanelQuery::$orders[2], K26PanelQuery::$orders[3]];
$eq([], MealsDB_Unslipped_Orders::find('2026-12-09'), 'panel: nothing unslipped -> empty (the panel is hidden)');

// --- the 31980 shape: a new checkout customer with no MealsDB client --------
// The customer registered at checkout on Sat Dec 12; no zone on the order, no
// _delivery_date (the K24 online default had no active client to work from).
// No client record -> on no Zone 5 slip, and before this fix the panel
// skipped it too. Fixture ids and names are made up.
$GLOBALS['_pdf_slip_options']['mealsdb_zone_delivery_schedule']['Zone 5'] = ['day' => 'Friday', 'label' => 'Friday'];
K26PanelQuery::$orders = [
    ['order_id' => 801, 'uid' => 50, 'created' => '2026-12-12', 'zone' => '', 'ship_first' => 'Nina'],
    ['order_id' => 802, 'uid' => 51,   'created' => '2026-12-12', 'zone' => 'Zone 5'],                     // no record, zone on the order
    ['order_id' => 803, 'uid' => 52,   'created' => '2026-12-12', 'zone' => '', 'pid' => $FEE_ID],          // no record, nothing deliverable
    ['order_id' => 804, 'uid' => 16, 'created' => '2026-12-12', 'zone' => ''],                             // inactive record
];
$panel = MealsDB_Unslipped_Orders::find('2026-12-14');
$eq([802, 801], array_column($panel, 'order_id'), 'panel (31980 shape): both no-record delivery orders listed; fee-only and inactive-record orders are not');
$eq(['Nina', '', '', 'The customer has no Meals DB client record'],
    [$panel[1]['client_name'], $panel[1]['zone'], $panel[1]['delivery_date'], $panel[1]['reason']],
    'panel (31980 shape): listed with no zone and no date, and says why');
$eq(['Zone 5', '2026-12-18'], [$panel[0]['zone'], $panel[0]['delivery_date']],
    'panel: a no-record order WITH a zone on it shows the zone and its computed date (Fri Dec 18)');
$eq([], array_column(MealsDB_Unslipped_Orders::find('2026-12-30'), 'order_id'),
    'panel (31980 shape): an undated no-record order drops off after UNDATED_DAYS, like any undated order');

// Pure classifier.
$eq('The customer has no Meals DB client record', $Z::no_client_reason($ord(), $excl, $nd), 'no_client_reason: a live delivery order');
$eq(null, $Z::no_client_reason($ord(['status' => 'wc-cancelled']), $excl, $nd), 'no_client_reason: excluded status');
$eq(null, $Z::no_client_reason($ord(['items' => [$fee_item('5.00')]]), $excl, $nd), 'no_client_reason: nothing deliverable');
$eq(null, $Z::no_client_reason($ord(['items' => []]), $excl, $nd), 'no_client_reason: no items');

// The order-edit notice (reason_for_order) for the same order.
$k26_wc_order = static function (int $uid, string $status = 'processing', int $pid = 1001) {
    return new class($uid, $status, $pid) {
        public function __construct(private int $uid, private string $status, private int $pid) {}
        public function get_id(): int { return 801; }
        public function get_customer_id(): int { return $this->uid; }
        public function get_status(): string { return $this->status; }
        public function get_shipping_address_2(): string { return ''; }
        public function get_meta($k, $s = true) { return ''; }
        public function get_date_created() { return null; }
        public function get_items(): array {
            $pid = $this->pid;
            return [new class($pid) {
                public function __construct(private int $pid) {}
                public function get_product_id(): int { return $this->pid; }
                public function get_quantity(): int { return 1; }
                public function get_total(): string { return '10'; }
            }];
        }
    };
};
$eq('The customer has no Meals DB client record', MealsDB_Unslipped_Orders::reason_for_order($k26_wc_order(50), null),
    'order-edit notice: the 31980 shape shows the no-record reason');
$eq(null, MealsDB_Unslipped_Orders::reason_for_order($k26_wc_order(16), null), 'order-edit notice: inactive record -> no notice (unchanged)');
$eq(null, MealsDB_Unslipped_Orders::reason_for_order($k26_wc_order(0), null), 'order-edit notice: no customer -> no notice');
$eq(null, MealsDB_Unslipped_Orders::reason_for_order($k26_wc_order(50, 'cancelled'), null), 'order-edit notice: cancelled -> no notice');
$eq(null, MealsDB_Unslipped_Orders::reason_for_order($k26_wc_order(50, 'processing', $FEE_ID), null), 'order-edit notice: fee-only -> no notice');

// ---------------------------------------------------------------------------
// attach_slip_columns(): two batched queries, every key present, first meta wins
// ---------------------------------------------------------------------------
$seen = []; $seen_args = [];
$GLOBALS['wpdb']->get_results_handler = static function ($query, $args) use (&$seen, &$seen_args) {
    $seen[] = $query; $seen_args[] = is_array($args) ? $args : [];
    if (strpos($query, 'wc_order_addresses') !== false) {
        return [
            ['order_id' => 1, 'payment_method' => 'cod', 'shipping_first_name' => 'A', 'shipping_last_name' => 'B',
             'shipping_address_1' => '1 St', 'shipping_zone_raw' => 'Zone 6', 'shipping_city' => 'Moncton',
             'shipping_postcode' => 'E1C', 'shipping_phone' => '555', 'billing_first_name' => 'C',
             'billing_last_name' => 'D', 'billing_phone' => '444'],
            // order 2: no address rows at all (LEFT JOIN -> NULLs)
            ['order_id' => 2, 'payment_method' => null, 'shipping_first_name' => null, 'shipping_last_name' => null,
             'shipping_address_1' => null, 'shipping_zone_raw' => null, 'shipping_city' => null, 'shipping_postcode' => null,
             'shipping_phone' => null, 'billing_first_name' => null, 'billing_last_name' => null, 'billing_phone' => null],
        ];
    }
    return [
        ['order_id' => 1, 'meta_key' => '_mealsdb_delivery_initials', 'meta_value' => 'FIRST'],
        ['order_id' => 1, 'meta_key' => '_mealsdb_delivery_initials', 'meta_value' => 'DUPLICATE'],
        ['order_id' => 1, 'meta_key' => '_mealsdb_client_type', 'meta_value' => 'SDNB'],
        ['order_id' => 1, 'meta_key' => '_mealsdb_payment_method', 'meta_value' => 'cash'],
    ];
};
$real = new MealsDB_WC_Order_Query($GLOBALS['wpdb']);
$rows = $real->attach_slip_columns([['order_id' => 1, 'x' => 'kept'], ['order_id' => 2], ['order_id' => 3]]);
$eq(2, count($seen), 'attach_slip_columns: two queries for three orders');
$ok(strpos($seen[0], "LEFT JOIN wp_wc_order_addresses sa") !== false && strpos($seen[0], "address_type = 'shipping'") !== false
    && strpos($seen[0], "LEFT JOIN wp_wc_order_addresses ba") !== false && strpos($seen[0], "address_type = 'billing'") !== false,
    'attach_slip_columns: shipping and billing come from LEFT JOINs on wc_order_addresses');
$eq(['kept', 'Zone 6', 'cod', 'A', '444', 'FIRST', 'SDNB', ''],
    [$rows[0]['x'], $rows[0]['shipping_zone_raw'], $rows[0]['payment_method'], $rows[0]['shipping_first_name'], $rows[0]['billing_phone'],
     $rows[0]['mealsdb_delivery_initials'], $rows[0]['mealsdb_client_type'], $rows[0]['mealsdb_alt_contact_name']],
    'attach_slip_columns: columns attached, the first meta row wins, absent meta is blank');
$eq(['cod', 'cash', ''], [$rows[0]['payment_method'], $rows[0]['mealsdb_payment_method'], $rows[1]['mealsdb_payment_method']],
    'attach_slip_columns: the gateway id and the stamped payment method are separate row keys (K26.1)');
$ok(strpos($seen[1], '_mealsdb_payment_method') !== false || strpos(json_encode($seen_args[1] ?? []), '_mealsdb_payment_method') !== false,
    'attach_slip_columns: _mealsdb_payment_method is read in the existing batched meta query');
foreach ([1, 2] as $i) {
    $eq(['', '', '', ''], [$rows[$i]['shipping_zone_raw'], $rows[$i]['payment_method'], $rows[$i]['billing_phone'], $rows[$i]['mealsdb_client_type']],
        'attach_slip_columns: an order with no address rows / no row at all gets blank strings, never null');
}
$eq([], $real->attach_slip_columns([]), 'attach_slip_columns: nothing in, nothing out, no query');
$eq(2, count($seen), 'attach_slip_columns: empty input ran no query');

pdf_slip_finish();
