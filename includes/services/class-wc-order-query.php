<?php
/**
 * WooCommerce HPOS order query service for Meals DB.
 *
 * Single point of access for all queries against WC HPOS tables.
 * Invoice generators, slip generators, and reports should use this
 * class rather than querying WC tables directly.
 *
 * @package MealsDB
 */

defined('ABSPATH') || exit;

class MealsDB_WC_Order_Query {

    /**
     * Order statuses that never represent a real cooked/delivered order and so
     * are excluded from every order projection (single source — was duplicated
     * verbatim across four method signatures; audit synthesis T8). wc-failed /
     * wc-refunded must never count; wc-checkout-draft is the HPOS abandoned-
     * checkout placeholder; wc-pending is excluded per the operator (an unpaid
     * pending order is not delivered until payment clears).
     *
     * @var string[]
     */
    private const EXCLUDED_ORDER_STATUSES = [
        'wc-cancelled', 'wc-on-hold', 'wc-draft', 'draft', 'wc-trash', 'trash',
        'wc-failed', 'wc-refunded', 'wc-checkout-draft', 'wc-pending',
    ];

    /**
     * The parked-draft statuses (Directive 1: Save as Draft). A draft is NOT a
     * placed order — it must never appear on slips, invoices, the allocation
     * ledger, the order audit, or the PO forecast. `wc-checkout-draft` is the
     * status the Quick Order "Save as Draft" button assigns; the bare
     * `checkout-draft` form is included so a NOT IN denylist matches whichever
     * form a given query/store surfaces.
     *
     * Public single source so denylist-style filters that live OUTSIDE this
     * class (the inline SQL in class-reports.php) can exclude drafts without
     * re-hardcoding the list — the class that already excludes drafts from
     * every projection owns the canonical spelling.
     *
     * @var string[]
     */
    public const DRAFT_STATUSES = ['wc-checkout-draft', 'checkout-draft'];

    /**
     * @var wpdb
     */
    private $wpdb;

    /**
     * @param wpdb $wpdb WordPress database abstraction.
     */
    public function __construct(wpdb $wpdb) {
        $this->wpdb = $wpdb;
    }

    /**
     * The statuses excluded from every order projection — public read of the
     * single source above, for callers that classify an order they already
     * hold (the K26 "orders on no slip" warning) instead of querying.
     *
     * @return string[]
     */
    public static function excluded_order_statuses(): array {
        return self::EXCLUDED_ORDER_STATUSES;
    }

    /**
     * Attach to each order row everything MealsDB_Order_Zone::slip_fields()
     * reads from the ORDER (directive K26: slips read the order):
     *
     *   shipping_first_name, shipping_last_name, shipping_address_1,
     *   shipping_zone_raw (shipping address_2), shipping_city,
     *   shipping_postcode, shipping_phone, billing_first_name,
     *   billing_last_name, billing_phone, payment_method (the WooCommerce
     *   GATEWAY id — a last resort only, see K26.1), and the
     *   MealsDB_Order_Zone::ORDER_META values under their row keys.
     *
     * Batched: TWO queries for the whole set, never one per order.
     *   1. wc_orders LEFT JOIN wc_order_addresses twice (shipping, billing).
     *      (address_type, order_id) is UNIQUE in HPOS, so these joins cannot
     *      multiply rows.
     *   2. One IN() read of wc_orders_meta for the ORDER_META keys. This is NOT a
     *      JOIN on purpose: (order_id, meta_key) is not unique, and a stray
     *      duplicate meta row would multiply the order — the same reason the
     *      selects below use a correlated subquery. First row (lowest id) wins.
     *
     * Every key is always present on every row ('' when the order has no
     * value), so a consumer never has to tell "absent" from "blank".
     *
     * @param array<int, array<string, mixed>> $orders Rows carrying order_id.
     * @return array<int, array<string, mixed>>
     */
    public function attach_slip_columns(array $orders): array {
        if (empty($orders)) {
            return $orders;
        }

        $address_keys = [
            'shipping_first_name', 'shipping_last_name', 'shipping_address_1',
            'shipping_zone_raw', 'shipping_city', 'shipping_postcode', 'shipping_phone',
            'billing_first_name', 'billing_last_name', 'billing_phone', 'payment_method',
        ];
        $meta_row_keys = [];
        foreach (MealsDB_Order_Zone::ORDER_META as $meta_key => [$row_key]) {
            $meta_row_keys[$meta_key] = $row_key;
        }

        $order_ids = array_values(array_unique(array_filter(array_map(static function ($o) {
            return (int) ($o['order_id'] ?? 0);
        }, $orders))));

        $columns = [];
        if (!empty($order_ids)) {
            $orders_table    = $this->orders_table();
            $addresses_table = $this->order_addresses_table();
            $meta_table      = $this->orders_meta_table();
            $placeholders    = implode(',', array_fill(0, count($order_ids), '%d'));

            $rows = $this->wpdb->get_results($this->wpdb->prepare(
                "SELECT
                    o.id              AS order_id,
                    o.payment_method  AS payment_method,
                    sa.first_name     AS shipping_first_name,
                    sa.last_name      AS shipping_last_name,
                    sa.address_1      AS shipping_address_1,
                    sa.address_2      AS shipping_zone_raw,
                    sa.city           AS shipping_city,
                    sa.postcode       AS shipping_postcode,
                    sa.phone          AS shipping_phone,
                    ba.first_name     AS billing_first_name,
                    ba.last_name      AS billing_last_name,
                    ba.phone          AS billing_phone
                 FROM {$orders_table} o
                 LEFT JOIN {$addresses_table} sa
                    ON sa.order_id = o.id AND sa.address_type = 'shipping'
                 LEFT JOIN {$addresses_table} ba
                    ON ba.order_id = o.id AND ba.address_type = 'billing'
                 WHERE o.id IN ({$placeholders})",
                $order_ids
            ), ARRAY_A);
            if (is_array($rows)) {
                foreach ($rows as $r) {
                    $oid = (int) ($r['order_id'] ?? 0);
                    if ($oid > 0 && !isset($columns[$oid])) {
                        $columns[$oid] = $r;
                    }
                }
            }

            $key_placeholders = implode(',', array_fill(0, count($meta_row_keys), '%s'));
            $meta_rows = $this->wpdb->get_results($this->wpdb->prepare(
                "SELECT order_id, meta_key, meta_value
                 FROM {$meta_table}
                 WHERE order_id IN ({$placeholders})
                    AND meta_key IN ({$key_placeholders})
                 ORDER BY id ASC",
                array_merge($order_ids, array_keys($meta_row_keys))
            ), ARRAY_A);
            if (is_array($meta_rows)) {
                foreach ($meta_rows as $r) {
                    $oid     = (int) ($r['order_id'] ?? 0);
                    $row_key = $meta_row_keys[(string) ($r['meta_key'] ?? '')] ?? null;
                    if ($oid > 0 && $row_key !== null && !isset($columns[$oid][$row_key])) {
                        $columns[$oid][$row_key] = (string) ($r['meta_value'] ?? '');
                    }
                }
            }
        }

        foreach ($orders as &$order) {
            $oid = (int) ($order['order_id'] ?? 0);
            foreach (array_merge($address_keys, array_values($meta_row_keys)) as $key) {
                $order[$key] = (string) ($columns[$oid][$key] ?? '');
            }
        }
        unset($order);

        return $orders;
    }

