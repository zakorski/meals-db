<?php
/**
 * AJAX handlers for the Midland packing-slip batch workflow (directive 05).
 *
 * Endpoints, each carrying the full guard stack (nonce → manage_options →
 * rate limit), mirroring MealsDB_Ajax_Invoice_Draft::guard():
 *
 *   JSON mutations (POST):
 *     mealsdb_slip_generate_batch  → generate a batch (persist doc 4 payloads)
 *     mealsdb_slip_cancel          → hard-delete the batch
 *     mealsdb_slip_list            → history rows (table refresh)
 *
 *   File streams (GET link, nonce in URL):
 *     mealsdb_slip_download_packing_slips → cover (page 1) + packer slips, one PDF
 *     mealsdb_slip_download_doc4          → standalone driver blocks (manual overlay)
 *
 * manage_options is REQUIRED on every endpoint: the packing-slips and doc-4
 * downloads expose DECRYPTED client PII (name/address/phone), exactly like the
 * invoice-draft grid — do NOT loosen to the baseline plugin cap.
 *
 * Audit: a committed change to a persisted record (generate / cancel) goes to
 * the AUDIT log via MealsDB_Logger::log() — the STR-LOG boundary, matching what
 * MealsDB_Invoice_Draft actually does. (Directive 07 mentioned Event_Log::record,
 * but it also said "match invoice-draft", which uses the audit log; the audit log
 * is correct for committed record changes.)
 *
 * Every handler is wrapped so a generator/dompdf failure becomes a clean
 * JSON error or wp_die — never a bare 500 with a leaked path.
 *
 * K25 — two kinds of batch reach these handlers:
 *   - FROZEN (payload schema 2, get()['order_ids'] is an array): every download
 *     renders BY ID from the batch's stored order IDs. Weekend runs are
 *     repeatable and are the live selection minus everything already printed
 *     under the original; "All" is the original + every weekend batch, by ID.
 *   - LEGACY (schema 1, order_ids === null, generated before K25): downloads
 *     keep the pre-K25 live / created-window render byte-for-byte, and a new
 *     weekend run is refused (there is no record of what the batch printed to
 *     subtract from).
 *
 * Author: Fishhorn Design
 * Author URI: https://fishhorn.ca
 * Licensed under the GNU General Public License v3.0 or later.
 */

defined('ABSPATH') || exit;

class MealsDB_Ajax_Slip_Batch {

    /** One nonce action for the whole workflow (each endpoint still verifies). */
    public const NONCE_ACTION = 'mealsdb_slip_batch_nonce';

    public static function init(): void {
        // JSON mutations.
        add_action('wp_ajax_mealsdb_slip_generate_batch',   [self::class, 'generate_batch']);
        add_action('wp_ajax_mealsdb_slip_generate_weekend', [self::class, 'generate_weekend']);
        add_action('wp_ajax_mealsdb_slip_cancel',           [self::class, 'cancel']);
        add_action('wp_ajax_mealsdb_slip_list',             [self::class, 'list_batches']);

        // File streams (GET download links).
        add_action('wp_ajax_mealsdb_slip_download_packing_slips', [self::class, 'download_packing_slips']);
        add_action('wp_ajax_mealsdb_slip_download_doc4',          [self::class, 'download_doc4']);
        // The combined "All" pair — a fresh render (NOT a PDF concat) over the
        // original + every weekend batch. K25: by order ID for frozen batches.
        add_action('wp_ajax_mealsdb_slip_download_all_packing_slips', [self::class, 'download_all_packing_slips']);
        add_action('wp_ajax_mealsdb_slip_download_all_doc4',          [self::class, 'download_all_doc4']);
    }

