<?php
/**
 * Tests for MealsDB_Ajax_Slip_Batch (directive 05; extended for directive K25).
 * The handlers are driven in-process against the REAL MealsDB_Slip_Batch +
 * Encryption and an in-memory $wpdb, with a RECORDING stub generator — so this
 * file pins the guard stack, the validation/audit of each mutation, and
 * exactly which generator entry point each download reaches with which
 * arguments. What those entry points render is covered with the real
 * generator in tests/test-slip-batch-k25.php.
 *
 *   G-1  guard: nonce fail / cap fail / rate-limit fail → error, no work
 *   GB-1 generate_batch: unknown zone / bad date → error
 *   GB-2 generate_batch: zero orders → error (no batch created)
 *   GB-3 generate_batch: happy path → batch persisted with order_ids, audit
 *   WK-* generate_weekend: refusals (weekend id / missing / legacy), the set
 *        difference by order ID, repeatability, no_weekend, the lock
 *   CN-* cancel: single, cascade (one audit row per deleted batch), lock
 *   LS-1 list → returns batch rows
 *   DL-* downloads: frozen batches render BY ID; legacy batches keep the
 *        pre-K25 live / windowed calls; "All" = original + weekends by ID
 *
 * Run: php tests/test-ajax-slip-batch.php
 */

// Recording stub generator — declared BEFORE the fixture so the autoloader
// never loads the real one.
$GLOBALS['GEN_CALLS']       = [];
$GLOBALS['GEN_LIVE_IDS']    = [];
$GLOBALS['GEN_PAGE_COUNTS'] = [];
class MealsDB_Slip_PDF_Generator {
    public function __construct($q = null, $c = null) {}
    private static function entries(array $ids): array {
        return array_map(static fn($id) => slip_entry((int) $id, 'I' . $id), array_values($ids));
    }
    private static function data(array $ids): array {
        return ['order_count' => count($ids), 'doc4_orders' => self::entries($ids), 'order_ids' => array_values($ids)];
    }
    /** The "live selection": GEN_LIVE_IDS minus the excluded ids. */
    public function build_batch_data(array $zones, string $s, string $e, string $cs = '', string $ce = '', array $exclude = []): array {
        $GLOBALS['GEN_CALLS'][] = ['build_batch_data', $zones, $s, $e, $cs, $ce, $exclude];
        return self::data(array_values(array_diff($GLOBALS['GEN_LIVE_IDS'], $exclude)));
    }
    public function build_batch_data_for_order_ids(array $ids, string $date): array {
        $GLOBALS['GEN_CALLS'][] = ['build_batch_data_for_order_ids', $ids, $date];
        return self::data($ids) + ['page_counts' => array_fill(0, count($ids), 1)];
    }
    public function generate_packing_slips_for_order_ids(string $zone, string $date, array $batch, array $ids): string {
        $GLOBALS['GEN_CALLS'][] = ['generate_packing_slips_for_order_ids', $zone, $date, $batch, $ids];
        return '';
    }
    public function doc2_page_counts_for_order_ids(array $ids, string $date): array {
        $GLOBALS['GEN_CALLS'][] = ['doc2_page_counts_for_order_ids', $ids, $date];
        $map = [];
        foreach ($ids as $id) {
            if (array_key_exists($id, $GLOBALS['GEN_PAGE_COUNTS'])) { $map[$id] = $GLOBALS['GEN_PAGE_COUNTS'][$id]; }
        }
        return $map;
    }
    public function generate_packing_slips_combined(string $zone, string $date, array $batch, string $cs = '', string $ce = ''): string {
        $GLOBALS['GEN_CALLS'][] = ['generate_packing_slips_combined', $zone, $date, $batch, $cs, $ce];
        return '';
    }
    public function doc2_page_counts(string $zone, string $date, string $cs = '', string $ce = ''): array {
        $GLOBALS['GEN_CALLS'][] = ['doc2_page_counts', $zone, $date, $cs, $ce];
        return [7, 7];
    }
    public function generate_doc4_driver_blocks(array $orders, array $counts = []): string {
        $GLOBALS['GEN_CALLS'][] = ['generate_doc4_driver_blocks', $orders, $counts];
        return '';
    }
}

