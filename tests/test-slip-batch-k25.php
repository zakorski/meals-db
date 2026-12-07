<?php
/**
 * DIRECTIVE K25 — slip batches: freeze the original run, and dedupe weekend
 * runs by order.
 *
 * End to end against the REAL MealsDB_Ajax_Slip_Batch, MealsDB_Slip_Batch,
 * MealsDB_Encryption and MealsDB_Slip_PDF_Generator, over an in-memory order
 * world whose LIVE selection changes between runs (tests/fixtures/
 * slip-batch-fake.php). Batches are generated through the real handlers.
 *
 * A download handler ends in dompdf + exit, so download CONTENT is checked one
 * step earlier: the HTML the generator's by-ID path hands to dompdf, built
 * here with the same calls the handler makes (the handler → generator wiring,
 * argument for argument, is pinned in tests/test-ajax-slip-batch.php).
 *
 *   1. Cutoff, on real orders: 21:00 Atlantic Sunday in, 00:05 Monday out,
 *      wall-clock entry time preferred over date_created_gmt.
 *   2. Frozen original: reprint = the original ids in the original sequence
 *      after the live set changes; a cancelled / re-dated / zone-moved order
 *      still reprints; Jim's padding comes from the same ids (chunked order).
 *   3. Late-dated order lands in the next weekend batch.
 *   4. Dedupe: no order in two batches; second run = only what is new;
 *      nothing new → no_weekend, no row; cancel frees the orders.
 *   5. All: the union in the stated order, cover total + N-of-M across it.
 *   6. Legacy: schema-1 downloads byte-identical to pre-K25; weekend refused.
 *   7. Cancel cascade + audit rows.
 *   8. Concurrency: lock held → no batch.
 *
 * Run: php tests/test-slip-batch-k25.php
 */
require __DIR__ . '/fixtures/slip-batch-fake.php';
require __DIR__ . '/fixtures/slip-legacy-scenario.php';

const ZONE = 'Moncton Downtown';
const DATE = '2026-12-09';                       // Wednesday delivery
const ORIGINAL_CREATED = '2026-12-03 20:00:00';  // Thursday 16:00 AST
const LEGACY_REFUSAL = 'This batch was generated before weekend orders could be separated from it. Weekend orders can only be generated from a batch generated after this update.';
// sha256 of slip_legacy_scenario_html() produced by the last pre-K25 commit
// (plugin 1.0.599). See tests/fixtures/slip-legacy-scenario.php.
const LEGACY_GOLDEN_SHA256 = 'ce5803af68796dd4e1aa3704931fb2a2d4fc9e0de482103bea29cf96ea780029';

function generator(): MealsDB_Slip_PDF_Generator {
    return new MealsDB_Slip_PDF_Generator(new MealsDB_Delivery_Slip_Generator(), new MealsDB_Collection_Calculator());
}
function gen_priv(string $method, ...$args) {
    $m = new ReflectionMethod('MealsDB_Slip_PDF_Generator', $method);
    $m->setAccessible(true);
    return $m->invoke(generator(), ...$args);
}
function ajax_priv(string $method, ...$args) {
    $m = new ReflectionMethod('MealsDB_Ajax_Slip_Batch', $method);
    $m->setAccessible(true);
    return $m->invoke(null, ...$args);
}
function ids_of(int $batch_id): ?array { return MealsDB_Slip_Batch::get($batch_id)['order_ids'] ?? null; }