    /**
     * LEGACY ONLY (schema-1 batches, generated before K25). The pre-K25 weekend
     * creation-time window: [batch created_at (exclusive), 23:59:59 UTC on the
     * following UTC Sunday]. Kept verbatim — UTC arithmetic and all — solely so
     * a legacy batch's downloads stay exactly what they were. Its UTC "Sunday"
     * is the defect K25 fixed for new batches; do NOT use this for anything
     * new — the weekend rule is MealsDB_Slip_Batch::weekend_cutoff().
     *
     * @return array{0:string,1:string} [created_start, created_end]
     */
    private static function legacy_weekend_window(string $created_at): array {
        $ts = strtotime($created_at . ' UTC');
        if ($ts === false) {
            return ['', ''];
        }
        $dow            = (int) gmdate('w', $ts); // 0=Sun … 6=Sat
        $days_to_sunday = (7 - $dow) % 7;
        $sunday         = gmdate('Y-m-d', $ts + ($days_to_sunday * 86400));
        return [$created_at, $sunday . ' 23:59:59'];
    }

    // ================================================================= //
    //  Mutations
    // ================================================================= //

    /**
     * Generate a batch for one zone + delivery date: build the positional doc 4
     * payloads and persist them. Doc 1 / doc 2 are produced on demand by the
     * download handlers (nothing extra stored).
     */
    public static function generate_batch(): void {
        if (!self::guard('delivery_slips')) {
            return;
        }
        try {
            $zone = sanitize_text_field(wp_unslash($_POST['zone'] ?? ''));
            $date = sanitize_text_field(wp_unslash($_POST['delivery_date'] ?? ''));

            if ($zone === '' || !self::valid_zone($zone)) {
                wp_send_json_error(['message' => __('Unknown or missing zone.', 'meals-db')]);
                return;
            }
            if (!self::valid_date($date)) {
                wp_send_json_error(['message' => __('Invalid date format. Use YYYY-MM-DD.', 'meals-db')]);
                return;
            }

            $generator = self::make_pdf_generator();
            // A batch is a single delivery date: the degenerate range [D, D].
            $data = $generator->build_batch_data([$zone], $date, $date);

            $order_count = (int) ($data['order_count'] ?? 0);
            if ($order_count <= 0) {
                wp_send_json_error(['message' => __('No orders found for that zone and delivery date.', 'meals-db')]);
                return;
            }

            $batch_id = MealsDB_Slip_Batch::create($zone, $date, $data['doc4_orders']);
            if ($batch_id <= 0) {
                wp_send_json_error(['message' => __('Could not create the batch (see Event Log).', 'meals-db')]);
                return;
            }

            self::audit('slip_batch_generated', $batch_id, 'zone', '', $zone . ' | ' . $date . ' | ' . $order_count);

            wp_send_json_success([
                'batch_id'    => $batch_id,
                'order_count' => $order_count,
            ]);
        } catch (\Throwable $e) {
            self::fail_json($e, __('Could not generate the batch.', 'meals-db'));
        }
    }

    /**
     * K25: generate a weekend run for an original ('full') batch. Repeatable —
     * every click runs the rule, there is no "return the existing weekend
     * batch" short-circuit (that is what lost Sunday's orders after a Saturday
     * run).
     *
     * The rule is a SET DIFFERENCE BY ORDER ID, not a creation-time window:
     *   candidates      = every order that qualifies NOW for the original's
     *                     zone + delivery date (the same live selection the
     *                     original run uses), whose real entry time
     *                     (_mealsdb_wallclock_created, else date_created_gmt)
     *                     is at or before the cutoff — 23:59:59 site time on
     *                     the Sunday on or after the original's created_at.
     *                     NO lower creation bound: an order created before the
     *                     original run that only qualified later (e.g. its
     *                     _delivery_date was set afterwards) is a candidate.
     *   already printed = order_ids of the original + every weekend batch
     *                     under it.
     *   weekend batch   = candidates − already printed, in selection order.
     *
     * Empty difference → `no_weekend`, no batch row, no PDF. Otherwise a new
     * 'weekend' row under the original with its own snapshot + order_ids.
     * No delivery date, allocation or billing month is touched.
     */
    public static function generate_weekend(): void {
        if (!self::guard('delivery_slips')) {
            return;
        }
        $parent_id = isset($_POST['batch_id']) ? absint($_POST['batch_id']) : 0;
        if ($parent_id <= 0) {
            wp_send_json_error(['message' => __('Original batch not found.', 'meals-db')]);
            return;
        }

        // Serialise runs per original: two simultaneous clicks would both read
        // the same "already printed" set and print the same orders twice. The
        // second request waits briefly, then is refused. The response is sent
        // AFTER the lock is released — wp_send_json_* exits, and a `finally`
        // does not run on exit.
        if (!MealsDB_Slip_Batch::acquire_weekend_lock($parent_id)) {
            wp_send_json_error(['message' => __('A weekend run for this batch is already in progress. Please try again in a moment.', 'meals-db')]);
            return;
        }

        $result = null;
        $error  = null;
        try {
            $result = self::run_weekend($parent_id);
        } catch (\Throwable $e) {
            $error = $e;
        } finally {
            MealsDB_Slip_Batch::release_weekend_lock($parent_id);
        }

        if ($error !== null) {
            self::fail_json($error, __('Could not generate the weekend orders.', 'meals-db'));
            return;
        }
        if (!empty($result['ok'])) {
            wp_send_json_success($result['data']);
        } else {
            wp_send_json_error($result['data']);
        }
    }