require __DIR__ . '/fixtures/slip-batch-fake.php';

const ZONE = 'Moncton Downtown';
const DATE = '2026-12-09';
const LEGACY_REFUSAL = 'This batch was generated before weekend orders could be separated from it. Weekend orders can only be generated from a batch generated after this update.';

function reset_env(): SlipFakeWpdb {
    $GLOBALS['GEN_CALLS'] = []; $GLOBALS['GEN_LIVE_IDS'] = []; $GLOBALS['GEN_PAGE_COUNTS'] = [];
    return slip_reset_env();
}
/** Calls recorded for one generator method. */
function calls(string $method): array {
    return array_values(array_filter($GLOBALS['GEN_CALLS'], static fn($c) => $c[0] === $method));
}
function audit_actions(): array { return array_column($GLOBALS['AUDIT'], 'action'); }
/** Generate an original through the real handler; returns its batch id. */
function make_original(array $live_ids, string $created_at = '2026-12-03 20:00:00'): int {
    global $wpdb;
    $GLOBALS['GEN_LIVE_IDS'] = $live_ids;
    $_POST = ['zone' => ZONE, 'delivery_date' => DATE];
    MealsDB_Ajax_Slip_Batch::generate_batch();
    $id = (int) (jdata()['batch_id'] ?? 0);
    $wpdb->rows[$id]['created_at'] = $created_at;
    return $id;
}
function run_weekend(int $batch_id): void {
    $GLOBALS['JSON'] = null; $GLOBALS['GEN_CALLS'] = [];
    $_POST = ['batch_id' => $batch_id];
    MealsDB_Ajax_Slip_Batch::generate_weekend();
}
/** Drive a download handler; the stub returns '' so it ends in wp_die. */
function run_download(string $handler, int $batch_id): string {
    $GLOBALS['GEN_CALLS'] = [];
    $_REQUEST = ['batch_id' => $batch_id, 'nonce' => 'n'];
    try {
        MealsDB_Ajax_Slip_Batch::$handler();
    } catch (SlipTestDie $e) {
        return $e->getMessage();
    }
    return '';
}

// ===========================================================================
// G-1 — guard.
// ===========================================================================
reset_env(); $GLOBALS['NONCE_OK'] = false;
$_POST = ['zone' => ZONE, 'delivery_date' => DATE];
MealsDB_Ajax_Slip_Batch::generate_batch();
chk(jtype(), 'error', 'G-1 nonce fail → error');

reset_env(); $GLOBALS['CAP_OK'] = false;
MealsDB_Ajax_Slip_Batch::generate_batch();
chk(jtype(), 'error', 'G-1 cap fail → error');

reset_env(); $GLOBALS['RL_OK'] = false;
MealsDB_Ajax_Slip_Batch::generate_batch();
chk(jtype(), 'error', 'G-1 rate-limit fail → error');
chk($GLOBALS['JSON']['status'] ?? null, 429, 'G-1 rate limit → 429');

// ===========================================================================
// GB-1 — bad zone / bad date.
// ===========================================================================
reset_env();
$_POST = ['zone' => 'Atlantis', 'delivery_date' => DATE];
MealsDB_Ajax_Slip_Batch::generate_batch();
chk(jtype(), 'error', 'GB-1 unknown zone → error');

reset_env();
$_POST = ['zone' => ZONE, 'delivery_date' => 'June 30'];
MealsDB_Ajax_Slip_Batch::generate_batch();
chk(jtype(), 'error', 'GB-1 bad date → error');

// ===========================================================================
// GB-2 — zero orders.
// ===========================================================================
$w = reset_env();
$_POST = ['zone' => ZONE, 'delivery_date' => DATE];
MealsDB_Ajax_Slip_Batch::generate_batch();
chk(jtype(), 'error', 'GB-2 zero orders → error');
chk(count($w->rows), 0, 'GB-2 no batch row created');

