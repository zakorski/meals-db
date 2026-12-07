<?php
/**
 * Midland packing-slip batch service (directive 04, Midland packing documents).
 *
 * Persistence + service layer for the packing-slip workflow:
 *   generate (persist the per-order doc 4 payloads) → [cancel].
 * Pure persistence/service: NO HTML, NO AJAX (those are unit 05/06).
 *
 * Modeled directly on MealsDB_Invoice_Draft — same disciplines:
 *   - QW-2: fail CLOSED — the doc4_payload carries decrypted client PII
 *     (name/address/phone), so it is encrypted at rest via
 *     MealsDB_Encryption::encode_payload(); a failure to encrypt is a refusal
 *     to persist, never a plaintext fallback.
 *   - STR-LOG boundary: a committed artifact (batch created) is audited by the
 *     AJAX layer (unit 05); an attempt/failure (encryption failed) goes to the
 *     operational trunk here.
 *   - Fail-safe: every public method swallows its own \Throwable and returns a
 *     sentinel (0 / null / false) — it never propagates out.
 *
 * The doc 4 payloads are the only artifact persisted, and they live encrypted
 * IN the table (the doc4_payload column) — there are no on-disk files. cancel()
 * is a hard delete of the row.
 *
 * K25 — FROZEN MEMBERSHIP. Payload schema 2 stores `order_ids` beside `orders`:
 * the WC order IDs the batch printed, in exactly the doc 4 snapshot order. Every
 * download of a schema-2 batch renders from that list (the generator's by-ID
 * path), never from a re-run of the live selection — so a reprint is the same
 * orders in the same sequence however the order set has changed since. A
 * schema-1 batch (created before K25) has no IDs; get() reports
 * `order_ids = null` and the AJAX layer keeps its pre-K25 behaviour.
 *
 * K25 — WEEKEND RUNS are repeatable and defined as a set difference: the live
 * selection up to the weekend cutoff (weekend_cutoff()) MINUS every order ID
 * already printed under the original (family_order_ids()). Each run is its own
 * 'weekend' row under the original; weekend_lock() serialises runs per original
 * so two batches can never share an order ID.
 */
defined('ABSPATH') || exit;

class MealsDB_Slip_Batch {

    /** Payload schema version, for forward migration of the JSON shape. */
    private const PAYLOAD_SCHEMA = 2;

    /** Seconds a weekend run waits for another run on the same original. */
    private const WEEKEND_LOCK_WAIT = 10;

    public const STATUS_GENERATED = 'generated';