    /**
     * WP user ids owning a candidate order that carries a shipping address_2,
     * with those raw address_2 values (directive K26, slip client selection).
     *
     * A client whose ORDER was moved to another zone must be pulled into that
     * zone's run even though their profile says otherwise — the same job
     * get_user_ids_with_delivery_date_override() does for a moved date. The
     * caller normalises each value with MealsDB_Order_Zone::order_zone() and
     * decides which zones matter; this only narrows to orders that could be
     * on a slip in [$start_date, $end_date]:
     *
     *   - shop_order, status not excluded, with a customer;
     *   - created in [$created_from, $end_date] (the lookback window
     *     MealsDB_Delivery_Slip_Generator::get_orders_for_delivery_range()
     *     uses) OR carrying a _delivery_date inside the range.
     *
     * One query for the whole run, never one per client.
     *
     * @return array<int, string[]> wp_user_id => distinct raw shipping address_2 values.
     */
    public function get_shipping_zones_by_user(string $created_from, string $start_date, string $end_date): array {
        $orders_table    = $this->orders_table();
        $addresses_table = $this->order_addresses_table();
        $meta_table      = $this->orders_meta_table();

        $exclude_statuses    = self::EXCLUDED_ORDER_STATUSES;
        $status_placeholders = implode(',', array_fill(0, count($exclude_statuses), '%s'));
        $end_exclusive       = gmdate('Y-m-d', strtotime($end_date . ' +1 day UTC'));

        $sql = "
            SELECT DISTINCT o.customer_id, sa.address_2
            FROM {$orders_table} o
            INNER JOIN {$addresses_table} sa
                ON sa.order_id = o.id AND sa.address_type = 'shipping'
            WHERE o.type = 'shop_order'
                AND o.customer_id > 0
                AND o.status NOT IN ({$status_placeholders})
                AND sa.address_2 IS NOT NULL AND sa.address_2 <> ''
                AND (
                    (o.date_created_gmt >= %s AND o.date_created_gmt < %s)
                    OR EXISTS (
                        SELECT 1 FROM {$meta_table} dd
                        WHERE dd.order_id = o.id
                            AND dd.meta_key = '_delivery_date'
                            AND dd.meta_value >= %s AND dd.meta_value <= %s
                    )
                )
        ";
        $params = array_merge($exclude_statuses, [$created_from, $end_exclusive, $start_date, $end_date]);
        $rows   = $this->wpdb->get_results($this->wpdb->prepare($sql, $params), ARRAY_A);

        $map = [];
        if (is_array($rows)) {
            foreach ($rows as $r) {
                $uid = (int) ($r['customer_id'] ?? 0);
                $raw = (string) ($r['address_2'] ?? '');
                if ($uid > 0 && $raw !== '') {
                    $map[$uid][] = $raw;
                }
            }
        }
        return $map;
    }