// ===========================================================================
// GB-3 — happy path.
// ===========================================================================
$w = reset_env();
$GLOBALS['GEN_LIVE_IDS'] = [12, 11];
$_POST = ['zone' => ZONE, 'delivery_date' => DATE];
MealsDB_Ajax_Slip_Batch::generate_batch();
chk(jtype(), 'success', 'GB-3 success');
chk(jdata()['order_count'] ?? null, 2, 'GB-3 order_count returned');
chk(count($w->rows), 1, 'GB-3 batch persisted');
$batch_id = jdata()['batch_id'] ?? 0;
chk_true($batch_id > 0, 'GB-3 batch_id returned');
chk_true(count($GLOBALS['AUDIT']) === 1 && $GLOBALS['AUDIT'][0]['action'] === 'slip_batch_generated', 'GB-3 audit row written');
chk(MealsDB_Slip_Batch::get($batch_id)['order_ids'] ?? null, [12, 11], 'GB-3 order_ids frozen in selection order');
chk(calls('build_batch_data')[0] ?? null, ['build_batch_data', [ZONE], DATE, DATE, '', '', []],
    'GB-3 original run = the unwindowed live selection, nothing excluded');

// ===========================================================================
// WK-1 — refusals: missing batch, weekend batch as anchor, guard.
// ===========================================================================
$w = reset_env();
run_weekend(4242);
chk(jtype(), 'error', 'WK-1 missing original → error');
run_weekend(0);
chk(jtype(), 'error', 'WK-1 no batch id → error');

$orig = make_original([1, 2]);
$GLOBALS['GEN_LIVE_IDS'] = [1, 2, 3];
run_weekend($orig);
$wk1 = (int) (jdata()['batch_id'] ?? 0);
$GLOBALS['GEN_LIVE_IDS'] = [1, 2, 3, 4];
$rows_before = count($w->rows);
run_weekend($wk1);
chk(jtype(), 'error', 'WK-1 a weekend batch never anchors another run');
chk(jdata()['message'] ?? '', 'Weekend orders are generated from the original batch, not a weekend batch.', 'WK-1 refusal message');
chk(count($w->rows), $rows_before, 'WK-1 no batch created');
chk(count(calls('build_batch_data')), 0, 'WK-1 no selection run');

$GLOBALS['NONCE_OK'] = false;
run_weekend($orig);
chk(jtype(), 'error', 'WK-1 nonce fail → error');
$GLOBALS['NONCE_OK'] = true;

// ===========================================================================
// WK-2 — legacy (pre-K25) original is refused with the directive's message.
// ===========================================================================
$w = reset_env();
$legacy = slip_insert_legacy_batch(ZONE, DATE, [['order_number' => '#1', 'initials' => 'AAA']]);
$GLOBALS['GEN_LIVE_IDS'] = [1, 2, 3];
run_weekend($legacy);
chk(jtype(), 'error', 'WK-2 legacy original → error');
chk(jdata()['message'] ?? '', LEGACY_REFUSAL, 'WK-2 exact refusal message');
chk(count($w->rows), 1, 'WK-2 no weekend batch created');
chk(count(calls('build_batch_data')), 0, 'WK-2 no selection run');
chk($w->held_locks, [], 'WK-2 lock released after a refusal');

// ===========================================================================
// WK-3 — first weekend run = live selection up to the cutoff, minus the
// original's printed ids.
// ===========================================================================
$w = reset_env();
$orig = make_original([1, 2]);                 // created Thu 2026-12-03 20:00 UTC
$GLOBALS['AUDIT'] = [];
$GLOBALS['GEN_LIVE_IDS'] = [1, 3, 2, 4];       // 3 and 4 are new
run_weekend($orig);
chk(jtype(), 'success', 'WK-3 success');
$wk1 = (int) (jdata()['batch_id'] ?? 0);
chk_true($wk1 > 0 && $wk1 !== $orig, 'WK-3 a new batch row');
chk(jdata()['order_count'] ?? null, 2, 'WK-3 order_count = the difference');
chk_true(!isset(jdata()['existing']), 'WK-3 no "existing batch" short-circuit');
chk(calls('build_batch_data')[0] ?? null,
    ['build_batch_data', [ZONE], DATE, DATE, '', '2026-12-07 03:59:59', [1, 2]],
    'WK-3 selection: no lower bound, cutoff = Sunday 23:59:59 Atlantic in UTC, original ids excluded');