    /**
     * The weekend run itself, executed while the per-original lock is held.
     * Returns ['ok' => bool, 'data' => array] for the caller to send; throws
     * only on an unexpected failure.
     *
     * @return array{ok:bool,data:array}
     */
    private static function run_weekend(int $parent_id): array {
        $err = static function (string $message): array {
            return ['ok' => false, 'data' => ['message' => $message]];
        };

        // Loaded INSIDE the lock, so a concurrent cancel/run is already settled.
        $parent = MealsDB_Slip_Batch::get($parent_id);
        if ($parent === null) {
            return $err(__('Original batch not found.', 'meals-db'));
        }
        // A weekend batch never anchors another run: the cutoff and the
        // "already printed" set both belong to the ORIGINAL.
        if ((string) ($parent['batch_type'] ?? 'full') !== 'full') {
            return $err(__('Weekend orders are generated from the original batch, not a weekend batch.', 'meals-db'));
        }
        // Legacy (pre-K25) original: it never recorded which orders it printed,
        // so there is nothing to subtract and a run would re-print them.
        if (!is_array($parent['order_ids'] ?? null)) {
            return $err(__('This batch was generated before weekend orders could be separated from it. Weekend orders can only be generated from a batch generated after this update.', 'meals-db'));
        }

        // Fail closed if any batch in the family cannot be read — a partial
        // "already printed" set would duplicate orders across batches.
        $family = MealsDB_Slip_Batch::get_family($parent_id);
        if ($family === null) {
            if (class_exists('MealsDB_Event_Log')) {
                MealsDB_Event_Log::record([
                    'severity'  => 'error',
                    'category'  => 'slip_batch',
                    'subsystem' => 'slip_batch',
                    'event'     => 'weekend.family_unreadable',
                    'outcome'   => MealsDB_Event_Log::OUTCOME_FAILED,
                    'message'   => 'Weekend run refused: a weekend batch under the original could not be read, so the already-printed set is unknown.',
                    'context'   => ['parent_batch_id' => $parent_id],
                ]);
            }
            return $err(__('Could not read an earlier weekend batch for this original, so the new weekend orders cannot be worked out safely (see Event Log).', 'meals-db'));
        }
        $printed = MealsDB_Slip_Batch::family_order_ids($family);

        $zone   = (string) ($parent['zone_name'] ?? '');
        $date   = (string) ($parent['delivery_date'] ?? '');
        $cutoff = MealsDB_Slip_Batch::weekend_cutoff((string) ($parent['created_at'] ?? ''));
        if ($cutoff === '') {
            return $err(__('Could not compute the weekend cutoff.', 'meals-db'));
        }

        $generator = self::make_pdf_generator();
        // No lower creation bound ('') — the exclusion list does the separating.
        $data = $generator->build_batch_data([$zone], $date, $date, '', $cutoff, $printed);
        $order_count = (int) ($data['order_count'] ?? 0);

        if ($order_count <= 0) {
            // No batch row, no PDF; the button stays enabled.
            return ['ok' => true, 'data' => [
                'no_weekend' => true,
                'message'    => __('No new weekend orders since the last run', 'meals-db'),
            ]];
        }

        // Belt and braces behind the generator's own exclusion: never persist
        // a weekend batch that shares an order ID with its family.
        $printed_set = array_flip($printed);
        foreach ((array) ($data['doc4_orders'] ?? []) as $entry) {
            if (isset($printed_set[(int) ($entry['order_id'] ?? 0)])) {
                throw new \RuntimeException('weekend selection returned an already-printed order');
            }
        }

        $batch_id = MealsDB_Slip_Batch::create($zone, $date, $data['doc4_orders'], 'weekend', $parent_id);
        if ($batch_id <= 0) {
            return $err(__('Could not create the weekend batch (see Event Log).', 'meals-db'));
        }

        self::audit('slip_batch_weekend_generated', $batch_id, 'zone', (string) $parent_id, $zone . ' | ' . $date . ' | ' . $order_count);

        return ['ok' => true, 'data' => [
            'batch_id'    => $batch_id,
            'order_count' => $order_count,
        ]];
    }

