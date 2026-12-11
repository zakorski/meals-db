<?php
/**
 * Slip data provider — client + order queries for the Phase T PDF
 * pipeline.
 *
 * Class name retained as MealsDB_Delivery_Slip_Generator for binary
 * compatibility with the new MealsDB_Slip_PDF_Generator constructor
 * signature documented in directives/phase-T-pdf-slips.md. The four
 * screen-rendered slip generators that used to live here (packing,
 * picking, delivery, driver, plus their _by_zones counterparts) were
 * retired in Phase T.
 *
 * @package MealsDB
 */

defined('ABSPATH') || exit;

class MealsDB_Delivery_Slip_Generator {

    /**
     * @var MealsDB_WC_Order_Query
     */
    private $order_query;

    public function __construct(MealsDB_WC_Order_Query $order_query) {
        $this->order_query = $order_query;
    }

    /**
     * Get clients scheduled for delivery on the given date.
     *
     * Matches by day-of-week against the client's delivery_day column.
     * Returns the lighter-weight columns required by the packer
     * pipeline (no encrypted PII).
     *
     * @return array<int, array<string, mixed>> Keyed by wp_user_id.
     */
    public function get_clients_for_delivery_date(string $delivery_date): array {
        global $wpdb;

        // strtotime() falls back to "now" on unparseable input, so a
        // malformed $delivery_date (e.g. "2026-13-01" or a typo) would
        // silently return clients scheduled for today instead of
        // erroring. Require strict Y-m-d format up front.
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $delivery_date)) {
            return [];
        }
        $ts = strtotime($delivery_date);
        if ($ts === false) {
            return [];
        }

        $day_lower = strtolower(date('l', $ts));

        $table = MealsDB_DB::get_table_name(MealsDB_Tables::CLIENTS);
        // delivery_day is needed by delivery_occurrence_for_order (MAJ-6) to
        // map each candidate order to its intended delivery occurrence.
        // delivery_frequency is still carried on the row for backward
        // compatibility but no longer affects the occurrence calculation under
        // the following-week rule.
        //
        // Override owners (Section D rule 11): a client whose order was
        // manually overridden onto this date must be selected even when the
        // date is not their delivery_day weekday — for a Saturday override
        // NO client matches by weekday, so without this clause the
        // overridden order could never reach a slip at all.
        // K26: also the owners of orders whose SHIPPING zone delivers on this
        // weekday — a Wednesday client's order moved to a Friday zone must be
        // reachable from Friday's slips.
        [$where, $params] = self::client_where_with_override_owners(
            array_merge(
                $this->order_query->get_user_ids_with_delivery_date_override($delivery_date, $delivery_date),
                $this->shipping_zone_owner_ids_for_day($day_lower, $delivery_date, $delivery_date)
            ),
            $day_lower
        );
        $sql = $wpdb->prepare(
            "SELECT client_id, wp_user_id, delivery_initials, delivery_area_zone,
                    delivery_area_name, delivery_city, delivery_street_name,
                    client_type, delivery_fee, payment_method,
                    delivery_day, delivery_frequency
             FROM `{$table}`
             {$where}",
            ...$params
        );

        $rows = $wpdb->get_results($sql, ARRAY_A);
        if (!is_array($rows)) {
            return [];
        }

        $clients = [];
        foreach ($rows as $row) {
            $uid = (int) $row['wp_user_id'];
            $clients[$uid] = $row;
        }

        return $clients;
    }

    /**
     * Get clients with full PII for driver delivery slips.
     *
     * Includes first_name, last_name, phone, delivery_fee,
     * payment_method, client_contribution, and client_type — all
     * needed for the driver-facing slip.
     *
     * @return array<int, array<string, mixed>> Keyed by wp_user_id.
     */
    public function get_clients_for_driver_slips(string $delivery_date): array {
        global $wpdb;

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $delivery_date)) {
            return [];
        }
        $ts = strtotime($delivery_date);
        if ($ts === false) {
            return [];
        }

        $day_lower = strtolower(date('l', $ts));

        $table = MealsDB_DB::get_table_name(MealsDB_Tables::CLIENTS);
        // delivery_day is read by delivery_occurrence_for_order (MAJ-6) to
        // compute each order's intended occurrence. delivery_frequency is still
        // selected for backward compatibility but no longer drives the result
        // under the following-week rule.
        // delivery_postal_code / client_phone_2 / alternate_contact_name /
        // alternate_contact_phone_1 / alternate_contact_phone_2 feed
        // MealsDB_Slip_PDF_Generator::build_driver_block (the Midland doc-4
        // driver block). Previously unselected, so postal, secondary phone and
        // the alternate contact rendered blank on the slip and its persisted
        // batch snapshot (U06-slips-1); the skip-empty renderer hid it. None
        // are in ENCRYPTED_CLIENT_COLUMNS, so no decrypt step is needed.
        // Override owners join by user ID regardless of weekday (Section D
        // rule 11) — same clause as get_clients_for_delivery_date().
        // K26: also the owners of orders whose SHIPPING zone delivers on this
        // weekday — a Wednesday client's order moved to a Friday zone must be
        // reachable from Friday's slips.
        [$where, $params] = self::client_where_with_override_owners(
            array_merge(
                $this->order_query->get_user_ids_with_delivery_date_override($delivery_date, $delivery_date),
                $this->shipping_zone_owner_ids_for_day($day_lower, $delivery_date, $delivery_date)
            ),
            $day_lower
        );
        $sql = $wpdb->prepare(
            "SELECT client_id, wp_user_id, delivery_initials, delivery_area_zone,
                    delivery_area_name, delivery_city, delivery_street_name,
                    first_name, last_name, client_phone_1, delivery_fee,
                    client_contribution, payment_method, client_type,
                    delivery_postal_code, client_phone_2, alternate_contact_name,
                    alternate_contact_phone_1, alternate_contact_phone_2,
                    delivery_day, delivery_frequency
             FROM `{$table}`
             {$where}",
            ...$params
        );

        $rows = $wpdb->get_results($sql, ARRAY_A);
        if (!is_array($rows)) {
            return [];
        }

        $clients = [];
        foreach ($rows as $row) {
            $uid = (int) $row['wp_user_id'];

            // first_name / last_name are stored plaintext on modern
            // installs but historical rows may still carry the legacy
            // ciphertext. safe_decrypt is tolerant of either.
            if (!empty($row['first_name'])) {
                $row['first_name'] = MealsDB_Encryption::safe_decrypt($row['first_name']);
            }
            if (!empty($row['last_name'])) {
                $row['last_name'] = MealsDB_Encryption::safe_decrypt($row['last_name']);
            }

            $clients[$uid] = $row;
        }

        return $clients;
    }

    /**
     * Build the client WHERE clause + prepare() params for a slip date,
     * optionally widened to include override owners by wp_user_id
     * (Section D rule 11). With no owners this reduces to the original
     * weekday-only clause — the query shape for the non-override case is
     * unchanged.
     *
     * @param int[]  $override_uids WP user IDs owning overridden orders on the date.
     * @param string $day_lower     Lowercase full weekday name of the slip date.
     * @return array{0: string, 1: array<int, int|string>} [WHERE sql, params]
     */
    private static function client_where_with_override_owners(array $override_uids, string $day_lower): array {
        $override_uids = array_values(array_unique(array_filter(array_map('intval', $override_uids))));
        if (empty($override_uids)) {
            return [
                'WHERE active = 1 AND wp_user_id > 0 AND LOWER(delivery_day) = %s',
                [$day_lower],
            ];
        }
        $placeholders = implode(',', array_fill(0, count($override_uids), '%d'));
        return [
            "WHERE active = 1 AND wp_user_id > 0
               AND (LOWER(delivery_day) = %s OR wp_user_id IN ({$placeholders}))",
            array_merge([$day_lower], $override_uids),
        ];
    }

    /**
     * The first creation date a slip for $start_date can draw an order from.
     *
     * DIRECTIVE delivery-date-next-week-rule: an order delivered on D was
     * created during the PRECEDING calendar week (Monday-based). The latest
     * that creation week's Monday can be is D - offset - 7, where offset is
     * the delivery weekday's distance from Monday (0 for Mon … 6 for Sun). The
     * worst case is a Sunday delivery (offset = 6): prior Monday = D - 13. A
     * fixed 14-day lookback is delivery-day-agnostic and never under-counts;
     * the per-order occurrence filter is authoritative, so a generous window
     * only costs a few extra candidate rows.
     *
     * One definition, shared by the order fetch and the K26 shipping-zone
     * owner lookup so the two can never look at different candidates.
     */
    private static function lookback_start(string $start_date): string {
        return gmdate('Y-m-d', strtotime($start_date . ' -14 days UTC'));
    }

    /**
     * Normalised shipping zones ("Zone N") of the candidate orders for a run,
     * per owner (directive K26). One order query for the whole run.
     *
     * @return array<int, string[]> wp_user_id => distinct normalised zones.
     */
    private function shipping_zones_by_owner(string $start_date, string $end_date): array {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_date)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end_date)
            || $start_date > $end_date) {
            return [];
        }
        $out = [];
        $raw = $this->order_query->get_shipping_zones_by_user(self::lookback_start($start_date), $start_date, $end_date);
        foreach ($raw as $uid => $values) {
            foreach ((array) $values as $value) {
                $zone = MealsDB_Order_Zone::order_zone((string) $value);
                if ($zone !== null) {
                    $out[(int) $uid][$zone] = $zone;
                }
            }
        }
        return array_map('array_values', $out);
    }

    /**
     * Owners of candidate orders whose shipping zone is SCHEDULED on
     * $day_lower — the date-mode extra owners (directive K26).
     *
     * @return int[]
     */
    private function shipping_zone_owner_ids_for_day(string $day_lower, string $start_date, string $end_date): array {
        $uids = [];
        foreach ($this->shipping_zones_by_owner($start_date, $end_date) as $uid => $zones) {
            foreach ($zones as $zone) {
                if (MealsDB_Zone_Day::day_for_zone($zone) === $day_lower) {
                    $uids[] = (int) $uid;
                    break;
                }
            }
        }
        return $uids;
    }

    /**
     * Client WHERE clause + prepare() params for a zone run (directive K26).
     *
     * Profile-zone clients as before, PLUS — when the run's date range is
     * known — the owners of candidate orders whose shipping zone is one of
     * $zone_names. Those owners are selected by wp_user_id with active = 1,
     * regardless of their own zone or day, exactly as override owners are in
     * date mode: their client row is needed to build the slip, and
     * get_orders_for_delivery_range()'s zone filter then keeps only the
     * orders that really belong to this run (an extra owner's other orders,
     * still in their own zone, do not leak in).
     *
     * With no extra owners the clause is the original one, unchanged.
     *
     * @return array{0: string, 1: array<int, int|string>} [WHERE sql, params]
     */
    private function client_where_for_zones(array $zone_names, ?string $start_date, ?string $end_date): array {
        $zone_names   = array_values($zone_names);
        $placeholders = implode(',', array_fill(0, count($zone_names), '%s'));

        $extra = [];
        if ($start_date !== null && $end_date !== null) {
            foreach ($this->shipping_zones_by_owner($start_date, $end_date) as $uid => $zones) {
                foreach ($zones as $zone) {
                    if (MealsDB_Order_Zone::zone_in($zone, $zone_names)) {
                        $extra[] = (int) $uid;
                        break;
                    }
                }
            }
            $extra = array_values(array_unique(array_filter($extra)));
        }

        if (empty($extra)) {
            return [
                "WHERE active = 1 AND wp_user_id > 0 AND delivery_area_name IN ({$placeholders})",
                $zone_names,
            ];
        }
        $uid_placeholders = implode(',', array_fill(0, count($extra), '%d'));
        return [
            "WHERE active = 1 AND wp_user_id > 0
               AND (delivery_area_name IN ({$placeholders}) OR wp_user_id IN ({$uid_placeholders}))",
            array_merge($zone_names, $extra),
        ];
    }

    /**
     * Get active clients in the specified zones (for zone-based mode).
     *
     * K26: given the run's date range, the result also includes the owners of
     * orders whose SHIPPING zone is one of $zone_names, whatever their own
     * profile zone (see client_where_for_zones()). Without the dates it is the
     * profile-zone set only.
     *
     * @param array       $zone_names Zone names to include (e.g. ['Zone 1', 'Zone 3']).
     * @param string|null $start_date Y-m-d run start (inclusive), or null.
     * @param string|null $end_date   Y-m-d run end (inclusive), or null.
     * @return array<int, array<string, mixed>> Keyed by wp_user_id.
     */
    public function get_clients_for_zones(array $zone_names, ?string $start_date = null, ?string $end_date = null): array {
        global $wpdb;

        if (empty($zone_names)) {
            return [];
        }

        $table = MealsDB_DB::get_table_name(MealsDB_Tables::CLIENTS);
        [$where, $params] = $this->client_where_for_zones($zone_names, $start_date, $end_date);

        // delivery_day is required so the zone/range slip can map each order
        // to its delivery occurrence via delivery_occurrence_for_order
        // (GUI-SLIP-RANGE); omitting it would leave the occurrence filter with
        // no weekday and silently drop every order. delivery_frequency is still
        // carried on the row for backward compatibility but no longer affects
        // the occurrence calculation under the following-week rule.
        $sql = $wpdb->prepare(
            "SELECT client_id, wp_user_id, delivery_initials, delivery_area_zone,
                    delivery_area_name, delivery_city, delivery_street_name,
                    client_type, delivery_fee, payment_method,
                    delivery_day, delivery_frequency
             FROM `{$table}`
             {$where}",
            ...$params
        );

        $rows = $wpdb->get_results($sql, ARRAY_A);
        if (!is_array($rows)) {
            return [];
        }

        $clients = [];
        foreach ($rows as $row) {
            $uid = (int) $row['wp_user_id'];
            $clients[$uid] = $row;
        }

        return $clients;
    }

    /**
     * Get clients with full PII for driver slips, filtered by zone.
     *
     * @param array $zone_names Zone names to include.
     * @return array<int, array<string, mixed>> Keyed by wp_user_id.
     */
    public function get_clients_for_zones_driver(array $zone_names, ?string $start_date = null, ?string $end_date = null): array {
        global $wpdb;

        if (empty($zone_names)) {
            return [];
        }

        $table = MealsDB_DB::get_table_name(MealsDB_Tables::CLIENTS);
        [$where, $params] = $this->client_where_for_zones($zone_names, $start_date, $end_date);

        // delivery_day drives the delivery-occurrence filter for the zone/range
        // slip (GUI-SLIP-RANGE). delivery_frequency is still selected for
        // backward compatibility but no longer affects the result under the
        // following-week rule.
        // delivery_postal_code / client_phone_2 / alternate_contact_name /
        // alternate_contact_phone_1 / alternate_contact_phone_2 feed
        // MealsDB_Slip_PDF_Generator::build_driver_block (the Midland doc-4
        // driver block). Previously unselected, so postal, secondary phone and
        // the alternate contact rendered blank on the slip and its persisted
        // batch snapshot (U06-slips-1); the skip-empty renderer hid it. None
        // are in ENCRYPTED_CLIENT_COLUMNS, so no decrypt step is needed.
        $sql = $wpdb->prepare(
            "SELECT client_id, wp_user_id, delivery_initials, delivery_area_zone,
                    delivery_area_name, delivery_city, delivery_street_name,
                    first_name, last_name, client_phone_1, delivery_fee,
                    client_contribution, payment_method, client_type,
                    delivery_postal_code, client_phone_2, alternate_contact_name,
                    alternate_contact_phone_1, alternate_contact_phone_2,
                    delivery_day, delivery_frequency
             FROM `{$table}`
             {$where}",
            ...$params
        );

        $rows = $wpdb->get_results($sql, ARRAY_A);
        if (!is_array($rows)) {
            return [];
        }

        $clients = [];
        foreach ($rows as $row) {
            $uid = (int) $row['wp_user_id'];

            if (!empty($row['first_name'])) {
                $row['first_name'] = MealsDB_Encryption::safe_decrypt($row['first_name']);
            }
            if (!empty($row['last_name'])) {
                $row['last_name'] = MealsDB_Encryption::safe_decrypt($row['last_name']);
            }

            $clients[$uid] = $row;
        }

        return $clients;
    }

    /**
     * Clients with full driver PII for an explicit set of WP user ids
     * (directive K25, frozen slip batches). Same columns and decryption as
     * get_clients_for_zones_driver(), but selected by wp_user_id with NO zone
     * and NO active filter: a batch reprint must still find the client of an
     * order that was printed, even if that client has since moved zone or
     * been deactivated.
     *
     * meals_clients.wp_user_id is not unique (audit MAJ-1). The live zone
     * queries key by wp_user_id and let the last row win; this does the same,
     * ordered so an ACTIVE row beats an inactive one and, among equals, the
     * highest client_id wins.
     *
     * @param int[] $wp_user_ids
     * @return array<int, array<string, mixed>> Keyed by wp_user_id.
     */
    public function get_clients_for_user_ids_driver(array $wp_user_ids): array {
        global $wpdb;

        $wp_user_ids = array_values(array_unique(array_filter(array_map('intval', $wp_user_ids))));
        if (empty($wp_user_ids)) {
            return [];
        }

        $table        = MealsDB_DB::get_table_name(MealsDB_Tables::CLIENTS);
        $placeholders = implode(',', array_fill(0, count($wp_user_ids), '%d'));

        $sql = $wpdb->prepare(
            "SELECT client_id, wp_user_id, delivery_initials, delivery_area_zone,
                    delivery_area_name, delivery_city, delivery_street_name,
                    first_name, last_name, client_phone_1, delivery_fee,
                    client_contribution, payment_method, client_type,
                    delivery_postal_code, client_phone_2, alternate_contact_name,
                    alternate_contact_phone_1, alternate_contact_phone_2,
                    delivery_day, delivery_frequency
             FROM `{$table}`
             WHERE wp_user_id IN ({$placeholders})
             ORDER BY active ASC, client_id ASC",
            ...$wp_user_ids
        );

        $rows = $wpdb->get_results($sql, ARRAY_A);
        if (!is_array($rows)) {
            return [];
        }

        $clients = [];
        foreach ($rows as $row) {
            $uid = (int) $row['wp_user_id'];

            if (!empty($row['first_name'])) {
                $row['first_name'] = MealsDB_Encryption::safe_decrypt($row['first_name']);
            }
            if (!empty($row['last_name'])) {
                $row['last_name'] = MealsDB_Encryption::safe_decrypt($row['last_name']);
            }

            $clients[$uid] = $row;
        }

        return $clients;
    }

    /**
     * Orders (with items) for an explicit ordered list of WC order IDs — the
     * frozen-batch reprint loader (directive K25). No occurrence, zone, status
     * or creation-time filtering; see
     * MealsDB_WC_Order_Query::get_orders_with_items_by_ids().
     *
     * @param int[] $order_ids
     * @return array<int, array<string, mixed>> In input order.
     */
    public function get_orders_by_ids(array $order_ids): array {
        return $this->order_query->get_orders_with_items_by_ids($order_ids);
    }

    /**
     * One HPOS order meta value for many orders (order_id => value).
     *
     * K25: MealsDB_Slip_PDF_Generator's creation-time window has called
     * $client_query->get_order_meta_map() since FOLLOW-UP DIRECTIVE B, but the
     * method only ever existed on MealsDB_WC_Order_Query — so every windowed
     * (weekend / "All") slip path died with "Call to undefined method" and
     * surfaced as a generic error. This passthrough is the missing link.
     *
     * @param int[] $order_ids
     * @return array<int,string>
     */
    public function get_order_meta_map(array $order_ids, string $meta_key): array {
        return $this->order_query->get_order_meta_map($order_ids, $meta_key);
    }

    /**
     * Fetch WC HPOS orders (with items) for a single delivery date, on the
     * DELIVERY basis (MAJ-6).
     *
     * The old single-date path (get_orders_for_date) filters on the order's
     * CREATION date, so an order placed ahead of its delivery day landed on
     * the wrong day's packer/driver slip. This method instead maps each
     * candidate order to its intended delivery occurrence — computed from the
     * client's stored delivery_day + delivery_frequency via
     * delivery_occurrence_for_order() — and keeps only the orders whose
     * occurrence equals $delivery_date.
     *
     * It deliberately does NOT reuse MealsDB_WC_Order_Query::get_orders_for_users
     * as the FILTER (that method's creation-date basis is correct and is still
     * used by reports/reconciliation); it only borrows it to fetch the
     * candidate window, then re-buckets in PHP.
     *
     * @param array<int, array<string, mixed>> $clients       Clients keyed by wp_user_id
     *                                                         (must carry delivery_day;
     *                                                         delivery_frequency is carried
     *                                                         but no longer affects occurrence).
     * @param string                           $delivery_date Y-m-d slip date.
     * @return array<int, array<string, mixed>> Orders (with items) due on $delivery_date.
     */
    public function get_orders_for_delivery_date(array $clients, string $delivery_date): array {
        // Single-date is just the degenerate range [D, D]. Both slip paths
        // share get_orders_for_delivery_range() so the occurrence filter can
        // never drift between them again (that divergence was GUI-SLIP-RANGE:
        // MAJ-6 fixed the single-date path but left the range path on the raw
        // creation-date query).
        return $this->get_orders_for_delivery_range($clients, $delivery_date, $delivery_date);
    }

    /**
     * Fetch WC HPOS orders (with items) whose DELIVERY occurrence falls within
     * [$start_date, $end_date] inclusive (GUI-SLIP-RANGE, generalising MAJ-6).
     *
     * This is the shared selection used by BOTH slip paths — the single-date
     * slip (range [D, D]) and the by-zone/date-range slip. The semantics are
     * "orders DELIVERED within the range," NOT "orders CREATED within the
     * range": a packer/driver slip is about what ships on a given day, so an
     * order placed ahead of its delivery day must land on the slip for the day
     * it is delivered, regardless of when it was created.
     *
     * The previous by-zone path (get_orders_for_range) selected on
     * date_created_gmt with no occurrence filter, so a range slip pulled every
     * order CREATED in the window and printed each order's own (scattered)
     * delivery date — the pre-MAJ-6 bug, still live on the range path. This
     * routes the range path through the same delivery_occurrence_for_order()
     * test the single-date path uses.
     *
     * @param array<int, array<string, mixed>> $clients    Clients keyed by wp_user_id
     *                                                      (must carry delivery_day;
     *                                                      delivery_frequency is carried
     *                                                      but no longer affects occurrence).
     * @param string                           $start_date Y-m-d range start (inclusive).
     * @param string                           $end_date   Y-m-d range end (inclusive).
     * @param string[]|null                    $zone_names K26: when given, keep only orders whose
     *                                                      EFFECTIVE zone is one of these
     *                                                      (case-insensitive). Null = no zone filter
     *                                                      (date mode, the order audit).
     * @return array<int, array<string, mixed>> Orders (with items) delivered in the range,
     *                                          each carrying delivery_occurrence and effective_zone.
     */
    public function get_orders_for_delivery_range(array $clients, string $start_date, string $end_date, ?array $zone_names = null): array {
        if (empty($clients)) {
            return [];
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_date)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end_date)) {
            return [];
        }
        if ($start_date > $end_date) {
            return [];
        }

        // Fixed 14-day creation lookback — see lookback_start(). frequency no
        // longer drives the window width (it has no effect on occurrence under
        // the following-week rule).
        $window_start = self::lookback_start($start_date);

        $candidates = $this->order_query->get_orders_with_items_for_users(
            array_keys($clients),
            $window_start,
            $end_date
        );

        // Override-aware selection (delivery-date-override directive,
        // Section D). Rule 9: an operator-set _delivery_date meta decides
        // which slip the order belongs to — "meta wins, occurrence
        // otherwise". Rule 10: overridden orders are fetched by a meta
        // query, because an override can move delivery arbitrarily far
        // from the creation date, outside any widened creation window.
        $override_rows = $this->order_query->get_orders_with_items_for_users_by_delivery_date(
            array_keys($clients),
            $start_date,
            $end_date
        );

        $by_id        = [];
        $override_map = [];
        foreach ($candidates as $order) {
            $by_id[(int) ($order['order_id'] ?? 0)] = $order;
        }
        foreach ($override_rows as $order) {
            $oid = (int) ($order['order_id'] ?? 0);
            $val = (string) ($order['delivery_date_override'] ?? '');
            if ($oid > 0 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
                $override_map[$oid] = $val;
            }
            $by_id[$oid] = $order;
        }

        if (empty($by_id)) {
            return [];
        }

        // A creation-window candidate may be overridden OUT of this range
        // (its meta isn't in $override_rows — that query is range-bound),
        // in which case it must LEAVE its computed-occurrence slip. Look
        // up the remaining candidates' overrides in one query.
        $unknown = array_diff(array_keys($by_id), array_keys($override_map));
        if (!empty($unknown)) {
            foreach ($this->order_query->get_delivery_date_overrides(array_values($unknown)) as $oid => $val) {
                $override_map[(int) $oid] = (string) $val;
            }
        }

        // DIRECTIVE slips-exclude-non-delivery-orders: resolve the
        // non-deliverable product id set ONCE, before the per-order loop.
        $non_deliverable = self::non_deliverable_product_id_set();

        $matched = [];
        foreach ($by_id as $oid => $order) {
            $uid    = (int) ($order['wp_user_id'] ?? 0);
            $client = $clients[$uid] ?? null;
            if ($client === null) {
                continue;
            }

            // DIRECTIVE slips-exclude-non-delivery-orders: drop orders that
            // carry NOTHING deliverable — the monthly contribution-reset
            // orders ($0.00, one contribution line item, no meals) were being
            // rendered as full packer/driver slips (~60-100 phantom slips a
            // month). This runs BEFORE the override branch below so an
            // operator-set _delivery_date on a reset order cannot force it
            // onto a slip either. The test is on line-item CONTENT, never on
            // order total or status — a legitimate delivery fully covered by
            // allowance + contribution totals $0.00 and must still print.
            if (!$this->order_has_deliverable_item($order, $non_deliverable)) {
                continue;
            }

            // K26: the order's EFFECTIVE zone — its own shipping zone when it
            // has one, else the client's. Carried on the row for the slip and
            // the order audit. In a zone run this is the membership test: an
            // order moved to another zone leaves its profile zone's run and
            // joins the other zone's, and an extra owner (pulled in for one
            // re-zoned order) does not bring their home-zone orders along.
            // Applied BEFORE the override branch — a date override decides the
            // day, never the zone.
            $shipping_zone = isset($order['shipping_zone_raw']) ? (string) $order['shipping_zone_raw'] : null;
            $order['effective_zone'] = MealsDB_Order_Zone::effective_zone($shipping_zone, $client);
            if ($zone_names !== null && !MealsDB_Order_Zone::zone_in($order['effective_zone'], $zone_names)) {
                continue;
            }

            // Rule 9: a well-formed override is authoritative for slip
            // MEMBERSHIP, not just the printed header. In range → selected
            // on the override date; out of range → excluded outright (it
            // moved to another day's slip). Either way the occurrence math
            // below is never consulted, so an order can appear on exactly
            // one slip date.
            $override = $override_map[$oid] ?? '';
            if ($override !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $override)) {
                if ($override >= $start_date && $override <= $end_date) {
                    $order['delivery_occurrence'] = $override;
                    $matched[] = $order;
                }
                continue;
            }

            // K26: the computed occurrence uses the order's EFFECTIVE day —
            // the client's day when the order is in the client's zone, the
            // order zone's scheduled day when it was moved (null if that zone
            // is unscheduled: the order has no computed date and is surfaced
            // by the "orders on no slip" warning instead).
            $created    = (string) ($order['date_created_gmt'] ?? '');
            $occurrence = self::delivery_occurrence_for_order($created, [
                'delivery_day' => (string) (MealsDB_Order_Zone::effective_day($shipping_zone, $client) ?? ''),
            ]);
            // Y-m-d strings compare correctly with lexical >=/<=.
            if ($occurrence !== null && $occurrence >= $start_date && $occurrence <= $end_date) {
                // Carry the computed occurrence onto the order so the slip
                // prints the DELIVERY date, not the creation date. Without
                // this, an order-ahead order (created 2026-05-15, delivered
                // 2026-05-28) is correctly INCLUDED by the filter above but
                // resolve_delivery_date() falls back to date_created_gmt and
                // prints 2026-05-15 — re-introducing out-of-range dates on the
                // slip after we just filtered them out. An explicit
                // _delivery_date order meta still wins over this computed
                // value (see resolve_delivery_date()).
                $order['delivery_occurrence'] = $occurrence;
                $matched[] = $order;
            }
        }

        return $matched;
    }

    /**
     * The product ids that do NOT represent a deliverable item — fees,
     * client-contribution, and overage products. An order whose line items
     * are drawn ENTIRELY from this set carries nothing the packer or driver
     * needs to handle, so it must not appear on a slip
     * (DIRECTIVE slips-exclude-non-delivery-orders).
     *
     * Resolves through the CONFIGURED ids
     * (MealsDB_Invoice_Generator::get_fee_product_ids() +
     * MealsDB_Operational_Constants::overage_product_ids()), never the seed
     * constants, so a re-pointed SKU is still recognised. This mirrors the
     * resolution MealsDB_Slip_PDF_Generator already uses to strip fee/overage
     * lines from the rendered slip — same authority, one exclusion vocabulary.
     * IDs are NOT hard-coded here by design.
     *
     * @return array<int, true> Excluded product ids, keyed for O(1) lookup.
     */
    public static function non_deliverable_product_id_set(): array {
        $excluded = [];

        $fee_ids = (class_exists('MealsDB_Invoice_Generator')
            && method_exists('MealsDB_Invoice_Generator', 'get_fee_product_ids'))
            ? MealsDB_Invoice_Generator::get_fee_product_ids()
            : MealsDB_Operational_Constants::default_fee_product_ids();
        foreach ((array) $fee_ids as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $excluded[$id] = true;
            }
        }

        foreach (MealsDB_Operational_Constants::overage_product_ids() as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $excluded[$id] = true;
            }
        }

        return $excluded;
    }

    /**
     * True when an order carries at least one DELIVERABLE line item — a line
     * item whose product is NOT in the fee/contribution/overage exclusion set
     * (DIRECTIVE slips-exclude-non-delivery-orders, DENYLIST rule).
     *
     * The denylist is deliberate: we do NOT allowlist product_type='meal'/
     * 'side'. An allowlist would DROP an order whose product isn't classified
     * in meals_products (a one-off SKU, a mis-seeded product) — i.e. it could
     * hide a real delivery. The denylist only ever removes an order whose line
     * items are ENTIRELY fees/overage, which is exactly the contribution-reset
     * signature. "When unsure, keep it on the slip" is the safe error for a
     * packer. An order with no line items at all is not deliverable (nothing
     * to pack).
     *
     * @param array<string, mixed> $order    Order row carrying an 'items' array.
     * @param array<int, true>     $excluded Non-deliverable product id set.
     */
    private function order_has_deliverable_item(array $order, array $excluded): bool {
        $items = $order['items'] ?? [];
        if (!is_array($items) || empty($items)) {
            return false;
        }
        foreach ($items as $item) {
            $pid = (int) ($item['wc_product_id'] ?? 0);
            if ($pid > 0 && !isset($excluded[$pid])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Map an order to the delivery occurrence it belongs to (MAJ-6).
     *
     * DIRECTIVE delivery-date-next-week-rule: the occurrence is always the
     * client's delivery weekday in the calendar week FOLLOWING the order
     * creation date (Monday-based ISO weeks). Delegates to
     * MealsDB_Date_Calculator::next_week_delivery_date().
     *
     * delivery_frequency is deliberately NOT read. A parameter that no longer
     * affects the result is how the next reader reintroduces the old
     * snap-within-week + roll-by-frequency bug. Frequency may still be stored
     * on the client row but is irrelevant to occurrence calculation.
     *
     * @param string               $order_created_date Y-m-d or 'Y-m-d H:i:s'.
     * @param array<string, mixed> $client             Must carry delivery_day (string, any case).
     * @return string|null Y-m-d occurrence, or null when the delivery day is
     *                     blank/unknown (order falls out of every slip).
     */
    public static function delivery_occurrence_for_order(string $order_created_date, array $client): ?string {
        $created = substr($order_created_date, 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $created)) {
            return null;
        }
        $delivery_day = isset($client['delivery_day']) ? (string) $client['delivery_day'] : '';

        // DIRECTIVE delivery-date-next-week-rule: delivery defaults to the
        // client's delivery weekday in the calendar week FOLLOWING the order
        // date. Frequency is deliberately NOT read here — a parameter that no
        // longer affects the result is how the next reader reintroduces the old
        // snap-within-week + roll-by-frequency bug. Blank/unknown day -> null
        // (order falls out of every slip; "blank means blank").
        return MealsDB_Date_Calculator::next_week_delivery_date($created, $delivery_day);
    }

}