$wk1_row = MealsDB_Slip_Batch::get($wk1);
chk($wk1_row['order_ids'] ?? null, [3, 4], 'WK-3 weekend batch holds only the new orders, in selection order');
chk($wk1_row['batch_type'] ?? null, 'weekend', 'WK-3 batch_type weekend');
chk((int) ($wk1_row['parent_batch_id'] ?? 0), $orig, 'WK-3 parent_batch_id = the original');
chk(array_column($wk1_row['orders'], 'order_id'), [3, 4], 'WK-3 its own doc 4 snapshot');
chk(audit_actions(), ['slip_batch_weekend_generated'], 'WK-3 audit row');
chk($GLOBALS['AUDIT'][0]['id'] ?? null, $wk1, 'WK-3 audit names the weekend batch');
chk($GLOBALS['AUDIT'][0]['old'] ?? null, (string) $orig, 'WK-3 audit names the original');
chk(MealsDB_Slip_Batch::get($orig)['order_ids'] ?? null, [1, 2], 'WK-3 the original is untouched');
chk($w->held_locks, [], 'WK-3 lock released');
chk($w->lock_log, ['get:wp_mealsdb_slip_weekend_' . $orig, 'release:wp_mealsdb_slip_weekend_' . $orig], 'WK-3 lock keyed on the parent batch id');

// ===========================================================================
// WK-4 — a second run returns only orders new since the first.
// ===========================================================================
$w->rows[$wk1]['created_at'] = '2026-12-05 15:00:00';
$GLOBALS['AUDIT'] = [];
$GLOBALS['GEN_LIVE_IDS'] = [1, 3, 2, 4, 5];
run_weekend($orig);
chk(jtype(), 'success', 'WK-4 second run succeeds');
$wk2 = (int) (jdata()['batch_id'] ?? 0);
chk_true($wk2 > 0 && $wk2 !== $wk1, 'WK-4 a second weekend batch (not the first returned again)');
chk(calls('build_batch_data')[0][6] ?? null, [1, 2, 3, 4], 'WK-4 already printed = original ∪ weekend 1');
chk(calls('build_batch_data')[0][5] ?? null, '2026-12-07 03:59:59', 'WK-4 cutoff still anchored on the ORIGINAL');
chk(MealsDB_Slip_Batch::get($wk2)['order_ids'] ?? null, [5], 'WK-4 only the order new since the first run');
chk((int) (MealsDB_Slip_Batch::get($wk2)['parent_batch_id'] ?? 0), $orig, 'WK-4 parent is the original, not weekend 1');
$w->rows[$wk2]['created_at'] = '2026-12-06 22:00:00';

// No order id appears in two batches under the same original.
$all_ids = array_merge(
    MealsDB_Slip_Batch::get($orig)['order_ids'],
    MealsDB_Slip_Batch::get($wk1)['order_ids'],
    MealsDB_Slip_Batch::get($wk2)['order_ids']
);
chk(count($all_ids), count(array_unique($all_ids)), 'WK-4 no order id is in two batches');

// ===========================================================================
// WK-5 — nothing new → no_weekend, no row, no audit.
// ===========================================================================
$GLOBALS['AUDIT'] = [];
$rows_before = count($w->rows);
run_weekend($orig);
chk(jtype(), 'success', 'WK-5 success envelope');
chk(jdata()['no_weekend'] ?? null, true, 'WK-5 no_weekend');
chk(jdata()['message'] ?? '', 'No new weekend orders since the last run', 'WK-5 message');
chk(count($w->rows), $rows_before, 'WK-5 no batch row created');
chk($GLOBALS['AUDIT'], [], 'WK-5 nothing audited');