/** Generate the original through the real handler, stamped ORIGINAL_CREATED. */
function k25_original(): int {
    global $wpdb;
    $GLOBALS['JSON'] = null;
    $_POST = ['zone' => ZONE, 'delivery_date' => DATE];
    MealsDB_Ajax_Slip_Batch::generate_batch();
    $id = (int) (jdata()['batch_id'] ?? 0);
    if ($id > 0) { $wpdb->rows[$id]['created_at'] = ORIGINAL_CREATED; }
    return $id;
}
/** Run a weekend generation; returns the new batch id (0 when none). */
function k25_weekend(int $original, string $created_at = ''): int {
    global $wpdb;
    $GLOBALS['JSON'] = null;
    $_POST = ['batch_id' => $original];
    MealsDB_Ajax_Slip_Batch::generate_weekend();
    $id = (int) (jdata()['batch_id'] ?? 0);
    if ($id > 0 && $created_at !== '') { $wpdb->rows[$id]['created_at'] = $created_at; }
    return $id;
}
/** The Midland HTML a frozen batch's download renders (what dompdf is given). */
function midland_html(array $cover_batch, array $order_ids): string {
    $slips = gen_priv('build_slips_for_order_ids', $order_ids, DATE, false);
    return gen_priv('render_packing_slips_combined_html', ZONE, DATE, ajax_priv('cover_batch', $cover_batch), $slips);
}
/** The order numbers of the packer slips in a Midland document, in sequence. */
function midland_sequence(string $html): array {
    // First page of each order only ("(continued)" pages repeat the header).
    preg_match_all('/<div class="d2-zone-order">[^<]* - Order #(\d+)<\/div>\s*<div class="d2-delivery">[^<]*<\/div>\s*<div class="d2-position">Order \d+ of \d+<\/div>/', $html, $m);
    return array_map('intval', $m[1]);
}
/** [blocks, counts] exactly as download_doc4 builds them for a frozen batch. */
function jim_parts(array $batch): array {
    return ajax_priv(
        'align_snapshot',
        $batch['orders'],
        $batch['order_ids'],
        generator()->doc2_page_counts_for_order_ids($batch['order_ids'], DATE)
    );
}
/** Per doc-4 page: the client name on it, or '' for a blank padding page. */
function jim_pages(array $blocks, array $counts): array {
    $html = gen_priv('render_doc4_html', $blocks, $counts);
    preg_match_all('/<div class="doc4-page[^"]*">(.*?)<\/div>(?=<div class="doc4-page|<\/body>)/s', $html, $m);
    return array_map(static function ($page) {
        return preg_match('/First\d+ Last\d+/', $page, $n) ? $n[0] : '';
    }, $m[1]);
}

/** The standard world: three clients' orders in the original run. */
function k25_world(): SlipFakeWpdb {
    $w = slip_reset_env();
    foreach ([11 => 'AAA', 12 => 'BBB', 13 => 'CCC', 14 => 'DDD', 15 => 'EEE', 16 => 'FFF', 17 => 'GGG'] as $uid => $ini) {
        slip_world_client($uid, $ini);
    }
    slip_world_order(101, 11, DATE, '2026-12-01 10:00:00');
    slip_world_order(102, 12, DATE, '2026-12-02 11:00:00', '', 30);   // 30 items → 2 doc-2 pages
    slip_world_order(103, 13, DATE, '2026-12-03 12:00:00');
    return $w;
}

// ===========================================================================
// 1 — Cutoff on real orders. Original Thu 2026-12-03 20:00 UTC → cutoff is
//     Sunday 23:59:59 AST = Monday 2026-12-07 03:59:59 UTC.
// ===========================================================================
$w = k25_world();
$orig = k25_original();
chk(ids_of($orig), [101, 102, 103], '1: original run froze its three orders in selection order');

slip_world_order(201, 14, DATE, '2026-12-07 01:00:00');                          // 21:00 Atlantic Sunday
slip_world_order(202, 15, DATE, '2026-12-07 04:05:00');                          // 00:05 Atlantic Monday
// Quick Order: date_created_gmt is the operator's Order Date (03:00), the real
// entry time is the wall-clock meta.
slip_world_order(203, 16, DATE, '2026-12-05 03:00:00', '2026-12-07 03:30:00');   // really 23:30 Sunday → in
slip_world_order(204, 17, DATE, '2026-12-05 03:00:00', '2026-12-07 05:00:00');   // really 01:00 Monday → out

$wk = k25_weekend($orig);
chk(ids_of($wk), [203, 201], '1: Sunday 21:00 + Sunday 23:30 (wall clock) in; Monday 00:05 + Monday 01:00 (wall clock) out');
chk_true(!in_array(202, ids_of($wk), true), '1: order at 00:05 Atlantic Monday excluded');
// The pre-K25 UTC bound (23:59:59 UTC Sunday = 19:59 AST) would have missed both.
chk_true('2026-12-07 01:00:00' > '2026-12-06 23:59:59', '1: (the old UTC bound would have dropped the 21:00 order)');

// ===========================================================================
// 2 — Frozen original.
// ===========================================================================
$w = k25_world();
$orig = k25_original();
$original_html = midland_html(MealsDB_Slip_Batch::get($orig), ids_of($orig));
chk(midland_sequence($original_html), [101, 102, 103], '2: original Midland sequence');
chk_true(strpos($original_html, '3 Orders') !== false, '2: cover count = 3');

