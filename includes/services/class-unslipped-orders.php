<?php
/**
 * MealsDB_Unslipped_Orders — finds orders that will land on NO slip
 * (directive K26 ITEM 5).
 *
 * An order that should be delivered (live status, a deliverable item, an
 * active client) can still fall through every slip run: its zone has no
 * delivery day, no delivery date can be worked out, or its date is on a
 * weekday its zone does not deliver. So can an order whose customer has NO
 * MealsDB client record at all (a new customer who registered at checkout and
 * was never added — order 31980, Dec 12): every slip loader skips an order
 * with no client. Before K26 that was silent — orders
 * 31570 and 31369 were simply on no MealsDB slip. This class feeds the two
 * warnings: the "Orders not on any slip" panel on the Packing Slips page and
 * the red notice on the order-edit screen.
 *
 * The DECISION is MealsDB_Order_Zone::unslipped_reason() (pure). This class
 * only loads what it needs — in a fixed number of queries, never one per
 * order — and applies the panel's date window. It is read-only.
 *
 * @package MealsDB
 */

defined('ABSPATH') || exit;

class MealsDB_Unslipped_Orders {

    /** Panel window: delivery date from this many days ago … */
    public const DAYS_BACK = 7;
    /** … to this many days ahead (site time). */
    public const DAYS_AHEAD = 14;
    /** An order with NO date is listed while it is at most this old. */
    public const UNDATED_DAYS = 14;