// ===========================================================================
// WK-6 — cancelling a weekend batch frees its orders for the next run.
// ===========================================================================
$_POST = ['batch_id' => $wk1];
$GLOBALS['AUDIT'] = [];
MealsDB_Ajax_Slip_Batch::cancel();
chk(jtype(), 'success', 'WK-6 cancel weekend 1');
chk_true(!isset($w->rows[$wk1]) && isset($w->rows[$orig]) && isset($w->rows[$wk2]), 'WK-6 only weekend 1 deleted');
chk(audit_actions(), ['slip_batch_cancelled'], 'WK-6 one audit row');
chk(jdata()['deleted_batch_ids'] ?? null, [$wk1], 'WK-6 response lists the deleted batch');
run_weekend($orig);
chk(calls('build_batch_data')[0][6] ?? null, [1, 2, 5], 'WK-6 weekend 1\'s orders are no longer "already printed"');
chk(MealsDB_Slip_Batch::get((int) (jdata()['batch_id'] ?? 0))['order_ids'] ?? null, [3, 4], 'WK-6 they are picked up again');

// ===========================================================================
// WK-7 — concurrency: with the lock held elsewhere, no batch is created.
// ===========================================================================
$w = reset_env();
$orig = make_original([1, 2]);
$GLOBALS['GEN_LIVE_IDS'] = [1, 2, 3];
$GLOBALS['AUDIT'] = [];
$w->foreign_locks = ['wp_mealsdb_slip_weekend_' . $orig];
run_weekend($orig);
chk(jtype(), 'error', 'WK-7 lock held → refused');
chk(count($w->rows), 1, 'WK-7 no weekend batch created');
chk(count(calls('build_batch_data')), 0, 'WK-7 the selection never ran');
chk($GLOBALS['AUDIT'], [], 'WK-7 nothing audited');
// Once the other request finishes, the same click works and sees its result.
$w->foreign_locks = [];
run_weekend($orig);
chk(jtype(), 'success', 'WK-7 succeeds once the lock is free');
chk(count($w->rows), 2, 'WK-7 exactly one weekend batch');

// Fail closed when an earlier weekend batch cannot be read.
$bad = (int) jdata()['batch_id'];
$w->rows[$bad]['doc4_payload'] = 'garbage';
$GLOBALS['GEN_LIVE_IDS'] = [1, 2, 3, 4];
run_weekend($orig);
chk(jtype(), 'error', 'WK-7 unreadable earlier weekend batch → refused (would re-print its orders)');
chk(count($w->rows), 2, 'WK-7 no batch created from a partial "already printed" set');

// ===========================================================================
// CN-1 — cancel.
// ===========================================================================
$w = reset_env();
$bid = MealsDB_Slip_Batch::create(ZONE, DATE, [slip_entry(1)]);
$_POST = ['batch_id' => $bid];
MealsDB_Ajax_Slip_Batch::cancel();
chk(jtype(), 'success', 'CN-1 cancel success');
chk(count($w->rows), 0, 'CN-1 row removed');
chk(audit_actions(), ['slip_batch_cancelled'], 'CN-1 audit written');
chk($w->held_locks, [], 'CN-1 lock released');

reset_env();
$_POST = ['batch_id' => 4242];
MealsDB_Ajax_Slip_Batch::cancel();
chk(jtype(), 'error', 'CN-1 cancel missing → error');
chk($GLOBALS['AUDIT'], [], 'CN-1 nothing audited for a missing batch');

