<?php
/**
 * The LEGACY (pre-K25, payload schema 1) download scenario, used by
 * tests/test-slip-batch-k25.php to prove a schema-1 batch's downloads are
 * byte-identical to what the pre-K25 code produced.
 *
 * slip_legacy_scenario_html() reproduces, through the generator's own
 * (unchanged) legacy entry points, the HTML each of the six legacy downloads
 * hands to dompdf — original / weekend / all × Midland / Jim — for a fixed
 * world, and returns them concatenated. The expected hash in the K25 test was
 * produced by running THIS file against the last pre-K25 commit (1.0.599).
 *
 * Requires tests/fixtures/slip-batch-fake.php to be loaded first.
 */
function slip_legacy_scenario_html(): string {
    slip_reset_env();
    $zone = 'Moncton Downtown';
    $date = '2026-09-09';

    slip_world_client(11, 'AAA');
    slip_world_client(12, 'BBB');
    slip_world_client(13, 'CCC');
    slip_world_client(14, 'DDD');
    // In the original run (created before the batch's 2026-09-04 14:30 UTC).
    slip_world_order(501, 11, $date, '2026-09-02 10:00:00');
    slip_world_order(502, 12, $date, '2026-09-03 11:00:00', '', 30); // chunked: 2 doc-2 pages
    // Weekend orders (created after the batch, before the legacy UTC Sunday bound).
    slip_world_order(503, 13, $date, '2026-09-05 09:00:00');
    slip_world_order(504, 14, $date, '2026-09-04 03:00:00', '2026-09-06 12:00:00'); // QO: wallclock wins
    $GLOBALS['SLIP_WORLD']['orders'][501]['note'] = 'TAKE FROM HOLD - back door';

    $original_created = '2026-09-04 14:30:00';
    $original_snapshot = [
        ['order_number' => '#501', 'initials' => 'AAA', 'take_from_hold' => true,  'client_name' => 'First11 Last11', 'collect_label' => 'Collect: $0.00'],
        ['order_number' => '#502', 'initials' => 'BBB', 'take_from_hold' => false, 'client_name' => 'First12 Last12', 'collect_label' => 'Collect: $0.00'],
    ];
    $weekend_snapshot = [
        ['order_number' => '#504', 'initials' => 'DDD', 'take_from_hold' => false, 'client_name' => 'First14 Last14', 'collect_label' => 'Collect: $0.00'],
        ['order_number' => '#503', 'initials' => 'CCC', 'take_from_hold' => false, 'client_name' => 'First13 Last13', 'collect_label' => 'Collect: $0.00'],
    ];

    $gen = new MealsDB_Slip_PDF_Generator(new MealsDB_Delivery_Slip_Generator(), new MealsDB_Collection_Calculator());
    $priv = static function (string $method, ...$args) use ($gen) {
        $m = new ReflectionMethod('MealsDB_Slip_PDF_Generator', $method);
        $m->setAccessible(true);
        return $m->invoke($gen, ...$args);
    };
    $cq = new MealsDB_Delivery_Slip_Generator();

    // Exactly what generate_packing_slips_combined() does, minus dompdf.
    $packing = static function (array $cover, string $start, string $end) use ($priv, $cq, $zone, $date): string {
        $clients = $cq->get_clients_for_zones([$zone]);
        $orders  = $priv('fetch_orders_for_clients', $clients, $date, $date, $start, $end);
        $slips   = $priv('build_slips', $orders, $clients, false);
        return $priv('render_packing_slips_combined_html', $zone, $date, $cover, $slips);
    };
    $cover = static function (array $snapshot, string $created): array {
        return ['order_count' => count($snapshot), 'orders' => $snapshot, 'created_at' => $created];
    };

    $sunday_utc = '2026-09-06 23:59:59'; // the legacy (UTC) weekend bound

    $out  = "\n--original-midland--\n" . $packing($cover($original_snapshot, $original_created), '', '');
    $out .= "\n--original-jim--\n" . $priv('render_doc4_html', $original_snapshot, $gen->doc2_page_counts($zone, $date, '', ''));
    $out .= "\n--weekend-midland--\n" . $packing($cover($weekend_snapshot, '2026-09-06 13:00:00'), $original_created, $sunday_utc);
    $out .= "\n--weekend-jim--\n" . $priv('render_doc4_html', $weekend_snapshot, $gen->doc2_page_counts($zone, $date, $original_created, $sunday_utc));
    $out .= "\n--all-midland--\n" . $packing($cover($original_snapshot, $original_created), '', $sunday_utc);
    $all  = $gen->build_batch_data([$zone], $date, $date, '', $sunday_utc);
    $out .= "\n--all-jim--\n" . $priv('render_doc4_html', $all['doc4_orders'], $gen->doc2_page_counts($zone, $date, '', $sunday_utc));

    return $out;
}