    /**
     * Hard-delete a batch row. The confirmation popup is front-end (unit 06);
     * the server just executes.
     *
     * K25: cancelling an ORIGINAL also deletes every weekend batch under it, in
     * one operation (MealsDB_Slip_Batch::cancel), with one audit row per
     * deleted batch. Cancelling a WEEKEND batch deletes only that batch, which
     * frees its orders for the next weekend run. The per-original lock is held
     * so a cancel cannot interleave with a weekend run on the same original
     * (which could otherwise leave a weekend batch behind a deleted original).
     */
    public static function cancel(): void {
        if (!self::guard('settings_modify')) {
            return;
        }
        $batch_id = isset($_POST['batch_id']) ? absint($_POST['batch_id']) : 0;
        if ($batch_id <= 0) {
            wp_send_json_error(['message' => __('Batch not found or already removed.', 'meals-db')]);
            return;
        }

        $batch = MealsDB_Slip_Batch::get($batch_id);
        // The lock is keyed on the ORIGINAL: this batch itself, or its parent
        // when it is a weekend batch.
        $parent_of_weekend = ($batch !== null && (string) ($batch['batch_type'] ?? 'full') === 'weekend')
            ? (int) ($batch['parent_batch_id'] ?? 0)
            : 0;
        $lock_id = $parent_of_weekend > 0 ? $parent_of_weekend : $batch_id;

        if (!MealsDB_Slip_Batch::acquire_weekend_lock($lock_id)) {
            wp_send_json_error(['message' => __('A weekend run for this batch is in progress. Please try again in a moment.', 'meals-db')]);
            return;
        }

        $deleted  = false;
        $children = [];
        $error    = null;
        try {
            // Capture identity for the audit before the rows are gone. Read
            // inside the lock so the child list is exactly what gets deleted.
            $children = MealsDB_Slip_Batch::find_weekend_children($batch_id);
            $deleted  = MealsDB_Slip_Batch::cancel($batch_id);
        } catch (\Throwable $e) {
            $error = $e;
        } finally {
            MealsDB_Slip_Batch::release_weekend_lock($lock_id);
        }

        if ($error !== null) {
            self::fail_json($error, __('Could not cancel the batch.', 'meals-db'));
            return;
        }
        if (!$deleted) {
            wp_send_json_error(['message' => __('Batch not found or already removed.', 'meals-db')]);
            return;
        }

        $zone = $batch ? (string) ($batch['zone_name'] ?? '') : '';
        $date = $batch ? (string) ($batch['delivery_date'] ?? '') : '';

        $deleted_ids = [];
        foreach ($children as $child) {
            $child_id = (int) ($child['batch_id'] ?? 0);
            if ($child_id <= 0) {
                continue;
            }
            self::audit(
                'slip_batch_cancelled',
                $child_id,
                'zone',
                (string) ($child['zone_name'] ?? '') . ' | ' . (string) ($child['delivery_date'] ?? ''),
                'deleted (weekend batch of ' . $batch_id . ')'
            );
            $deleted_ids[] = $child_id;
        }
        self::audit('slip_batch_cancelled', $batch_id, 'zone', $zone . ' | ' . $date, 'deleted');
        $deleted_ids[] = $batch_id;

        wp_send_json_success(['batch_id' => $batch_id, 'deleted_batch_ids' => $deleted_ids]);
    }