// New qualifying orders arrive — one sorts BEFORE the originals in the live
// selection, so a live re-render would both grow and reorder the document.
slip_world_order(90, 14, DATE, '2026-11-30 09:00:00', '2026-12-05 14:00:00');
slip_world_order(301, 15, DATE, '2026-12-05 15:00:00');

$live = generator()->build_batch_data([ZONE], DATE, DATE);
chk($live['order_ids'], [90, 101, 102, 103, 301], '2: (the live selection really has changed)');

$batch = MealsDB_Slip_Batch::get($orig);
$html  = midland_html($batch, $batch['order_ids']);
chk(midland_sequence($html), [101, 102, 103], '2: Midland reprint = exactly the original ids, original sequence');
chk($html, $original_html, '2: Midland reprint is byte-identical to the first render');
chk_true(strpos($html, '#90') === false && strpos($html, '#301') === false, '2: the new orders are NOT in the original reprint');
chk_true(strpos($html, 'Order 3 of 3') !== false && strpos($html, 'Order 4 of') === false, '2: N-of-M still runs over 3');

// Jim: the stored snapshot, padded from the SAME ids. Order 102 is chunked
// (2 doc-2 pages), so its block is followed by one blank page.
[$blocks, $counts] = jim_parts($batch);
chk(array_column($blocks, 'order_id'), [101, 102, 103], '2: Jim blocks = the stored snapshot, original sequence');
chk($counts, [1, 2, 1], '2: Jim page counts from the same ids, incl. the chunked (2-page) order');
chk(jim_pages($blocks, $counts), ['First11 Last11', 'First12 Last12', '', 'First13 Last13'],
    '2: Jim blocks land on each order\'s FIRST sheet');
// Doc 2 and doc 4 have the same number of order pages (cover excluded).
chk(substr_count($html, 'class="doc2-page'), array_sum($counts), '2: doc 4 page count mirrors doc 2');
// What the pre-K25 pairing did: the same snapshot against LIVE positional
// counts — order 90 now sits first, so the padding lands a block early.
$live_counts = generator()->doc2_page_counts(ZONE, DATE);
chk($live_counts, [1, 1, 2, 1, 1], '2: (live counts are for a different order list)');
chk_true(jim_pages($batch['orders'], $live_counts) !== jim_pages($blocks, $counts),
    '2: (the old live pairing misaligned Jim\'s blocks — the defect)');

// An original order later CANCELLED, one RE-DATED, one whose client MOVED ZONE
// and one whose client was DEACTIVATED: all drop out of the live selection, all
// still reprint.
$GLOBALS['SLIP_WORLD']['orders'][101]['status'] = 'wc-cancelled';
$GLOBALS['SLIP_WORLD']['orders'][103]['delivery_date'] = '2026-12-16';
$GLOBALS['SLIP_WORLD']['clients'][12]['delivery_area_name'] = 'Sussex';
$GLOBALS['SLIP_WORLD']['clients'][13]['active'] = 0;
$live = generator()->build_batch_data([ZONE], DATE, DATE);
chk($live['order_ids'], [90, 301], '2: (cancelled / re-dated / zone-moved orders left the live selection)');

$html = midland_html($batch, $batch['order_ids']);
chk(midland_sequence($html), [101, 102, 103], '2: cancelled, re-dated and zone-moved orders still reprint, in sequence');
[$blocks, $counts] = jim_parts($batch);
chk(array_column($blocks, 'order_id'), [101, 102, 103], '2: Jim still has all three blocks');
chk($counts, [1, 2, 1], '2: Jim padding still from the same ids');
// Membership + sequence are frozen; item content is current.
$GLOBALS['SLIP_WORLD']['orders'][101]['items'][0]['order_item_name'] = 'Changed Meal';
chk_true(strpos(midland_html($batch, $batch['order_ids']), 'Changed Meal') !== false, '2: item lines render from CURRENT order data');

// An order that no longer exists at all is dropped from BOTH documents (so
// they stay sheet-aligned) and the short reprint is recorded, not silent.
$w->other_inserts = [];
unset($GLOBALS['SLIP_WORLD']['orders'][102]);
chk(midland_sequence(midland_html($batch, $batch['order_ids'])), [101, 103], '2: a deleted order is absent from Midland');
[$blocks, $counts] = jim_parts($batch);
chk(array_column($blocks, 'order_id'), [101, 103], '2: … and its block is dropped from Jim, keeping the rest aligned');
chk($counts, [1, 1], '2: … with matching counts');
$events = array_column(array_column($w->other_inserts, 'data'), 'event');
chk_true(in_array('by_id.orders_missing', $events, true), '2: a short reprint is recorded as a degraded event');