    /**
     * Batch-fetch one HPOS order meta value for many orders.
     *
     * Used by the weekend-slip selection (FOLLOW-UP DIRECTIVE B ITEM 2) to read
     * each order's real wall-clock creation time (_mealsdb_wallclock_created),
     * since date_created_gmt carries the operator's Order Date, not the placement
     * time. One query, not an N+1.
     *
     * @param int[]  $order_ids
     * @param string $meta_key
     * @return array<int,string> order_id => meta_value (only orders that have it)
     */
    public function get_order_meta_map(array $order_ids, string $meta_key): array {
        $map = [];
        $order_ids = array_values(array_unique(array_filter(array_map('intval', $order_ids))));
        if (empty($order_ids) || $meta_key === '') {
            return $map;
        }
        $meta_table   = $this->orders_meta_table();
        $placeholders = implode(',', array_fill(0, count($order_ids), '%d'));
        $params       = array_merge([$meta_key], $order_ids);
        $rows = $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT order_id, meta_value FROM {$meta_table}
             WHERE meta_key = %s AND order_id IN ({$placeholders})",
            $params
        ), ARRAY_A);
        if (is_array($rows)) {
            foreach ($rows as $r) {
                $map[(int) $r['order_id']] = (string) $r['meta_value'];
            }
        }
        return $map;
    }

    /**
     * Fetch orders for the given WP user IDs within a date range.
     *
     * @param int[]    $wp_user_ids      WordPress user IDs.
     * @param string   $start_date       Start date (Y-m-d).
     * @param string   $end_date         End date (Y-m-d).
     * @param string[] $exclude_statuses Order statuses to exclude.
     *
     * @return array<int, array<string, mixed>>
     */
    public function get_orders_for_users(
        array $wp_user_ids,
        string $start_date,
        string $end_date,
        // BC-7: wc-failed / wc-refunded must never count — a refunded or failed
        // order was still printing delivery slips and inflating the PO meal
        // projection. wc-checkout-draft is the HPOS abandoned-checkout placeholder
        // and never represents a real order. wc-pending is excluded per the
        // operator's decision (an unpaid pending order is not cooked/delivered
        // until payment clears).
        array $exclude_statuses = self::EXCLUDED_ORDER_STATUSES
    ): array {
        $wp_user_ids = array_filter(array_map('intval', $wp_user_ids));
        if (empty($wp_user_ids)) {
            return [];
        }

        $orders_table = $this->orders_table();
        $meta_table   = $this->orders_meta_table();

        $user_placeholders   = implode(',', array_fill(0, count($wp_user_ids), '%d'));
        $status_placeholders = implode(',', array_fill(0, count($exclude_statuses), '%s'));

        // The LEFT JOIN to wc_orders_meta on a non-unique (order_id,
        // meta_key) is unsafe — multiple matching rows multiply the
        // result set and double-count orders. Pull the rate via a
        // correlated subquery that returns at most one value per order.
        $sql = "
            SELECT
                o.id              AS order_id,
                o.customer_id     AS wp_user_id,
                o.status,
                o.date_created_gmt,
                o.total_amount,
                o.tax_amount,
                (
                    SELECT m.meta_value
                    FROM {$meta_table} m
                    WHERE m.order_id = o.id AND m.meta_key = 'mealsdb_rate_id'
                    ORDER BY m.id ASC
                    LIMIT 1
                ) AS mealsdb_rate_id
            FROM {$orders_table} o
            WHERE o.customer_id IN ({$user_placeholders})
                AND o.date_created_gmt >= %s
                AND o.date_created_gmt < %s
                AND o.status NOT IN ({$status_placeholders})
                AND o.type = 'shop_order'
            ORDER BY o.date_created_gmt ASC
        ";

        // End date is inclusive (full day), so advance to the next day for
        // < comparison. Use gmdate() so the boundary doesn't drift across
        // DST transitions in the server-local timezone.
        $end_date_exclusive = gmdate('Y-m-d', strtotime($end_date . ' +1 day UTC'));

        $params = array_merge(
            $wp_user_ids,
            [$start_date, $end_date_exclusive],
            $exclude_statuses
        );

        $prepared = $this->wpdb->prepare($sql, $params);
        $rows     = $this->wpdb->get_results($prepared, ARRAY_A);

        return is_array($rows) ? $rows : [];
    }

    /**
     * BC-6: net quantity = ordered + refunded(signed), floored at 0. WC stores
     * refund line quantities as negative, so $refunded_signed is normally <= 0.
     * Exposed for the consumer-side clamp and for unit testing the semantics the
     * get_order_items SQL implements (GREATEST(0, ordered + SUM(refund _qty))).
     *
     * @param int $ordered          Original line quantity (>= 0).
     * @param int $refunded_signed  Sum of refund line _qty (<= 0 in practice).
     * @return int
     */
    public static function clamp_net_quantity(int $ordered, int $refunded_signed): int {
        return max(0, $ordered + $refunded_signed);
    }

    /**
     * Fetch line items for the given order IDs.
     *
     * @param int[] $order_ids WC order IDs.
     *
     * @return array<int, array<string, mixed>> Flat array of item rows.
     */
    public function get_order_items(array $order_ids): array {
        $order_ids = array_filter(array_map('intval', $order_ids));
        if (empty($order_ids)) {
            return [];
        }

        $items_table    = $this->order_items_table();
        $itemmeta_table = $this->order_itemmeta_table();

        $placeholders = implode(',', array_fill(0, count($order_ids), '%d'));

        $sql = "
            SELECT
                oi.order_item_id,
                oi.order_id,
                oi.order_item_name,
                product_meta.meta_value   AS wc_product_id,
                -- BC-6: NET quantity = ordered _qty plus the sum of any refund
                -- line items' _qty (which WC stores as NEGATIVE) correlated by
                -- _refunded_item_id, floored at 0. A non-refunded item adds 0,
                -- so unrefunded orders are unaffected.
                GREATEST(0, CAST(qty_meta.meta_value AS SIGNED) + COALESCE((
                    SELECT SUM(CAST(rq.meta_value AS SIGNED))
                    FROM {$itemmeta_table} rim
                    INNER JOIN {$itemmeta_table} rq
                        ON rq.order_item_id = rim.order_item_id
                        AND rq.meta_key = '_qty'
                    WHERE rim.meta_key = '_refunded_item_id'
                        AND rim.meta_value = oi.order_item_id
                ), 0)) AS quantity,
                subtotal_meta.meta_value  AS line_subtotal,
                tax_meta.meta_value       AS line_tax,
                total_meta.meta_value     AS line_total
            FROM {$items_table} oi
            INNER JOIN {$itemmeta_table} product_meta
                ON product_meta.order_item_id = oi.order_item_id
                AND product_meta.meta_key = '_product_id'
            INNER JOIN {$itemmeta_table} qty_meta
                ON qty_meta.order_item_id = oi.order_item_id
                AND qty_meta.meta_key = '_qty'
            INNER JOIN {$itemmeta_table} subtotal_meta
                ON subtotal_meta.order_item_id = oi.order_item_id
                AND subtotal_meta.meta_key = '_line_subtotal'
            LEFT JOIN {$itemmeta_table} tax_meta
                ON tax_meta.order_item_id = oi.order_item_id
                AND tax_meta.meta_key = '_line_tax'
            INNER JOIN {$itemmeta_table} total_meta
                ON total_meta.order_item_id = oi.order_item_id
                AND total_meta.meta_key = '_line_total'
            WHERE oi.order_id IN ({$placeholders})
                AND oi.order_item_type = 'line_item'
            ORDER BY oi.order_id, oi.order_item_id
        ";

        $prepared = $this->wpdb->prepare($sql, $order_ids);
        $rows     = $this->wpdb->get_results($prepared, ARRAY_A);

        return is_array($rows) ? $rows : [];
    }

    /**
     * Fetch orders with their line items attached.
     *
     * @param int[]    $wp_user_ids      WordPress user IDs.
     * @param string   $start_date       Start date (Y-m-d).
     * @param string   $end_date         End date (Y-m-d).
     * @param string[] $exclude_statuses Order statuses to exclude.
     *
     * @return array<int, array<string, mixed>> Orders with 'items' key.
     */
    public function get_orders_with_items_for_users(
        array $wp_user_ids,
        string $start_date,
        string $end_date,
        // BC-7: keep this default in lockstep with get_orders_for_users() — slips
        // and PO demand flow through here, so failed/refunded/checkout-draft/
        // pending must all be excluded.
        array $exclude_statuses = self::EXCLUDED_ORDER_STATUSES
    ): array {
        $orders = $this->get_orders_for_users($wp_user_ids, $start_date, $end_date, $exclude_statuses);
        if (empty($orders)) {
            return [];
        }

        $order_ids = array_column($orders, 'order_id');
        $items     = $this->get_order_items(array_map('intval', $order_ids));

        // Group items by order_id.
        $items_by_order = [];
        foreach ($items as $item) {
            $oid = (int) $item['order_id'];
            if (!isset($items_by_order[$oid])) {
                $items_by_order[$oid] = [];
            }
            $items_by_order[$oid][] = $item;
        }

        // Attach items to each order.
        foreach ($orders as &$order) {
            $oid = (int) $order['order_id'];
            $order['items'] = isset($items_by_order[$oid]) ? $items_by_order[$oid] : [];
        }
        unset($order);

        // K26: slips read the order — carry its name/address/phones/payment
        // method and MealsDB slip meta on every row (two batched queries).
        return $this->attach_slip_columns($orders);
    }

    /**
     * Fetch specific orders (with items) by WC order ID, in the ORDER GIVEN
     * (directive K25, frozen slip batches).
     *
     * This is a REPRINT loader, not a selection: there is deliberately NO
     * status filter and NO customer/date filter. A slip batch's membership is
     * frozen at generation, so re-downloading it must return exactly the
     * orders that were printed even if one was since cancelled, re-dated or
     * its client moved zone. Do NOT reuse this for anything that decides
     * WHICH orders belong on a slip — the live selection
     * (get_orders_with_items_for_users*) owns the status rules.
     *
     * Rows have the same shape as get_orders_for_users(). An ID that no
     * longer exists (hard-deleted order) is simply absent from the result;
     * the caller decides what that means.
     *
     * @param int[] $order_ids WC order IDs, in the sequence wanted back.
     * @return array<int, array<string, mixed>> Orders with 'items' key, in input order.
     */
    public function get_orders_with_items_by_ids(array $order_ids): array {
        $order_ids = array_values(array_unique(array_filter(array_map('intval', $order_ids))));
        if (empty($order_ids)) {
            return [];
        }

        $orders_table = $this->orders_table();
        $meta_table   = $this->orders_meta_table();
        $placeholders = implode(',', array_fill(0, count($order_ids), '%d'));

        // Same correlated-subquery discipline as get_orders_for_users(): a
        // JOIN on the non-unique (order_id, meta_key) could multiply rows.
        $sql = "
            SELECT
                o.id              AS order_id,
                o.customer_id     AS wp_user_id,
                o.status,
                o.date_created_gmt,
                o.total_amount,
                o.tax_amount,
                (
                    SELECT m.meta_value
                    FROM {$meta_table} m
                    WHERE m.order_id = o.id AND m.meta_key = 'mealsdb_rate_id'
                    ORDER BY m.id ASC
                    LIMIT 1
                ) AS mealsdb_rate_id
            FROM {$orders_table} o
            WHERE o.id IN ({$placeholders})
                AND o.type = 'shop_order'
        ";

        $rows = $this->wpdb->get_results($this->wpdb->prepare($sql, $order_ids), ARRAY_A);
        if (!is_array($rows) || empty($rows)) {
            return [];
        }

        $items_by_order = [];
        foreach ($this->get_order_items($order_ids) as $item) {
            $items_by_order[(int) $item['order_id']][] = $item;
        }

        $by_id = [];
        foreach ($rows as $row) {
            $oid = (int) $row['order_id'];
            $row['items'] = $items_by_order[$oid] ?? [];
            $by_id[$oid]  = $row;
        }

        // Sequence is the caller's, never the database's.
        $ordered = [];
        foreach ($order_ids as $oid) {
            if (isset($by_id[$oid])) {
                $ordered[] = $by_id[$oid];
            }
        }
        // K26: a frozen batch's MEMBERSHIP is fixed, its content is not — the
        // reprint prints the order's current name/address/zone like any slip.
        return $this->attach_slip_columns($ordered);
    }

    /**
     * Fetch orders (with items) whose operator-set _delivery_date meta
     * falls within [$start_date, $end_date] inclusive — the override
     * candidates for slip selection (delivery-date-override directive,
     * Section D rule 10).
     *
     * This is deliberately a SEPARATE query from the creation-window
     * fetch: an override can move delivery arbitrarily far from the
     * order's creation date, so no widening of the creation pre-filter
     * can be guaranteed to catch it. _delivery_date is written as
     * strict Y-m-d (MealsDB_Delivery_Date_Advisor::sanitize_ymd), so
     * lexical string comparison on meta_value is date-correct.
     *
     * Each row carries `delivery_date_override` (the meta value) so the
     * caller can select on it without a second lookup.
     *
     * @param int[]    $wp_user_ids      WordPress user IDs.
     * @param string   $start_date       Y-m-d range start (inclusive).
     * @param string   $end_date         Y-m-d range end (inclusive).
     * @param string[] $exclude_statuses Order statuses to exclude.
     *
     * @return array<int, array<string, mixed>> Orders with 'items' key.
     */
    public function get_orders_with_items_for_users_by_delivery_date(
        array $wp_user_ids,
        string $start_date,
        string $end_date,
        // Keep in lockstep with get_orders_with_items_for_users(): an
        // overridden order must obey the same status rules as any other
        // slip candidate.
        array $exclude_statuses = self::EXCLUDED_ORDER_STATUSES
    ): array {
        $wp_user_ids = array_filter(array_map('intval', $wp_user_ids));
        if (empty($wp_user_ids)) {
            return [];
        }

        $orders_table = $this->orders_table();
        $meta_table   = $this->orders_meta_table();

        $user_placeholders   = implode(',', array_fill(0, count($wp_user_ids), '%d'));
        $status_placeholders = implode(',', array_fill(0, count($exclude_statuses), '%s'));

        // Same correlated-subquery discipline as get_orders_for_users():
        // a JOIN on the non-unique (order_id, meta_key) would multiply
        // rows if a stray duplicate _delivery_date meta ever appeared.
        // HAVING filters on the alias (MySQL permits alias refs there).
        $sql = "
            SELECT
                o.id              AS order_id,
                o.customer_id     AS wp_user_id,
                o.status,
                o.date_created_gmt,
                o.total_amount,
                o.tax_amount,
                (
                    SELECT dd.meta_value
                    FROM {$meta_table} dd
                    WHERE dd.order_id = o.id AND dd.meta_key = '_delivery_date'
                    ORDER BY dd.id ASC
                    LIMIT 1
                ) AS delivery_date_override,
                (
                    SELECT m.meta_value
                    FROM {$meta_table} m
                    WHERE m.order_id = o.id AND m.meta_key = 'mealsdb_rate_id'
                    ORDER BY m.id ASC
                    LIMIT 1
                ) AS mealsdb_rate_id
            FROM {$orders_table} o
            WHERE o.customer_id IN ({$user_placeholders})
                AND o.status NOT IN ({$status_placeholders})
                AND o.type = 'shop_order'
            HAVING delivery_date_override >= %s AND delivery_date_override <= %s
            ORDER BY o.date_created_gmt ASC
        ";

        $params = array_merge(
            $wp_user_ids,
            $exclude_statuses,
            [$start_date, $end_date]
        );

        $prepared = $this->wpdb->prepare($sql, $params);
        $rows     = $this->wpdb->get_results($prepared, ARRAY_A);
        if (!is_array($rows) || empty($rows)) {
            return [];
        }

        $order_ids = array_column($rows, 'order_id');
        $items     = $this->get_order_items(array_map('intval', $order_ids));

        $items_by_order = [];
        foreach ($items as $item) {
            $oid = (int) $item['order_id'];
            $items_by_order[$oid][] = $item;
        }
        foreach ($rows as &$row) {
            $oid = (int) $row['order_id'];
            $row['items'] = isset($items_by_order[$oid]) ? $items_by_order[$oid] : [];
        }
        unset($row);

        // K26: same order-sourced slip columns as the creation-window fetch.
        return $this->attach_slip_columns($rows);
    }

    /**
     * Map order IDs to their _delivery_date override values (Y-m-d), for
     * the override-aware slip selection's "overridden OUT of range"
     * exclusion (Section D rule 9): a creation-window candidate carrying
     * an out-of-range override must leave its computed-occurrence slip.
     *
     * Only well-formed Y-m-d values are returned; anything else is
     * treated as "no override" (matching the selection rule).
     *
     * @param int[] $order_ids WC order IDs.
     * @return array<int, string> order_id => Y-m-d.
     */
    public function get_delivery_date_overrides(array $order_ids): array {
        $order_ids = array_filter(array_map('intval', $order_ids));
        if (empty($order_ids)) {
            return [];
        }

        $meta_table   = $this->orders_meta_table();
        $placeholders = implode(',', array_fill(0, count($order_ids), '%d'));

        // ORDER BY id ASC so a stray duplicate meta resolves to the first
        // row, matching the correlated-subquery LIMIT 1 above.
        $sql = "
            SELECT order_id, meta_value
            FROM {$meta_table}
            WHERE meta_key = '_delivery_date'
                AND order_id IN ({$placeholders})
            ORDER BY id ASC
        ";

        $prepared = $this->wpdb->prepare($sql, $order_ids);
        $rows     = $this->wpdb->get_results($prepared, ARRAY_A);

        $map = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                $oid = (int) ($row['order_id'] ?? 0);
                $val = (string) ($row['meta_value'] ?? '');
                if ($oid > 0 && !isset($map[$oid]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
                    $map[$oid] = $val;
                }
            }
        }

        return $map;
    }

    /**
     * WP user IDs owning at least one order overridden into
     * [$start_date, $end_date] — the client-inclusion feed for slip
     * client queries (Section D rule 11): a Saturday-overridden order's
     * owner matches no delivery_day weekday, so the client query must
     * pull them in by user ID instead.
     *
     * @param string $start_date Y-m-d range start (inclusive).
     * @param string $end_date   Y-m-d range end (inclusive).
     * @return int[] Distinct WP user IDs.
     */
    public function get_user_ids_with_delivery_date_override(string $start_date, string $end_date): array {
        $orders_table = $this->orders_table();
        $meta_table   = $this->orders_meta_table();

        // Same status exclusions as the order fetches: a cancelled order's
        // override must not conjure its owner onto a slip.
        $exclude_statuses = self::EXCLUDED_ORDER_STATUSES;
        $status_placeholders = implode(',', array_fill(0, count($exclude_statuses), '%s'));

        $sql = "
            SELECT DISTINCT o.customer_id
            FROM {$orders_table} o
            INNER JOIN {$meta_table} dd
                ON dd.order_id = o.id
                AND dd.meta_key = '_delivery_date'
            WHERE dd.meta_value >= %s AND dd.meta_value <= %s
                AND o.customer_id > 0
                AND o.status NOT IN ({$status_placeholders})
                AND o.type = 'shop_order'
        ";

        $params   = array_merge([$start_date, $end_date], $exclude_statuses);
        $prepared = $this->wpdb->prepare($sql, $params);
        $rows     = $this->wpdb->get_col($prepared);

        return is_array($rows) ? array_values(array_filter(array_map('intval', $rows))) : [];
    }

    /**
     * Candidate orders for the "orders on no slip" warning (directive K26
     * ITEM 5), across ALL customers: every non-excluded shop_order with a
     * customer that was created on or after $created_from, or whose
     * _delivery_date falls in [$override_start, $override_end].
     *
     * Rows have the get_orders_with_items_for_users() shape (items + the K26
     * slip columns) plus `delivery_date_override` (the raw _delivery_date
     * meta, '' when absent). A fixed number of queries for the whole set —
     * never one per order. This is a REPORTING read: it decides nothing about
     * slip membership.
     *
     * @return array<int, array<string, mixed>>
     */
    public function get_orders_with_items_for_slip_check(string $created_from, string $override_start, string $override_end): array {
        $orders_table = $this->orders_table();
        $meta_table   = $this->orders_meta_table();

        $exclude_statuses    = self::EXCLUDED_ORDER_STATUSES;
        $status_placeholders = implode(',', array_fill(0, count($exclude_statuses), '%s'));

        $sql = "
            SELECT
                o.id              AS order_id,
                o.customer_id     AS wp_user_id,
                o.status,
                o.date_created_gmt,
                o.total_amount,
                o.tax_amount,
                (
                    SELECT dd.meta_value
                    FROM {$meta_table} dd
                    WHERE dd.order_id = o.id AND dd.meta_key = '_delivery_date'
                    ORDER BY dd.id ASC
                    LIMIT 1
                ) AS delivery_date_override
            FROM {$orders_table} o
            WHERE o.type = 'shop_order'
                AND o.customer_id > 0
                AND o.status NOT IN ({$status_placeholders})
                AND (
                    o.date_created_gmt >= %s
                    OR EXISTS (
                        SELECT 1 FROM {$meta_table} d2
                        WHERE d2.order_id = o.id
                            AND d2.meta_key = '_delivery_date'
                            AND d2.meta_value >= %s AND d2.meta_value <= %s
                    )
                )
            ORDER BY o.date_created_gmt ASC
        ";
        $params = array_merge($exclude_statuses, [$created_from, $override_start, $override_end]);
        $rows   = $this->wpdb->get_results($this->wpdb->prepare($sql, $params), ARRAY_A);
        if (!is_array($rows) || empty($rows)) {
            return [];
        }

        $items_by_order = [];
        foreach ($this->get_order_items(array_map('intval', array_column($rows, 'order_id'))) as $item) {
            $items_by_order[(int) $item['order_id']][] = $item;
        }
        foreach ($rows as &$row) {
            $row['items']                  = $items_by_order[(int) $row['order_id']] ?? [];
            $row['delivery_date_override'] = (string) ($row['delivery_date_override'] ?? '');
        }
        unset($row);

        return $this->attach_slip_columns($rows);
    }

    /**
     * Look up product metadata from the external meals_products table.
     *
     * @param int[] $wc_product_ids WooCommerce product IDs.
     *
     * @return array<int, array<string, mixed>> Keyed by wc_product_id.
     */
    public function get_product_types_for_ids(array $wc_product_ids): array {
        $wc_product_ids = array_filter(array_map('intval', $wc_product_ids));
        if (empty($wc_product_ids)) {
            return [];
        }

        global $wpdb;

        $products_table = MealsDB_DB::get_table_name(MealsDB_Tables::PRODUCTS);
        $placeholders   = implode(',', array_fill(0, count($wc_product_ids), '%d'));

        $sql = $wpdb->prepare(
            "SELECT wc_product_id, product_type, taxable, case_size, unit_cost FROM `{$products_table}` WHERE wc_product_id IN ({$placeholders})",
            ...$wc_product_ids
        );

        $rows = $wpdb->get_results($sql, ARRAY_A);
        $products = [];

        if (is_array($rows)) {
            foreach ($rows as $row) {
                $pid = (int) $row['wc_product_id'];
                $products[$pid] = [
                    'wc_product_id' => $pid,
                    'product_type'  => (string) $row['product_type'],
                    'taxable'       => (int) $row['taxable'],
                    'case_size'     => (int) $row['case_size'],
                    'unit_cost'     => (float) $row['unit_cost'],
                ];
            }
        }

        return $products;
    }

    /**
     * Resolve the billing rate for an order.
     *
     * Looks up the rate from meals_client_rates. Falls back to the client's
     * default rate if the given rate_id is 0 or not found.
     *
     * @param int $rate_id   Rate ID from order meta (0 if unset).
     * @param int $client_id External meals_clients client_id.
     *
     * @return float
     */
    public function resolve_rate_for_order(int $rate_id, int $client_id, string $client_type = '', ?string $zone = null): float {
        global $wpdb;

        $rates_table = MealsDB_DB::get_table_name(MealsDB_Tables::CLIENT_RATES);

        // Try the explicit rate_id first.
        if ($rate_id > 0) {
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT rate FROM `{$rates_table}` WHERE rate_id = %d AND client_id = %d LIMIT 1",
                $rate_id,
                $client_id
            ), ARRAY_A);

            if (is_array($row) && isset($row['rate'])) {
                return (float) $row['rate'];
            }
        }

        // Fall back to the client's default rate.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT rate FROM `{$rates_table}` WHERE client_id = %d AND is_default = 1 LIMIT 1",
            $client_id
        ), ARRAY_A);

        if (is_array($row) && isset($row['rate'])) {
            return (float) $row['rate'];
        }

        // No per-client contracted rate -> fall back to the program rate by type/location.
        return $this->resolve_program_rate($client_type, $zone, $client_id);
    }

    /**
     * Program-wide rate fallback when a client has no contracted meals_client_rates row.
     * SDNB: urban/rural primary-main rate (existing is_rural_zone rule).
     * Veteran/Private: the per-main rate from MealsDB_Rate_Definitions. These prices are
     * BORN in Definitions (not WC). Equal today but on SEPARATE keys ('veteran_main' /
     * 'private_main') so either can change independently.
     * Never returns a silent 0 for a recognised type.
     */
    private function resolve_program_rate(string $client_type, ?string $zone, int $client_id): float {
        if (strtoupper(trim($client_type)) === 'SDNB' && ($zone === null || $zone === '')) {
            // Missing zone on an SDNB client defaults to urban — surface it, don't hide it.
            error_log('[MealsDB Rate] SDNB client ' . $client_id . ' has no delivery_area_zone; defaulting to URBAN rate.');
        }
        return self::program_fallback_rate($client_type, $zone);
    }

    /**
     * The program rate a client with NO default meals_client_rates row bills
     * at — the logic behind resolve_program_rate(), without its billing-time
     * log line. Public so the client editor (K24 ITEM 2) can show "currently
     * bills at" beside a blank Default rate field without a second copy of
     * this rule. Pure apart from the Definitions / constants reads.
     */
    public static function program_fallback_rate(string $client_type, ?string $zone): float {
        $type = strtoupper(trim($client_type));

        if ($type === 'SDNB') {
            $rural = MealsDB_Operational_Constants::is_rural_zone($zone);
            return MealsDB_Operational_Constants::get_sdnb_main_rate('primary', $rural);
        }

        // Veteran and Private have EQUAL main prices today but SEPARATE Definitions keys
        // ('veteran_main' / 'private_main') so either can change without affecting the other.
        // get() returns null only for an unknown key (a caller bug) — fall back to 0.00 then.
        if ($type === 'VETERAN') {
            $main_rate = MealsDB_Rate_Definitions::get('veteran_main');
            return $main_rate !== null ? (float) $main_rate : 0.00;
        }
        if ($type === 'PRIVATE') {
            $main_rate = MealsDB_Rate_Definitions::get('private_main');
            return $main_rate !== null ? (float) $main_rate : 0.00;
        }

        return 0.00;
    }

    /**
     * @return string Fully-prefixed wc_orders table name.
     */
    private function orders_table(): string {
        return $this->wpdb->prefix . 'wc_orders';
    }

    /**
     * @return string Fully-prefixed wc_orders_meta table name.
     */
    private function orders_meta_table(): string {
        return $this->wpdb->prefix . 'wc_orders_meta';
    }

    /** HPOS order addresses: one row per (order_id, address_type). */
    private function order_addresses_table(): string {
        return $this->wpdb->prefix . 'wc_order_addresses';
    }

    /**
     * Get total paid for a specific product by a specific user in a date range.
     *
     * Uses HPOS tables to sum line_subtotal for matching product/user/date combinations.
     *
     * @param int    $wp_user_id
     * @param int    $wc_product_id
     * @param string $start_date Y-m-d
     * @param string $end_date   Y-m-d
     * @return float
     */
    /**
     * Sum the total a user has paid for a specific fee category in a
     * date range, considering BOTH fee mechanisms used by the plugin:
     *
     *   Mechanism A (legacy): WC line items keyed to a specific
     *     product ID (5675 = Client Contribution, 4122 = Delivery Fee).
     *     This is what the Enzebra system produced.
     *   Mechanism B (Quick Order): WC_Order_Item_Fee rows whose name
     *     matches "Client Contribution" or "Delivery Fee".
     *
     * Reports that queried only one mechanism showed systematic gaps
     * after Quick Order entered production (CRIT-3 in the v1.0.346
     * audit). This helper unifies them so the comparison shadow-mode
     * trial only flags real discrepancies.
     *
     * Both mechanisms restrict to the same paid-status set as
     * get_total_paid_for_product.
     *
     * @param int    $wp_user_id
     * @param string $fee_kind 'contribution' or 'delivery_fee'
     * @param string $start_date Y-m-d
     * @param string $end_date   Y-m-d
     * @return float Total paid across both mechanisms.
     */
    public function get_total_fee_paid_for_user(int $wp_user_id, string $fee_kind, string $start_date, string $end_date): float {
        $fee_ids = MealsDB_Operational_Constants::default_fee_product_ids();
        if (class_exists('MealsDB_Invoice_Generator')
            && method_exists('MealsDB_Invoice_Generator', 'get_fee_product_ids')) {
            // Honor the operator-tunable override.
            $fee_ids = MealsDB_Invoice_Generator::get_fee_product_ids();
        }

        if ($fee_kind === 'contribution') {
            $product_id = (int) ($fee_ids['client_contribution'] ?? MealsDB_Operational_Constants::PRODUCT_ID_CLIENT_CONTRIBUTION);
            $fee_name   = 'client contribution';
        } else {
            $product_id = (int) ($fee_ids['delivery_fee'] ?? MealsDB_Operational_Constants::PRODUCT_ID_DELIVERY_FEE);
            $fee_name   = 'delivery fee';
        }

        // Mechanism A: line item with matching product_id.
        $mechanism_a = $this->get_total_paid_for_product(
            $wp_user_id,
            $product_id,
            $start_date,
            $end_date
        );

        // Mechanism B: WC_Order_Item_Fee with matching name.
        // Name comparison is case-insensitive to defend against
        // small typos in legacy data ("delivery fee" vs "Delivery Fee").
        $orders_table   = $this->orders_table();
        $items_table    = $this->order_items_table();
        $itemmeta_table = $this->order_itemmeta_table();

        $end_exclusive = gmdate('Y-m-d', strtotime($end_date . ' +1 day'));

        $sql = "
            SELECT COALESCE(SUM(CAST(total_meta.meta_value AS DECIMAL(20,6))), 0) AS total_paid
            FROM {$orders_table} o
            INNER JOIN {$items_table} oi
                ON oi.order_id = o.id
                AND oi.order_item_type = 'fee'
                AND LOWER(oi.order_item_name) = %s
            INNER JOIN {$itemmeta_table} total_meta
                ON total_meta.order_item_id = oi.order_item_id
                AND total_meta.meta_key = '_line_total'
            WHERE o.customer_id = %d
                AND o.type = 'shop_order'
                AND o.status IN ('wc-processing', 'wc-completed', 'wc-paid',
                                 'processing', 'completed', 'paid')
                AND o.date_created_gmt >= %s
                AND o.date_created_gmt < %s
        ";

        $mechanism_b = (float) $this->wpdb->get_var($this->wpdb->prepare(
            $sql,
            $fee_name,
            $wp_user_id,
            $start_date,
            $end_exclusive
        ));

        return $mechanism_a + $mechanism_b;
    }

    public function get_total_paid_for_product(int $wp_user_id, int $wc_product_id, string $start_date, string $end_date): float {
        $orders_table   = $this->orders_table();
        $items_table    = $this->order_items_table();
        $itemmeta_table = $this->order_itemmeta_table();

        $end_exclusive = gmdate('Y-m-d', strtotime($end_date . ' +1 day'));

        $sql = "
            SELECT COALESCE(SUM(CAST(subtotal_meta.meta_value AS DECIMAL(20,6))), 0) AS total_paid
            FROM {$orders_table} o
            INNER JOIN {$items_table} oi ON oi.order_id = o.id
            INNER JOIN {$itemmeta_table} product_meta
                ON product_meta.order_item_id = oi.order_item_id
                AND product_meta.meta_key = '_product_id'
            INNER JOIN {$itemmeta_table} subtotal_meta
                ON subtotal_meta.order_item_id = oi.order_item_id
                AND subtotal_meta.meta_key = '_line_subtotal'
            WHERE o.customer_id = %d
                AND o.type = 'shop_order'
                -- Restrict to actually-paid statuses. Including pending /
                -- on-hold previously over-counted total-paid, which
                -- propagated into invoice and reconciliation math.
                AND o.status IN ('wc-processing', 'wc-completed', 'wc-paid',
                                 'processing', 'completed', 'paid')
                AND o.date_created_gmt >= %s
                AND o.date_created_gmt < %s
                AND CAST(product_meta.meta_value AS UNSIGNED) = %d
        ";

        $result = $this->wpdb->get_var($this->wpdb->prepare(
            $sql,
            $wp_user_id,
            $start_date,
            $end_exclusive,
            $wc_product_id
        ));

        return (float) ($result ?? 0);
    }

    /**
     * Count orders for a specific user in a date range.
     *
     * @param int    $wp_user_id
     * @param string $start_date Y-m-d
     * @param string $end_date   Y-m-d
     * @return int
     */
    public function get_order_count_for_user(int $wp_user_id, string $start_date, string $end_date): int {
        $orders_table = $this->orders_table();

        $end_exclusive = gmdate('Y-m-d', strtotime($end_date . ' +1 day'));

        $sql = "
            SELECT COUNT(*) FROM {$orders_table}
            WHERE customer_id = %d
                AND type = 'shop_order'
                -- Match the paid-status set used elsewhere; pending /
                -- on-hold are not paid orders for billing purposes.
                AND status IN ('wc-processing', 'wc-completed', 'wc-paid',
                               'processing', 'completed', 'paid')
                AND date_created_gmt >= %s
                AND date_created_gmt < %s
        ";

        $result = $this->wpdb->get_var($this->wpdb->prepare(
            $sql,
            $wp_user_id,
            $start_date,
            $end_exclusive
        ));

        return (int) ($result ?? 0);
    }

    /**
     * @return string Fully-prefixed wc_order_items table name.
     */
    private function order_items_table(): string {
        return $this->wpdb->prefix . 'woocommerce_order_items';
    }

    /**
     * @return string Fully-prefixed woocommerce_order_itemmeta table name.
     */
    private function order_itemmeta_table(): string {
        return $this->wpdb->prefix . 'woocommerce_order_itemmeta';
    }
}