// ===========================================================================
// CN-2 — cancelling an original deletes its weekend batches, one audit row
// per deleted batch.
// ===========================================================================
$w = reset_env();
$orig  = MealsDB_Slip_Batch::create(ZONE, DATE, [slip_entry(1)]);
$wka   = MealsDB_Slip_Batch::create(ZONE, DATE, [slip_entry(2)], 'weekend', $orig);
$wkb   = MealsDB_Slip_Batch::create(ZONE, DATE, [slip_entry(3)], 'weekend', $orig);
$other = MealsDB_Slip_Batch::create(ZONE, DATE, [slip_entry(9)]);
$_POST = ['batch_id' => $orig];
MealsDB_Ajax_Slip_Batch::cancel();
chk(jtype(), 'success', 'CN-2 cancel original');
chk(array_keys($w->rows), [$other], 'CN-2 original + both weekend batches deleted, other original kept');
chk(audit_actions(), ['slip_batch_cancelled', 'slip_batch_cancelled', 'slip_batch_cancelled'], 'CN-2 one audit row per deleted batch');
chk(array_column($GLOBALS['AUDIT'], 'id'), [$wka, $wkb, $orig], 'CN-2 audit rows name each deleted batch');
chk(jdata()['deleted_batch_ids'] ?? null, [$wka, $wkb, $orig], 'CN-2 response lists every deleted batch');

// A cancel cannot interleave with a weekend run on the same original.
$w = reset_env();
$orig = MealsDB_Slip_Batch::create(ZONE, DATE, [slip_entry(1)]);
$wka  = MealsDB_Slip_Batch::create(ZONE, DATE, [slip_entry(2)], 'weekend', $orig);
$w->foreign_locks = ['wp_mealsdb_slip_weekend_' . $orig];
$_POST = ['batch_id' => $orig];
MealsDB_Ajax_Slip_Batch::cancel();
chk(jtype(), 'error', 'CN-2 cancel refused while a weekend run holds the lock');
chk(count($w->rows), 2, 'CN-2 nothing deleted');
$_POST = ['batch_id' => $wka];
MealsDB_Ajax_Slip_Batch::cancel();
chk(jtype(), 'error', 'CN-2 a weekend batch\'s cancel takes its ORIGINAL\'s lock');
chk(count($w->rows), 2, 'CN-2 nothing deleted');

// ===========================================================================
// LS-1 — list.
// ===========================================================================
$w = reset_env();
MealsDB_Slip_Batch::create(ZONE, DATE, [slip_entry(1)]);
MealsDB_Ajax_Slip_Batch::list_batches();
chk(jtype(), 'success', 'LS-1 list success');
chk(count(jdata()['batches'] ?? []), 1, 'LS-1 one batch listed');

// ===========================================================================
// DL-1 — download_url builds the combined-download action (underscore kept).
// ===========================================================================
reset_env();
$url = MealsDB_Ajax_Slip_Batch::download_url(5, 'packing_slips');
chk_true(strpos($url, 'action=mealsdb_slip_download_packing_slips') !== false, 'DL-1 packing_slips action name');
$url4 = MealsDB_Ajax_Slip_Batch::download_url(5, 'doc4');
chk_true(strpos($url4, 'action=mealsdb_slip_download_doc4') !== false, 'DL-1 doc4 action unchanged');

// ===========================================================================
// DL-2 — frozen batch downloads render BY ID, whatever the live set is now.
// ===========================================================================
$w = reset_env();
$orig = make_original([1, 2, 3]);
$GLOBALS['GEN_LIVE_IDS'] = [1, 2, 3, 4, 5];
run_weekend($orig);
$wk1 = (int) jdata()['batch_id'];
$w->rows[$wk1]['created_at'] = '2026-12-05 15:00:00';
$GLOBALS['GEN_LIVE_IDS'] = [9, 8, 1];          // the live set has since changed completely

run_download('download_packing_slips', $orig);
$c = calls('generate_packing_slips_for_order_ids');
chk(count($c), 1, 'DL-2 original Midland → by-ID render');
chk($c[0][4] ?? null, [1, 2, 3], 'DL-2 original Midland: exactly the original ids, original sequence');
chk([$c[0][1], $c[0][2]], [ZONE, DATE], 'DL-2 zone + date passed');
chk(array_column($c[0][3]['orders'] ?? [], 'order_id'), [1, 2, 3], 'DL-2 cover uses the original\'s own snapshot');
chk(count(calls('generate_packing_slips_combined')), 0, 'DL-2 no live render for a frozen batch');