    /** History rows for the table (no PII). */
    public static function list_batches(): void {
        if (!self::guard('delivery_slips')) {
            return;
        }
        try {
            $rows = MealsDB_Slip_Batch::list_batches();
            wp_send_json_success(['batches' => $rows]);
        } catch (\Throwable $e) {
            self::fail_json($e, __('Could not load the batch list.', 'meals-db'));
        }
    }

    // ================================================================= //
    //  Downloads (GET file streams)
    // ================================================================= //

    /**
     * Midland Slips for one batch (original or weekend).
     *
     * K25, frozen batch: the by-ID render of that batch's own order_ids — the
     * same orders in the same sequence at any later time. (Pre-K25 a 'full'
     * batch re-rendered live and unwindowed, so once weekend orders existed
     * the "original" reprint grew to include them.)
     */
    public static function download_packing_slips(): void {
        $batch = self::download_guard();
        try {
            $generator = self::make_pdf_generator();

            if (is_array($batch['order_ids'] ?? null)) {
                $pdf = $generator->generate_packing_slips_for_order_ids(
                    (string) ($batch['zone_name'] ?? ''),
                    (string) ($batch['delivery_date'] ?? ''),
                    self::cover_batch($batch),
                    $batch['order_ids']
                );
                self::stream_pdf($pdf, self::filename($batch, 'packing-slips'));
                return;
            }

            // LEGACY (schema 1) — unchanged pre-K25 behaviour. Weekend batch →
            // the live refetch is windowed to the weekend subset; full batch →
            // no window.
            [$created_start, $created_end] = self::legacy_window_for_batch($batch);
            $pdf = $generator->generate_packing_slips_combined(
                (string) ($batch['zone_name'] ?? ''),
                (string) ($batch['delivery_date'] ?? ''),
                self::cover_batch($batch),
                $created_start,
                $created_end
            );
            self::stream_pdf($pdf, self::filename($batch, 'packing-slips'));
        } catch (\Throwable $e) {
            self::fail_die($e);
        }
    }

    /**
     * Jim Slips for one batch (original or weekend): the STORED doc 4 snapshot,
     * padded so each driver block lands on its order's FIRST doc-2 sheet.
     *
     * K25, frozen batch: the page counts come from the batch's own order_ids —
     * the same orders the Midland download renders — and each stored block is
     * paired with its own order's count by order ID. (Pre-K25 the snapshot was
     * paired positionally with counts from the LIVE order set, so any change
     * to that set put blocks on the wrong sheets.)
     */
    public static function download_doc4(): void {
        $batch = self::download_guard();
        try {
            $generator = self::make_pdf_generator();
            $snapshot  = is_array($batch['orders'] ?? null) ? $batch['orders'] : [];

            if (is_array($batch['order_ids'] ?? null)) {
                [$blocks, $counts] = self::align_snapshot(
                    $snapshot,
                    $batch['order_ids'],
                    $generator->doc2_page_counts_for_order_ids(
                        $batch['order_ids'],
                        (string) ($batch['delivery_date'] ?? '')
                    )
                );
                $pdf = $generator->generate_doc4_driver_blocks($blocks, $counts);
                self::stream_pdf($pdf, self::filename($batch, 'driver'));
                return;
            }

            // LEGACY (schema 1) — unchanged: live per-order page counts,
            // windowed identically to the legacy packer render.
            [$created_start, $created_end] = self::legacy_window_for_batch($batch);
            $pdf = $generator->generate_doc4_driver_blocks(
                $snapshot,
                $generator->doc2_page_counts(
                    (string) ($batch['zone_name'] ?? ''),
                    (string) ($batch['delivery_date'] ?? ''),
                    $created_start,
                    $created_end
                )
            );
            self::stream_pdf($pdf, self::filename($batch, 'driver'));
        } catch (\Throwable $e) {
            self::fail_die($e);
        }
    }