// ===========================================================================
// 3 — Late-dated order: created BEFORE the original run, only qualified after
//     it (its _delivery_date was set to the batch date later).
// ===========================================================================
$w = k25_world();
slip_world_order(80, 14, '', '2026-11-28 10:00:00');          // exists, no delivery date yet
$orig = k25_original();
chk(ids_of($orig), [101, 102, 103], '3: not in the original run (no delivery date at the time)');
$GLOBALS['SLIP_WORLD']['orders'][80]['delivery_date'] = DATE; // dated after the run
$wk = k25_weekend($orig);
chk(ids_of($wk), [80], '3: the late-dated order is in the next weekend batch (no lower creation bound)');
chk_true('2026-11-28 10:00:00' < ORIGINAL_CREATED, '3: (it was created before the original batch — the old window excluded it)');

// ===========================================================================
// 4 — Dedupe + repeatability.
// ===========================================================================
$w = k25_world();
$orig = k25_original();
slip_world_order(401, 14, DATE, '2026-12-05 14:00:00');       // Saturday
$wk1 = k25_weekend($orig, '2026-12-05 20:00:00');
chk(ids_of($wk1), [401], '4: Saturday run picks up Saturday\'s order');

slip_world_order(402, 15, DATE, '2026-12-06 16:00:00');       // Sunday
slip_world_order(403, 16, DATE, '2026-12-06 18:00:00');
$wk2 = k25_weekend($orig, '2026-12-06 23:00:00');
chk_true($wk2 > 0 && $wk2 !== $wk1, '4: a second weekend run creates a second batch (Sunday is not lost)');
chk(ids_of($wk2), [402, 403], '4: second run returns only orders new since the first');

$every = array_merge(ids_of($orig), ids_of($wk1), ids_of($wk2));
chk(count($every), count(array_unique($every)), '4: no order appears in two batches under the same original');
chk(array_map(static fn($r) => (int) $r['batch_id'], MealsDB_Slip_Batch::find_weekend_children($orig)), [$wk1, $wk2],
    '4: both weekend batches hang off the original, oldest first');

$rows_before = count($w->rows);
$audit_before = count($GLOBALS['AUDIT']);
$none = k25_weekend($orig);
chk($none, 0, '4: nothing new → no batch');
chk(jdata()['no_weekend'] ?? null, true, '4: nothing new → no_weekend');
chk(jdata()['message'] ?? '', 'No new weekend orders since the last run', '4: no_weekend message');
chk(count($w->rows), $rows_before, '4: nothing new → no row created');
chk(count($GLOBALS['AUDIT']), $audit_before, '4: nothing new → nothing audited');

// Each weekend batch reprints only itself.
$wk2_batch = MealsDB_Slip_Batch::get($wk2);
chk(midland_sequence(midland_html($wk2_batch, $wk2_batch['order_ids'])), [402, 403], '4: Weekend 2 Midland = its own ids');
chk(midland_sequence(midland_html(MealsDB_Slip_Batch::get($orig), ids_of($orig))), [101, 102, 103], '4: the original is still just the original');

// Cancelling a weekend batch makes its orders eligible again.
$_POST = ['batch_id' => $wk1];
MealsDB_Ajax_Slip_Batch::cancel();
chk(jtype(), 'success', '4: cancel Weekend 1');
$wk3 = k25_weekend($orig, '2026-12-07 01:00:00');
chk(ids_of($wk3), [401], '4: the cancelled weekend batch\'s order is picked up by the next run');

// ===========================================================================
// 5 — All = the original, then each weekend batch oldest first.
// ===========================================================================
$w = k25_world();
$orig = k25_original();
slip_world_order(95, 14, DATE, '2026-11-30 09:00:00', '2026-12-05 14:00:00');   // sorts FIRST in a live selection
$GLOBALS['SLIP_WORLD']['orders'][95]['note'] = 'Take from hold';
$wk1 = k25_weekend($orig, '2026-12-05 20:00:00');
slip_world_order(501, 15, DATE, '2026-12-06 16:00:00');
$wk2 = k25_weekend($orig, '2026-12-06 23:00:00');
chk([ids_of($wk1), ids_of($wk2)], [[95], [501]], '5: two weekend batches');

$family = MealsDB_Slip_Batch::get_family($orig);
$all_ids = MealsDB_Slip_Batch::family_order_ids($family);
chk($all_ids, [101, 102, 103, 95, 501], '5: All = original first, then Weekend 1, then Weekend 2 — not the live order');