$GLOBALS['GEN_PAGE_COUNTS'] = [1 => 1, 2 => 3, 3 => 1];
run_download('download_doc4', $orig);
chk(calls('doc2_page_counts_for_order_ids')[0] ?? null, ['doc2_page_counts_for_order_ids', [1, 2, 3], DATE],
    'DL-2 original Jim: page counts computed from the SAME ids');
$d = calls('generate_doc4_driver_blocks')[0] ?? [];
chk(array_column($d[1] ?? [], 'order_id'), [1, 2, 3], 'DL-2 original Jim: the stored snapshot blocks');
chk($d[2] ?? null, [1, 3, 1], 'DL-2 original Jim: each block paired with its own order\'s page count');
chk(count(calls('doc2_page_counts')), 0, 'DL-2 no live page counts for a frozen batch');

// A frozen order that no longer renders is dropped WITH its block, so the
// blocks after it stay on the right sheets.
$GLOBALS['GEN_PAGE_COUNTS'] = [1 => 2, 3 => 4];
run_download('download_doc4', $orig);
$d = calls('generate_doc4_driver_blocks')[0] ?? [];
chk(array_column($d[1] ?? [], 'order_id'), [1, 3], 'DL-2 unrenderable order: its block is dropped');
chk($d[2] ?? null, [2, 4], 'DL-2 unrenderable order: remaining counts stay aligned');

run_download('download_packing_slips', $wk1);
chk(calls('generate_packing_slips_for_order_ids')[0][4] ?? null, [4, 5], 'DL-2 weekend Midland → by-ID render of the weekend batch\'s ids');
$GLOBALS['GEN_PAGE_COUNTS'] = [4 => 1, 5 => 2];
run_download('download_doc4', $wk1);
chk(calls('doc2_page_counts_for_order_ids')[0][1] ?? null, [4, 5], 'DL-2 weekend Jim: counts from the weekend ids');
chk(calls('generate_doc4_driver_blocks')[0][2] ?? null, [1, 2], 'DL-2 weekend Jim: aligned counts');

// ===========================================================================
// DL-3 — "All" = original + every weekend batch, oldest first, by ID.
// ===========================================================================
$GLOBALS['GEN_LIVE_IDS'] = [1, 2, 3, 4, 5, 6];
run_weekend($orig);
$wk2 = (int) jdata()['batch_id'];
$w->rows[$wk2]['created_at'] = '2026-12-06 22:00:00';
$GLOBALS['GEN_LIVE_IDS'] = [9];

run_download('download_all_packing_slips', $orig);
$c = calls('generate_packing_slips_for_order_ids');
chk($c[0][4] ?? null, [1, 2, 3, 4, 5, 6], 'DL-3 All Midland: original, then weekend 1, then weekend 2');
chk(array_column($c[0][3]['orders'] ?? [], 'order_id'), [1, 2, 3, 4, 5, 6], 'DL-3 All Midland: cover snapshot spans every batch');
chk(count(calls('generate_packing_slips_combined')), 0, 'DL-3 the created_end-windowed live All render is gone');

run_download('download_all_doc4', $orig);
chk(calls('build_batch_data_for_order_ids')[0] ?? null, ['build_batch_data_for_order_ids', [1, 2, 3, 4, 5, 6], DATE],
    'DL-3 All Jim: live blocks for the same id list');
$d = calls('generate_doc4_driver_blocks')[0] ?? [];
chk(array_column($d[1] ?? [], 'order_id'), [1, 2, 3, 4, 5, 6], 'DL-3 All Jim: blocks in the same sequence');
chk(count($d[2] ?? []), 6, 'DL-3 All Jim: by-ID page counts from the same load');
chk(count(calls('build_batch_data')) + count(calls('doc2_page_counts')), 0, 'DL-3 All Jim: no live selection');

// "All" is defined on the original — a weekend batch id renders nothing.
run_download('download_all_packing_slips', $wk1);
chk(count($GLOBALS['GEN_CALLS']), 0, 'DL-3 All on a weekend batch id is refused');
run_download('download_all_doc4', $wk1);
chk(count($GLOBALS['GEN_CALLS']), 0, 'DL-3 All Jim on a weekend batch id is refused');