    /**
     * "All Midland" — a FRESH render (not a concat of PDFs), invoked on the
     * ORIGINAL batch id, so one cover carries the combined total and the packer
     * "Order N of M" runs 1..M across the whole set.
     *
     * K25, frozen: by ID over the original's order_ids followed by each weekend
     * batch's, oldest first. The live created_end-windowed render is gone for
     * frozen batches.
     */
    public static function download_all_packing_slips(): void {
        $batch = self::download_guard();
        try {
            $generator = self::make_pdf_generator();
            $zone = (string) ($batch['zone_name'] ?? '');
            $date = (string) ($batch['delivery_date'] ?? '');

            if (is_array($batch['order_ids'] ?? null)) {
                $family = self::family_for_all($batch);
                // The cover's take-from-hold initials line reads the snapshot,
                // so it needs every batch's snapshot, in the same sequence.
                $cover = self::cover_batch($batch);
                foreach ($family['weekends'] as $weekend) {
                    $cover['orders'] = array_merge(
                        $cover['orders'],
                        is_array($weekend['orders'] ?? null) ? $weekend['orders'] : []
                    );
                }
                $pdf = $generator->generate_packing_slips_for_order_ids(
                    $zone,
                    $date,
                    $cover,
                    MealsDB_Slip_Batch::family_order_ids($family)
                );
                self::stream_pdf($pdf, self::filename($batch, 'all-packing-slips'));
                return;
            }

            // LEGACY (schema 1) — unchanged: live render up to the legacy
            // (UTC) Sunday bound, no lower bound.
            [, $created_end] = self::legacy_weekend_window((string) ($batch['created_at'] ?? ''));
            $pdf = $generator->generate_packing_slips_combined($zone, $date, self::cover_batch($batch), '', $created_end);
            self::stream_pdf($pdf, self::filename($batch, 'all-packing-slips'));
        } catch (\Throwable $e) {
            self::fail_die($e);
        }
    }

    /**
     * "All Jim" — a FRESH render of the driver blocks over the combined set
     * (built live, not from the stored snapshots), so numbering and padding
     * match the combined packer document.
     *
     * K25, frozen: the blocks AND their page counts are built from one by-ID
     * load of the same ID list "All Midland" renders.
     */
    public static function download_all_doc4(): void {
        $batch = self::download_guard();
        try {
            $generator = self::make_pdf_generator();
            $zone = (string) ($batch['zone_name'] ?? '');
            $date = (string) ($batch['delivery_date'] ?? '');

            if (is_array($batch['order_ids'] ?? null)) {
                $family = self::family_for_all($batch);
                $data   = $generator->build_batch_data_for_order_ids(
                    MealsDB_Slip_Batch::family_order_ids($family),
                    $date
                );
                $pdf = $generator->generate_doc4_driver_blocks(
                    is_array($data['doc4_orders'] ?? null) ? $data['doc4_orders'] : [],
                    is_array($data['page_counts'] ?? null) ? $data['page_counts'] : []
                );
                self::stream_pdf($pdf, self::filename($batch, 'all-driver'));
                return;
            }

            // LEGACY (schema 1) — unchanged.
            [, $created_end] = self::legacy_weekend_window((string) ($batch['created_at'] ?? ''));
            $data = $generator->build_batch_data([$zone], $date, $date, '', $created_end);
            $pdf = $generator->generate_doc4_driver_blocks(
                is_array($data['doc4_orders'] ?? null) ? $data['doc4_orders'] : [],
                $generator->doc2_page_counts($zone, $date, '', $created_end)
            );
            self::stream_pdf($pdf, self::filename($batch, 'all-driver'));
        } catch (\Throwable $e) {
            self::fail_die($e);
        }
    }

    /** The slice of a decoded batch the cover (doc 1) renderer reads. */
    private static function cover_batch(array $batch): array {
        return [
            'order_count' => (int) ($batch['order_count'] ?? 0),
            'orders'      => is_array($batch['orders'] ?? null) ? $batch['orders'] : [],
            'created_at'  => (string) ($batch['created_at'] ?? ''),
        ];
    }

    /**
     * K25: the original + its weekend batches for an "All" download. "All" is
     * defined on the ORIGINAL; a weekend batch id is refused rather than
     * quietly rendering just that weekend. Throws (→ clean wp_die) when the
     * family cannot be fully read, so "All" is never silently partial.
     *
     * @return array{original:array, weekends:array<int,array>}
     */
    private static function family_for_all(array $batch): array {
        if ((string) ($batch['batch_type'] ?? 'full') !== 'full') {
            throw new \RuntimeException('"All" download requested on a weekend batch');
        }
        $family = MealsDB_Slip_Batch::get_family((int) ($batch['batch_id'] ?? 0));
        if ($family === null) {
            throw new \RuntimeException('slip batch family could not be read for the "All" download');
        }
        return $family;
    }