$cover = MealsDB_Slip_Batch::get($orig);
foreach ($family['weekends'] as $weekend) { $cover['orders'] = array_merge($cover['orders'], $weekend['orders']); }
$all_html = midland_html($cover, $all_ids);
chk(midland_sequence($all_html), [101, 102, 103, 95, 501], '5: All Midland sequence');
chk_true(strpos($all_html, '<div class="d1-count">5 Orders</div>') !== false, '5: one cover with the combined total');
chk(substr_count($all_html, 'class="d1-count"'), 1, '5: exactly one cover');
foreach ([1, 2, 3, 4, 5] as $n) {
    chk_true(strpos($all_html, "Order {$n} of 5<") !== false, "5: packer \"Order {$n} of 5\" runs across the whole set");
}
chk_true(strpos($all_html, '<div class="d1-initials">DDD</div>') !== false, '5: cover take-from-hold initials include a weekend order');

$all = generator()->build_batch_data_for_order_ids($all_ids, DATE);
chk($all['order_ids'], [101, 102, 103, 95, 501], '5: All Jim blocks built live for the same id list');
chk($all['page_counts'], [1, 2, 1, 1, 1], '5: All Jim by-ID page counts (chunked order padded)');
chk(jim_pages($all['doc4_orders'], $all['page_counts']),
    ['First11 Last11', 'First12 Last12', '', 'First13 Last13', 'First14 Last14', 'First15 Last15'],
    '5: All Jim blocks aligned across the whole set');

// ===========================================================================
// 6 — Legacy (schema 1).
// ===========================================================================
chk(hash('sha256', slip_legacy_scenario_html()), LEGACY_GOLDEN_SHA256,
    '6: all six legacy downloads render byte-identically to the pre-K25 code');

$w = k25_world();
$legacy = slip_insert_legacy_batch(ZONE, DATE, [['order_number' => '#101', 'initials' => 'AAA']], 'full', 0, ORIGINAL_CREATED);
chk(MealsDB_Slip_Batch::get($legacy)['order_ids'], null, '6: a schema-1 batch has order_ids = null');
slip_world_order(601, 14, DATE, '2026-12-05 14:00:00');
$none = k25_weekend($legacy);
chk(jtype(), 'error', '6: weekend run on a legacy original is refused');
chk(jdata()['message'] ?? '', LEGACY_REFUSAL, '6: with the directive\'s message');
chk(count($w->rows), 1, '6: no weekend batch created');

// ===========================================================================
// 7 — Cancel cascade.
// ===========================================================================
$w = k25_world();
$orig = k25_original();
slip_world_order(701, 14, DATE, '2026-12-05 14:00:00');
$wk1 = k25_weekend($orig, '2026-12-05 20:00:00');
slip_world_order(702, 15, DATE, '2026-12-06 14:00:00');
$wk2 = k25_weekend($orig, '2026-12-06 20:00:00');
chk(count($w->rows), 3, '7: original + two weekend batches');
$GLOBALS['AUDIT'] = [];
$_POST = ['batch_id' => $orig];
MealsDB_Ajax_Slip_Batch::cancel();
chk(jtype(), 'success', '7: cancel the original');
chk(count($w->rows), 0, '7: its weekend batches are deleted with it');
chk(array_column($GLOBALS['AUDIT'], 'action'), ['slip_batch_cancelled', 'slip_batch_cancelled', 'slip_batch_cancelled'],
    '7: one audit row per deleted batch');
chk(array_column($GLOBALS['AUDIT'], 'id'), [$wk1, $wk2, $orig], '7: audit rows name each batch');

// ===========================================================================
// 8 — Concurrency.
// ===========================================================================
$w = k25_world();
$orig = k25_original();
slip_world_order(801, 14, DATE, '2026-12-05 14:00:00');
$w->foreign_locks = ['wp_mealsdb_slip_weekend_' . $orig];     // another request is mid-run
$second = k25_weekend($orig);
chk($second, 0, '8: with the lock held, the second request creates no batch');
chk(jtype(), 'error', '8: … and is refused');
chk(count($w->rows), 1, '8: still only the original');
$w->foreign_locks = [];
$first = k25_weekend($orig);
chk(ids_of($first), [801], '8: the request holding the lock creates the one weekend batch');
chk(k25_weekend($orig), 0, '8: a retry afterwards finds nothing new — no overlapping batch');
chk($w->held_locks, [], '8: lock released');

slip_finish('Directive K25 — frozen slip batches + weekend dedupe');