// ===========================================================================
// DL-4 — LEGACY (schema 1) batches keep the pre-K25 calls, argument for
// argument.
// ===========================================================================
$w = reset_env();
$snap  = [['order_number' => '#1', 'initials' => 'AAA', 'take_from_hold' => true], ['order_number' => '#2', 'initials' => 'BBB']];
$wsnap = [['order_number' => '#3', 'initials' => 'CCC']];
$lorig = slip_insert_legacy_batch(ZONE, DATE, $snap, 'full', 0, '2026-09-04 14:30:00');
$lwk   = slip_insert_legacy_batch(ZONE, DATE, $wsnap, 'weekend', $lorig, '2026-09-06 13:00:00');
$cover = ['order_count' => 2, 'orders' => $snap, 'created_at' => '2026-09-04 14:30:00'];

run_download('download_packing_slips', $lorig);
chk($GLOBALS['GEN_CALLS'], [['generate_packing_slips_combined', ZONE, DATE, $cover, '', '']],
    'DL-4 legacy original Midland: live, unwindowed (unchanged)');

run_download('download_doc4', $lorig);
chk($GLOBALS['GEN_CALLS'], [
    ['doc2_page_counts', ZONE, DATE, '', ''],
    ['generate_doc4_driver_blocks', $snap, [7, 7]],
], 'DL-4 legacy original Jim: snapshot + live positional counts (unchanged)');

run_download('download_packing_slips', $lwk);
chk($GLOBALS['GEN_CALLS'], [['generate_packing_slips_combined', ZONE, DATE,
    ['order_count' => 1, 'orders' => $wsnap, 'created_at' => '2026-09-06 13:00:00'],
    '2026-09-04 14:30:00', '2026-09-06 23:59:59']],
    'DL-4 legacy weekend Midland: the old UTC creation window (unchanged)');

run_download('download_doc4', $lwk);
chk($GLOBALS['GEN_CALLS'][0] ?? null, ['doc2_page_counts', ZONE, DATE, '2026-09-04 14:30:00', '2026-09-06 23:59:59'],
    'DL-4 legacy weekend Jim: counts on the old window (unchanged)');

run_download('download_all_packing_slips', $lorig);
chk($GLOBALS['GEN_CALLS'], [['generate_packing_slips_combined', ZONE, DATE, $cover, '', '2026-09-06 23:59:59']],
    'DL-4 legacy All Midland: live up to the old UTC Sunday (unchanged)');

run_download('download_all_doc4', $lorig);
chk($GLOBALS['GEN_CALLS'][0] ?? null, ['build_batch_data', [ZONE], DATE, DATE, '', '2026-09-06 23:59:59', []],
    'DL-4 legacy All Jim: live build, old window, nothing excluded (unchanged)');
chk($GLOBALS['GEN_CALLS'][1] ?? null, ['doc2_page_counts', ZONE, DATE, '', '2026-09-06 23:59:59'],
    'DL-4 legacy All Jim: live counts (unchanged)');

// ===========================================================================
// DL-5 — download guard.
// ===========================================================================
$w = reset_env();
$orig = make_original([1]);
$GLOBALS['CAP_OK'] = false;
chk(run_download('download_packing_slips', $orig), 'Insufficient permissions.', 'DL-5 cap fail → wp_die');
chk(count($GLOBALS['GEN_CALLS']), 0, 'DL-5 no render without the capability');
$GLOBALS['CAP_OK'] = true; $GLOBALS['NONCE_OK'] = false;
chk(run_download('download_all_doc4', $orig), 'Invalid or expired download link.', 'DL-5 nonce fail → wp_die');
$GLOBALS['NONCE_OK'] = true;
chk(run_download('download_doc4', 999), 'Batch not found.', 'DL-5 missing batch → wp_die');

slip_finish('MealsDB_Ajax_Slip_Batch');