    /**
     * K25: pair each STORED doc 4 block with its own order's doc-2 page count,
     * by order ID. A frozen order that no longer renders (hard-deleted order or
     * client row — absent from $counts_by_id) has no packer slip in the Midland
     * reprint either, so its block is dropped WITH it; keeping it would shift
     * every later block onto the wrong sheet. (The generator records that case
     * as a degraded event.)
     *
     * @param array<int,array> $snapshot     stored doc 4 blocks
     * @param array<int,int>   $order_ids    frozen IDs, same sequence
     * @param array<int,int>   $counts_by_id order_id => doc-2 pages
     * @return array{0:array<int,array>,1:array<int,int>} [blocks, positional counts]
     */
    private static function align_snapshot(array $snapshot, array $order_ids, array $counts_by_id): array {
        $snapshot  = array_values($snapshot);
        $order_ids = array_values($order_ids);
        $blocks = [];
        $counts = [];
        foreach ($snapshot as $i => $block) {
            $oid = is_array($block) ? (int) ($block['order_id'] ?? 0) : 0;
            if ($oid <= 0) {
                $oid = (int) ($order_ids[$i] ?? 0);
            }
            if ($oid <= 0 || !isset($counts_by_id[$oid])) {
                continue;
            }
            $blocks[] = $block;
            $counts[] = (int) $counts_by_id[$oid];
        }
        return [$blocks, $counts];
    }

    /**
     * LEGACY ONLY: the creation-time window a schema-1 batch's downloads are
     * rendered with. A weekend batch renders only orders created after its
     * ORIGINAL batch (up to the legacy UTC Sunday bound); a full batch renders
     * unwindowed. Frozen (K25) batches never come through here.
     *
     * @return array{0:string,1:string} [created_start, created_end]
     */
    private static function legacy_window_for_batch(array $batch): array {
        if ((string) ($batch['batch_type'] ?? 'full') !== 'weekend') {
            return ['', ''];
        }
        $parent_id = (int) ($batch['parent_batch_id'] ?? 0);
        $parent    = $parent_id > 0 ? MealsDB_Slip_Batch::get($parent_id) : null;
        $origin    = $parent !== null
            ? (string) ($parent['created_at'] ?? '')
            : (string) ($batch['created_at'] ?? ''); // defensive fallback
        return self::legacy_weekend_window($origin);
    }

    // ================================================================= //
    //  Guards + helpers
    // ================================================================= //