    /**
     * Create a batch from the per-order doc 4 payloads. The caller (unit 05's
     * generate handler) supplies already-built, positional driver-block arrays
     * — one element per order, in the SAME order doc 2 is emitted. Returns the
     * batch_id, or 0 on failure (never throws).
     *
     * @param string             $zone_name     delivery zone for this batch
     * @param string             $delivery_date 'Y-m-d'
     * @param array<int,array>   $doc4_payloads ordered list of driver blocks
     * @return int batch_id, or 0 on failure.
     */
    public static function create(
        string $zone_name,
        string $delivery_date,
        array $doc4_payloads,
        string $batch_type = 'full',
        int $parent_batch_id = 0
    ): int {
        try {
            $zone_name = trim($zone_name);
            if ($zone_name === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $delivery_date)) {
                return 0;
            }
            // Directive 4: only 'full' and 'weekend' are valid; anything else
            // falls back to 'full' rather than persisting a bad discriminator.
            $batch_type = in_array($batch_type, ['full', 'weekend'], true) ? $batch_type : 'full';

            // Re-index to a clean 0..N-1 list so the positional pairing with
            // doc 2 (element N ↔ order N+1) is unambiguous downstream.
            $orders  = array_values($doc4_payloads);

            // K25: freeze membership + sequence. order_ids is derived from the
            // snapshot entries themselves so the two can never be built out of
            // step. Fail CLOSED on a missing or repeated ID: a schema-2 batch
            // without a complete ID list could not be reprinted or deduped
            // against, and would quietly behave like a legacy batch.
            $order_ids = [];
            foreach ($orders as $entry) {
                $oid = is_array($entry) ? (int) ($entry['order_id'] ?? 0) : 0;
                if ($oid <= 0 || isset($order_ids[$oid])) {
                    if (class_exists('MealsDB_Event_Log')) {
                        MealsDB_Event_Log::record([
                            'severity'  => 'error',
                            'category'  => 'slip_batch',
                            'subsystem' => 'slip_batch',
                            'event'     => 'create.bad_order_ids',
                            'outcome'   => MealsDB_Event_Log::OUTCOME_FAILED,
                            'message'   => 'Slip batch not created: a doc 4 entry has a missing or duplicate order_id.',
                        ]);
                    }
                    return 0;
                }
                $order_ids[$oid] = $oid;
            }

            $payload = [
                'schema'    => self::PAYLOAD_SCHEMA,
                'orders'    => $orders,
                'order_ids' => array_values($order_ids),
            ];

            $encoded = MealsDB_Encryption::encode_payload($payload);
            if ($encoded === false) {
                // QW-2 fail-closed: no plaintext PII at rest. Surface as a
                // degraded operational event (STR-LOG: attempt/failure → trunk),
                // then bail without inserting.
                if (class_exists('MealsDB_Event_Log')) {
                    MealsDB_Event_Log::record([
                        'severity'  => 'error',
                        'category'  => 'slip_batch',
                        'subsystem' => 'slip_batch',
                        'event'     => 'create.encrypt_failed',
                        'outcome'   => MealsDB_Event_Log::OUTCOME_DEGRADED,
                        'message'   => 'Slip batch not created: doc4 payload encryption failed.',
                    ]);
                }
                return 0;
            }

            global $wpdb;
            $table = MealsDB_DB::get_table_name(MealsDB_Tables::SLIP_BATCHES);
            $now   = gmdate('Y-m-d H:i:s');

            $ok = $wpdb->insert($table, [
                'zone_name'       => $zone_name,
                'delivery_date'   => $delivery_date,
                'order_count'     => count($orders),
                'doc4_payload'    => $encoded,
                'status'          => self::STATUS_GENERATED,
                'batch_type'      => $batch_type,
                'parent_batch_id' => $parent_batch_id > 0 ? $parent_batch_id : null,
                'created_by'      => function_exists('get_current_user_id') ? (int) get_current_user_id() : null,
                'created_at'      => $now,
                'updated_at'      => $now,
            ], ['%s', '%s', '%d', '%s', '%s', '%s', '%d', '%d', '%s', '%s']);

            if ($ok === false) {
                return 0;
            }

            return (int) $wpdb->insert_id;
        } catch (\Throwable $e) {
            self::log_error('create', $e);
            return 0;
        }
    }

    /**
     * Load + decrypt a batch. Returns null if missing or undecryptable.
     *
     * @return array|null Meta columns plus a decoded 'orders' key (the ordered
     *                    list of doc 4 driver blocks) and 'order_ids' — the
     *                    frozen, ordered WC order IDs (K25, payload schema 2),
     *                    or NULL for a schema-1 batch created before K25.
     *                    Never returns ciphertext.
     */
    public static function get(int $batch_id): ?array {
        try {
            if ($batch_id <= 0) {
                return null;
            }

            global $wpdb;
            $table = MealsDB_DB::get_table_name(MealsDB_Tables::SLIP_BATCHES);

            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT batch_id, zone_name, delivery_date, order_count, doc4_payload,
                        status, batch_type, parent_batch_id, created_by, created_at, updated_at
                 FROM `{$table}` WHERE batch_id = %d",
                $batch_id
            ), ARRAY_A);

            if (!is_array($row) || empty($row)) {
                return null;
            }

            $payload = MealsDB_Encryption::decode_payload((string) ($row['doc4_payload'] ?? ''));
            if ($payload === null) {
                // Undecryptable / corrupt payload — surface as missing rather
                // than handing back ciphertext.
                return null;
            }

            // Replace the raw encrypted column with the decoded order list.
            unset($row['doc4_payload']);
            $row['orders'] = (isset($payload['orders']) && is_array($payload['orders']))
                ? array_values($payload['orders'])
                : [];

            // K25: null (not []) is the legacy marker — "this batch never
            // recorded what it printed", which callers must not confuse with
            // "it printed nothing".
            $row['order_ids'] = ((int) ($payload['schema'] ?? 1) >= 2
                    && isset($payload['order_ids']) && is_array($payload['order_ids']))
                ? array_values(array_map('intval', $payload['order_ids']))
                : null;

            return $row;
        } catch (\Throwable $e) {
            self::log_error('get', $e);
            return null;
        }
    }

    /**
     * List batches (newest first), optionally filtered by zone / delivery date /
     * status. Meta only — does NOT decrypt or return the doc 4 payload, so the
     * history view never touches PII.
     *
     * @param array $filters ['zone_name'=>..., 'delivery_date'=>..., 'status'=>...]
     * @return array<int,array> meta rows.
     */
    public static function list_batches(array $filters = []): array {
        try {
            global $wpdb;
            $table = MealsDB_DB::get_table_name(MealsDB_Tables::SLIP_BATCHES);

            $where  = [];
            $params = [];
            if (!empty($filters['zone_name'])) {
                $where[]  = 'zone_name = %s';
                $params[] = (string) $filters['zone_name'];
            }
            if (!empty($filters['delivery_date'])) {
                $where[]  = 'delivery_date = %s';
                $params[] = (string) $filters['delivery_date'];
            }
            if (!empty($filters['status'])) {
                $where[]  = 'status = %s';
                $params[] = (string) $filters['status'];
            }

            // doc4_payload is deliberately NOT selected — list view needs no PII.
            $sql = "SELECT batch_id, zone_name, delivery_date, order_count,
                           status, batch_type, parent_batch_id, created_by, created_at, updated_at
                    FROM `{$table}`";
            if (!empty($where)) {
                $sql .= ' WHERE ' . implode(' AND ', $where);
            }
            $sql .= ' ORDER BY created_at DESC, batch_id DESC';

            $prepared = !empty($params) ? $wpdb->prepare($sql, ...$params) : $sql;
            $rows     = $wpdb->get_results($prepared, ARRAY_A);
            if (!is_array($rows)) {
                return [];
            }

            return $rows;
        } catch (\Throwable $e) {
            self::log_error('list_batches', $e);
            return [];
        }
    }

    /**
     * K25: every weekend batch generated under an original ('full') batch,
     * OLDEST FIRST — the order they are labelled ("Weekend 1", "Weekend 2", …)
     * and concatenated for the "All" downloads. Meta only (no PII, nothing
     * decrypted). Replaces find_weekend_child(): a weekend run is repeatable,
     * so there can be any number of children.
     *
     * @return array<int,array> meta rows; [] when none (or on failure).
     */
    public static function find_weekend_children(int $parent_batch_id): array {
        try {
            if ($parent_batch_id <= 0) {
                return [];
            }
            global $wpdb;
            $table = MealsDB_DB::get_table_name(MealsDB_Tables::SLIP_BATCHES);
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT batch_id, zone_name, delivery_date, order_count,
                        status, batch_type, parent_batch_id, created_by, created_at, updated_at
                 FROM `{$table}`
                 WHERE parent_batch_id = %d AND batch_type = 'weekend'
                 ORDER BY created_at ASC, batch_id ASC",
                $parent_batch_id
            ), ARRAY_A);
            return is_array($rows) ? array_values($rows) : [];
        } catch (\Throwable $e) {
            self::log_error('find_weekend_children', $e);
            return [];
        }
    }

    /**
     * K25: the frozen order IDs of an original batch and of each weekend batch
     * under it (oldest first), plus each batch's doc 4 snapshot.
     *
     * Returns NULL — and the caller must refuse — when the answer cannot be
     * trusted: the original is missing, or ANY batch in the family is
     * undecryptable or has no order_ids. "Already printed" computed from a
     * partial family would let a weekend run re-print orders, so this fails
     * closed rather than returning what it could read.
     *
     * @return array{original:array, weekends:array<int,array>}|null each element
     *         is a get() row (meta + 'orders' + 'order_ids').
     */
    public static function get_family(int $original_batch_id): ?array {
        try {
            $original = self::get($original_batch_id);
            if ($original === null || !is_array($original['order_ids'] ?? null)) {
                return null;
            }
            $weekends = [];
            foreach (self::find_weekend_children($original_batch_id) as $meta) {
                $child = self::get((int) ($meta['batch_id'] ?? 0));
                if ($child === null || !is_array($child['order_ids'] ?? null)) {
                    return null;
                }
                $weekends[] = $child;
            }
            return ['original' => $original, 'weekends' => $weekends];
        } catch (\Throwable $e) {
            self::log_error('get_family', $e);
            return null;
        }
    }

    /**
     * K25: flatten a get_family() result to one ordered ID list — the original
     * first, then each weekend batch oldest first. This is both the "already
     * printed" set for the next weekend run and the sequence of the "All"
     * downloads. De-duplicated defensively (first occurrence wins).
     *
     * @return array<int,int>
     */
    public static function family_order_ids(array $family): array {
        $ids = [];
        $batches = array_merge([$family['original'] ?? []], $family['weekends'] ?? []);
        foreach ($batches as $batch) {
            foreach ((array) ($batch['order_ids'] ?? []) as $oid) {
                $oid = (int) $oid;
                if ($oid > 0) {
                    $ids[$oid] = $oid;
                }
            }
        }
        return array_values($ids);
    }

    /**
     * K25: the weekend cutoff for an original batch — 23:59:59 SITE time on the
     * Sunday on or after the batch's created_at (the same Sunday when it was
     * generated on a Sunday), returned as a UTC 'Y-m-d H:i:s' string for
     * comparison against order entry times (which are stored in UTC).
     *
     * "Sunday" and its end-of-day are resolved in the site timezone
     * (America/Halifax) and only THEN converted. The pre-K25 window did both in
     * UTC, which put the bound at 7:59 PM Atlantic in winter (8:59 PM in
     * summer) and dropped Sunday-evening orders; it also picked the wrong
     * Sunday for a batch generated late Sunday evening Atlantic, which is
     * already Monday in UTC.
     *
     * @param string $created_at the original batch's created_at (UTC).
     * @return string UTC datetime, or '' when $created_at is unparseable.
     */
    public static function weekend_cutoff(string $created_at): string {
        try {
            if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $created_at)) {
                return '';
            }
            $utc   = new \DateTimeZone('UTC');
            $local = (new \DateTimeImmutable($created_at, $utc))->setTimezone(self::site_timezone());

            $days_to_sunday = (7 - (int) $local->format('w')) % 7; // 0 = Sunday
            // Calendar-day arithmetic in the site zone, so a DST change between
            // the batch and its Sunday cannot shift the bound by an hour.
            $cutoff = $local->modify('+' . $days_to_sunday . ' days')->setTime(23, 59, 59);

            return $cutoff->setTimezone($utc)->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            self::log_error('weekend_cutoff', $e);
            return '';
        }
    }

    /**
     * The site timezone. Outside WordPress (unit tests, CLI without WP) fall
     * back to the operation's own zone rather than UTC — the weekend cutoff is
     * meaningless in UTC, which is the bug K25 fixed.
     */
    public static function site_timezone(): \DateTimeZone {
        if (function_exists('wp_timezone')) {
            return wp_timezone();
        }
        return new \DateTimeZone('America/Halifax');
    }

    /**
     * K25: take the per-original weekend lock (MySQL GET_LOCK — atomic, and
     * released by the server if the request dies, so it cannot be left stuck
     * the way a transient can). Two simultaneous "Generate Weekend Orders"
     * clicks would otherwise both read the same "already printed" set and
     * create two weekend batches holding the same orders. The second request
     * waits up to WEEKEND_LOCK_WAIT seconds, then is refused.
     *
     * Fails CLOSED: anything but a clean "1" from GET_LOCK is "not acquired".
     */
    public static function acquire_weekend_lock(int $parent_batch_id): bool {
        try {
            if ($parent_batch_id <= 0) {
                return false;
            }
            global $wpdb;
            $got = $wpdb->get_var($wpdb->prepare(
                'SELECT GET_LOCK(%s, %d)',
                self::weekend_lock_name($parent_batch_id),
                self::WEEKEND_LOCK_WAIT
            ));
            return (string) $got === '1';
        } catch (\Throwable $e) {
            self::log_error('acquire_weekend_lock', $e);
            return false;
        }
    }

    /** Release the per-original weekend lock. Never throws. */
    public static function release_weekend_lock(int $parent_batch_id): void {
        try {
            if ($parent_batch_id <= 0) {
                return;
            }
            global $wpdb;
            $wpdb->get_var($wpdb->prepare(
                'SELECT RELEASE_LOCK(%s)',
                self::weekend_lock_name($parent_batch_id)
            ));
        } catch (\Throwable $e) {
            self::log_error('release_weekend_lock', $e);
        }
    }

    /**
     * GET_LOCK names are server-global, so the table prefix scopes the lock to
     * this install (two sites on one MySQL server must not block each other).
     */
    private static function weekend_lock_name(int $parent_batch_id): string {
        global $wpdb;
        $prefix = is_object($wpdb) && isset($wpdb->prefix) ? (string) $wpdb->prefix : '';
        return substr($prefix . 'mealsdb_slip_weekend_' . $parent_batch_id, 0, 64);
    }

    /**
     * Hard-delete a batch row. Operator decision (the directive): cancel is a
     * permanent delete; they regenerate from scratch if needed. The audit log
     * entry is written by the AJAX layer (unit 05), which owns the request
     * context. Returns true if the row was deleted.
     *
     * K25: cancelling an ORIGINAL also deletes every weekend batch under it, in
     * the same single DELETE — a weekend batch without its original has no row
     * on the page (weekend rows are only ever shown inside their original's
     * row), so it would be an unreachable orphan holding client PII. For a
     * weekend batch the parent clause matches nothing, so only that row goes;
     * its orders are then no longer "already printed" and the next weekend run
     * picks them up again.
     */
    public static function cancel(int $batch_id): bool {
        try {
            if ($batch_id <= 0) {
                return false;
            }

            global $wpdb;
            $table = MealsDB_DB::get_table_name(MealsDB_Tables::SLIP_BATCHES);

            $deleted = $wpdb->query($wpdb->prepare(
                "DELETE FROM `{$table}`
                 WHERE batch_id = %d OR (parent_batch_id = %d AND batch_type = 'weekend')",
                $batch_id,
                $batch_id
            ));
            if ($deleted === false || (int) $deleted === 0) {
                return false;
            }

            return true;
        } catch (\Throwable $e) {
            self::log_error('cancel', $e);
            return false;
        }
    }

    /**
     * Internal: breadcrumb a swallowed exception. Fail-safe — never throws.
     */
    private static function log_error(string $op, \Throwable $e): void {
        if (class_exists('MealsDB_Logger')) {
            MealsDB_Logger::error('[MealsDB Slip_Batch] ' . $op . ' failed: ' . $e->getMessage());
        } else {
            error_log('[MealsDB Slip_Batch] ' . $op . ' failed: ' . $e->getMessage());
        }
    }
}