    /**
     * Unslipped orders for the panel: resolved delivery date between
     * DAYS_BACK days ago and DAYS_AHEAD days ahead (site time), or no date
     * and created in the last UNDATED_DAYS days.
     *
     * @param string|null $today Y-m-d "today" override for tests; default site today.
     * @return array<int, array{order_id:int, client_name:string, zone:string, delivery_date:string, reason:string}>
     */
    public static function find(?string $today = null): array {
        try {
            global $wpdb;
            if (!isset($wpdb) || !is_object($wpdb)) {
                return [];
            }
            if ($today === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $today)) {
                $today = function_exists('current_time') ? (string) current_time('Y-m-d') : gmdate('Y-m-d');
            }
            $shift = static function (string $ymd, int $days): string {
                return gmdate('Y-m-d', strtotime($ymd . ' ' . ($days >= 0 ? '+' : '') . $days . ' days UTC'));
            };
            $from         = $shift($today, -self::DAYS_BACK);
            $to           = $shift($today, self::DAYS_AHEAD);
            $undated_from = $shift($today, -self::UNDATED_DAYS);
            // A computed date is at most 13 days after creation (following-week
            // rule, Sunday worst case), so an order whose computed date is still
            // inside the window was created no earlier than $from - 13 days.
            $created_from = $shift($from, -14);

            $query  = new MealsDB_WC_Order_Query($wpdb);
            $orders = $query->get_orders_with_items_for_slip_check($created_from, $from, $to);
            if (empty($orders)) {
                return [];
            }

            $uids = [];
            foreach ($orders as $order) {
                $uid = (int) ($order['wp_user_id'] ?? 0);
                if ($uid > 0) {
                    $uids[$uid] = $uid;
                }
            }
            $clients = self::active_clients_for_users(array_values($uids));
            // Users with an INACTIVE record only: not "no record", not listed.
            $has_record = self::users_with_any_client(array_values(array_diff_key($uids, $clients)));

            $excluded        = MealsDB_WC_Order_Query::excluded_order_statuses();
            $non_deliverable = MealsDB_Delivery_Slip_Generator::non_deliverable_product_id_set();

            $out = [];
            foreach ($orders as $order) {
                $uid      = (int) ($order['wp_user_id'] ?? 0);
                $client   = $clients[$uid] ?? null;
                $override = (string) ($order['delivery_date_override'] ?? '');
                if ($client !== null) {
                    $reason = MealsDB_Order_Zone::unslipped_reason($order, $client, $override, $excluded, $non_deliverable);
                } elseif (isset($has_record[$uid])) {
                    continue;
                } else {
                    // No client record: the order's own zone and date are all
                    // there is, so it is read against an empty profile.
                    $client = [];
                    $reason = MealsDB_Order_Zone::no_client_reason($order, $excluded, $non_deliverable);
                }
                if ($reason === null) {
                    continue;
                }

                $date = MealsDB_Order_Zone::resolved_delivery_date($order, $client, $override);
                if ($date !== null) {
                    if ($date < $from || $date > $to) {
                        continue;
                    }
                } elseif (substr((string) ($order['date_created_gmt'] ?? ''), 0, 10) < $undated_from) {
                    continue;
                }

                $fields = MealsDB_Order_Zone::slip_fields($order, $client, []);
                $out[]  = [
                    'order_id'      => (int) $order['order_id'],
                    'client_name'   => (string) $fields['client_name'],
                    'zone'          => (string) $fields['zone'],
                    'delivery_date' => (string) ($date ?? ''),
                    'reason'        => $reason,
                ];
            }

            usort($out, static function ($a, $b) {
                // Dated first, soonest first; undated last; stable by order id.
                return [$a['delivery_date'] === '' ? 1 : 0, $a['delivery_date'], $a['order_id']]
                    <=> [$b['delivery_date'] === '' ? 1 : 0, $b['delivery_date'], $b['order_id']];
            });
            return $out;
        } catch (\Throwable $e) {
            // A warning panel must never take the Packing Slips page down
            // (Pattern 7) — but an empty panel would read as "nothing is
            // wrong", so surface the failure as a degraded event.
            MealsDB_Logger::error('[MealsDB Unslipped Orders] lookup failed: ' . $e->getMessage());
            if (class_exists('MealsDB_Event_Log')) {
                MealsDB_Event_Log::record([
                    'severity'  => 'error',
                    'category'  => 'slip_batch',
                    'subsystem' => 'unslipped_orders',
                    'event'     => 'unslipped.lookup_failed',
                    'outcome'   => 'degraded',
                    'message'   => $e->getMessage(),
                ]);
            }
            return [];
        }
    }

    /**
     * The unslipped reason for ONE order object (order-edit screen), or null
     * when the order is on a slip / is not a delivery order.
     *
     * With no active client, the order is still flagged when its customer has
     * no client record at all (one extra query, single order).
     *
     * @param object                    $wc_order WC_Order.
     * @param array<string, mixed>|null $client   The customer's active client row, or null.
     */
    public static function reason_for_order($wc_order, ?array $client): ?string {
        if (!is_object($wc_order)) {
            return null;
        }
        if ($client === null) {
            $uid = method_exists($wc_order, 'get_customer_id') ? (int) $wc_order->get_customer_id() : 0;
            if ($uid <= 0 || !empty(self::users_with_any_client([$uid]))) {
                return null;
            }
            return MealsDB_Order_Zone::no_client_reason(
                self::order_row_from_wc_order($wc_order),
                MealsDB_WC_Order_Query::excluded_order_statuses(),
                MealsDB_Delivery_Slip_Generator::non_deliverable_product_id_set()
            );
        }
        return MealsDB_Order_Zone::unslipped_reason(
            self::order_row_from_wc_order($wc_order),
            $client,
            method_exists($wc_order, 'get_meta') ? (string) $wc_order->get_meta('_delivery_date', true) : '',
            MealsDB_WC_Order_Query::excluded_order_statuses(),
            MealsDB_Delivery_Slip_Generator::non_deliverable_product_id_set()
        );
    }

    /**
     * The order-row shape MealsDB_Order_Zone reads, built from a WC_Order —
     * same keys the batched order query produces, so the order-edit notice
     * and the panel classify an order identically.
     *
     * @param object $wc_order WC_Order.
     * @return array<string, mixed>
     */
    public static function order_row_from_wc_order($wc_order): array {
        $status = method_exists($wc_order, 'get_status') ? (string) $wc_order->get_status() : '';
        if ($status !== '' && strpos($status, 'wc-') !== 0) {
            $status = 'wc-' . $status; // HPOS stores the prefixed form
        }

        $created = '';
        if (method_exists($wc_order, 'get_date_created')) {
            $dt = $wc_order->get_date_created();
            if (is_object($dt) && method_exists($dt, 'getTimestamp')) {
                $created = gmdate('Y-m-d H:i:s', (int) $dt->getTimestamp());
            }
        }

        $items = [];
        if (method_exists($wc_order, 'get_items')) {
            foreach ((array) $wc_order->get_items() as $item) {
                if (!is_object($item) || !method_exists($item, 'get_product_id')) {
                    continue;
                }
                $items[] = [
                    'wc_product_id' => (int) $item->get_product_id(),
                    'quantity'      => method_exists($item, 'get_quantity') ? (int) $item->get_quantity() : 0,
                    'line_total'    => method_exists($item, 'get_total') ? (string) $item->get_total() : '',
                ];
            }
        }

        return [
            'order_id'          => method_exists($wc_order, 'get_id') ? (int) $wc_order->get_id() : 0,
            'wp_user_id'        => method_exists($wc_order, 'get_customer_id') ? (int) $wc_order->get_customer_id() : 0,
            'status'            => $status,
            'date_created_gmt'  => $created,
            'shipping_zone_raw' => method_exists($wc_order, 'get_shipping_address_2') ? (string) $wc_order->get_shipping_address_2() : '',
            'items'             => $items,
        ];
    }

    /**
     * The ACTIVE client row for a WP user, with the columns the order-edit
     * screen needs: the zone/day inputs and the profile values shown as
     * placeholders in the "Delivery details (Meals DB)" box. LIMIT 1 is the
     * same dual-program compromise MealsDB_Delivery_Date_Advisor::
     * expected_day_for_wp_user() makes (MAJ-1) — acceptable for advisory UI.
     *
     * @return array<string, mixed>|null
     */
    public static function active_client_for_user(int $wp_user_id): ?array {
        if ($wp_user_id <= 0) {
            return null;
        }
        $rows = self::active_clients_for_users([$wp_user_id]);
        return $rows[$wp_user_id] ?? null;
    }

    /**
     * Active client rows for many WP users, keyed by wp_user_id — ONE query.
     * meals_clients.wp_user_id is not unique (MAJ-1); the highest client_id
     * wins, as in the slip client loaders.
     *
     * @param int[] $wp_user_ids
     * @return array<int, array<string, mixed>>
     */
    private static function active_clients_for_users(array $wp_user_ids): array {
        global $wpdb;
        $wp_user_ids = array_values(array_unique(array_filter(array_map('intval', $wp_user_ids))));
        if (empty($wp_user_ids) || !isset($wpdb) || !is_object($wpdb)) {
            return [];
        }

        $table        = MealsDB_DB::get_table_name(MealsDB_Tables::CLIENTS);
        $placeholders = implode(',', array_fill(0, count($wp_user_ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT client_id, wp_user_id, active, first_name, last_name,
                    delivery_area_name, delivery_day, delivery_initials, client_type, payment_method,
                    alternate_contact_name, alternate_contact_phone_1, alternate_contact_phone_2
             FROM `{$table}`
             WHERE active = 1 AND wp_user_id IN ({$placeholders})
             ORDER BY client_id ASC",
            ...$wp_user_ids
        ), ARRAY_A);
        if (!is_array($rows)) {
            return [];
        }

        $clients = [];
        foreach ($rows as $row) {
            // Plaintext on modern installs; legacy rows may still be ciphertext.
            foreach (['first_name', 'last_name'] as $col) {
                if (!empty($row[$col])) {
                    $row[$col] = MealsDB_Encryption::safe_decrypt($row[$col]);
                }
            }
            $clients[(int) $row['wp_user_id']] = $row;
        }
        return $clients;
    }

    /**
     * Which of these WP users have ANY client row, active or not — ONE query.
     * Used to tell "no record" (listed) from "inactive record" (not listed).
     *
     * @param int[] $wp_user_ids
     * @return array<int, true> keyed by wp_user_id
     */
    private static function users_with_any_client(array $wp_user_ids): array {
        global $wpdb;
        $wp_user_ids = array_values(array_unique(array_filter(array_map('intval', $wp_user_ids))));
        if (empty($wp_user_ids) || !isset($wpdb) || !is_object($wpdb)) {
            return [];
        }

        $table        = MealsDB_DB::get_table_name(MealsDB_Tables::CLIENTS);
        $placeholders = implode(',', array_fill(0, count($wp_user_ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT wp_user_id
             FROM `{$table}`
             WHERE wp_user_id IN ({$placeholders})",
            ...$wp_user_ids
        ), ARRAY_A);
        if (!is_array($rows)) {
            // Fail toward NOT listing: a lookup failure must not flood the
            // panel with every inactive client's orders.
            return array_fill_keys($wp_user_ids, true);
        }

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['wp_user_id']] = true;
        }
        return $out;
    }
}