    /**
     * Shared mutation guard: nonce → manage_options → rate limit, each failing
     * CLOSED with a JSON error. Mirrors MealsDB_Ajax_Invoice_Draft::guard().
     */
    private static function guard(string $rate_bucket): bool {
        if (!check_ajax_referer(self::NONCE_ACTION, 'nonce', false)) {
            wp_send_json_error(['message' => __('Invalid security token.', 'meals-db')]);
            return false;
        }
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Insufficient permissions.', 'meals-db')]);
            return false;
        }
        if (class_exists('MealsDB_Rate_Limiter')
            && !MealsDB_Rate_Limiter::check_rate_limit($rate_bucket)) {
            wp_send_json_error(['message' => __('Rate limit exceeded. Please try again later.', 'meals-db')], 429);
            return false;
        }
        return true;
    }

    /**
     * The download (GET file stream) guard: same three layers, but failing with
     * wp_die (these are top-level links, not XHR), then loads + returns the
     * batch (with decrypted orders). Exits on any failure.
     *
     * @return array the decrypted batch (never returns on failure)
     */
    private static function download_guard(): array {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Insufficient permissions.', 'meals-db'), 403);
        }
        $nonce = isset($_REQUEST['nonce']) ? sanitize_text_field(wp_unslash($_REQUEST['nonce'])) : '';
        if (!wp_verify_nonce($nonce, self::NONCE_ACTION)) {
            wp_die(esc_html__('Invalid or expired download link.', 'meals-db'), 403);
        }
        if (class_exists('MealsDB_Rate_Limiter')
            && !MealsDB_Rate_Limiter::check_rate_limit('delivery_slips')) {
            wp_die(esc_html__('Rate limit exceeded. Please try again later.', 'meals-db'), 429);
        }

        $batch_id = isset($_REQUEST['batch_id']) ? absint($_REQUEST['batch_id']) : 0;
        $batch    = $batch_id > 0 ? MealsDB_Slip_Batch::get($batch_id) : null;
        if ($batch === null) {
            wp_die(esc_html__('Batch not found.', 'meals-db'), 404);
        }
        return $batch;
    }

    private static function stream_pdf(string $pdf, string $filename): void {
        if ($pdf === '') {
            wp_die(esc_html__('No PDF was produced.', 'meals-db'), 500);
        }
        $filename = preg_replace('/[^A-Za-z0-9._-]+/', '-', $filename);
        if ($filename === '' || $filename === null) {
            $filename = 'slips.pdf';
        }
        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
        exit;
    }

    /** Build a GET download URL (nonce in the link) for the history page. */
    public static function download_url(int $batch_id, string $which): string {
        // Keep '_' in the whitelist: the suffix must match the REGISTERED action
        // (e.g. 'packing_slips' → mealsdb_slip_download_packing_slips). Collapsing
        // underscores here would silently 404 the download.
        $action = 'mealsdb_slip_download_' . preg_replace('/[^a-z0-9_]/', '', $which);
        return add_query_arg(
            [
                'action'   => $action,
                'batch_id' => $batch_id,
                'nonce'    => wp_create_nonce(self::NONCE_ACTION),
            ],
            admin_url('admin-ajax.php')
        );
    }

    private static function filename(array $batch, string $kind): string {
        $zone = preg_replace('/[^A-Za-z0-9]+/', '', (string) ($batch['zone_name'] ?? 'zone'));
        $date = preg_replace('/[^0-9-]+/', '', (string) ($batch['delivery_date'] ?? ''));
        return sprintf('%s-%s-%s.pdf', $kind, $zone !== '' ? $zone : 'zone', $date !== '' ? $date : 'date');
    }

    /** Is the configured zone schedule listing this zone? (Fail open if none.) */
    private static function valid_zone(string $zone): bool {
        $schedule = get_option('mealsdb_zone_delivery_schedule', []);
        if (!is_array($schedule) || empty($schedule)) {
            return true; // no schedule configured → don't block generation
        }
        return in_array($zone, array_keys($schedule), true);
    }

    private static function valid_date(string $date): bool {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return false;
        }
        $dt = DateTime::createFromFormat('Y-m-d', $date);
        return $dt !== false && $dt->format('Y-m-d') === $date;
    }

    private static function make_pdf_generator(): MealsDB_Slip_PDF_Generator {
        $client_query = new MealsDB_Delivery_Slip_Generator(
            new MealsDB_WC_Order_Query($GLOBALS['wpdb'])
        );
        $calculator = new MealsDB_Collection_Calculator();
        return new MealsDB_Slip_PDF_Generator($client_query, $calculator);
    }

    /** Committed record change → audit log (STR-LOG boundary). */
    private static function audit(string $action, int $batch_id, string $field, string $old, string $new): void {
        if (class_exists('MealsDB_Logger')) {
            MealsDB_Logger::log($action, $batch_id, $field, $old, $new);
        }
    }

    private static function fail_json(\Throwable $e, string $message): void {
        if (class_exists('MealsDB_Logger')) {
            MealsDB_Logger::error('[MealsDB Slip Batch AJAX] ' . $e->getMessage());
        }
        wp_send_json_error(['message' => $message]);
    }

    private static function fail_die(\Throwable $e): void {
        if (class_exists('MealsDB_Logger')) {
            MealsDB_Logger::error('[MealsDB Slip Batch AJAX] download failed: ' . $e->getMessage());
        }
        wp_die(esc_html__('Unable to produce the document. Please contact an administrator.', 'meals-db'), 500);
    }
}
