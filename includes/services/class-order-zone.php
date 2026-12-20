<?php
/**
 * MealsDB_Order_Zone — the single "slips read the order" resolver
 * (directive K26).
 *
 * RULE: a slip takes everything from the ORDER. The order is filled from the
 * client's profile when it is created. A long-term change is made on the
 * profile and flows into new orders; a short-term change is made on one order
 * and affects only that order. The profile is consulted here ONLY as a
 * fallback when the order has no value for a field (orders created before K26,
 * and orders from paths that do not fill it — WooCommerce "Add order", the
 * Enzebra clone).
 *
 * Why this exists: the operator corrects zone and date on individual orders.
 * Order 31570 (client Zone 1 / Wednesday, order set to Zone 6 / Fri Dec 11) and
 * order 31369 (client Zone 6, order set to Zone 3 / Thu Dec 3) each fell off
 * BOTH zone runs — the profile zone's run rejected the date, the order zone's
 * run never looked at the client — and were on no MealsDB slip at all.
 *
 * There is exactly ONE implementation of each rule below. Slip selection,
 * slip contents, the online-order default, the order-edit advisory and the
 * "orders on no slip" warning all go through this class; do not re-derive an
 * order's zone, day or printed field anywhere else.
 *
 * Pure: no database access. The only outside reads are the zone schedule
 * option (through MealsDB_Zone_Day) and, when the caller does not pass them,
 * the configured fee product ids.
 *
 * @package MealsDB
 */

defined('ABSPATH') || exit;

class MealsDB_Order_Zone {

    /**
     * The MealsDB-only slip fields an order carries as meta:
     * order meta key => [order-row key, client column].
     *
     * The order-row key is what MealsDB_WC_Order_Query::attach_slip_columns()
     * puts on each order row. Native WooCommerce fields (name, address,
     * phones) are not listed — the creating path writes those to the order's
     * own columns.
     *
     * Payment method IS listed (directive K26.1). WooCommerce's own
     * payment_method column holds a GATEWAY id ('cod', 'cheque', or blank),
     * not how the client pays; K26 preferred it and a cash client's order
     * carrying 'cod' was told to collect the delivery fee only. How the
     * client pays is meals_clients.payment_method ('cash', 'e-transfer', …),
     * so it is stamped and edited per order like the initials.
     */
    public const ORDER_META = [
        '_mealsdb_delivery_initials'   => ['mealsdb_delivery_initials',   'delivery_initials'],
        '_mealsdb_alt_contact_name'    => ['mealsdb_alt_contact_name',    'alternate_contact_name'],
        '_mealsdb_alt_contact_phone_1' => ['mealsdb_alt_contact_phone_1', 'alternate_contact_phone_1'],
        '_mealsdb_alt_contact_phone_2' => ['mealsdb_alt_contact_phone_2', 'alternate_contact_phone_2'],
        '_mealsdb_client_type'         => ['mealsdb_client_type',         'client_type'],
        '_mealsdb_payment_method'      => ['mealsdb_payment_method',      'payment_method'],
    ];

    /** meals_clients.client_type ENUM values (MealsDB_Schema). */
    public const CLIENT_TYPES = ['Private', 'SDNB', 'Veteran'];

    // ----------------------------------------------------------------- //
    //  Zone and day
    // ----------------------------------------------------------------- //

    /**
     * The zone written on the ORDER: its shipping address_2, when that is a
     * zone ("Zone 6", " zone 6 ", "ZONE  6"), normalised to "Zone N". Null for
     * anything else — blank, "Apt 4", "Zone", "Zone 6B". Deliberately strict:
     * address_2 is a free-text address line, and only an exact "zone <digits>"
     * may re-route an order.
     */
    public static function order_zone(?string $shipping_address_2): ?string {
        if ($shipping_address_2 === null) {
            return null;
        }
        if (!preg_match('/^zone\s+(\d+)$/i', trim($shipping_address_2), $m)) {
            return null;
        }
        return 'Zone ' . $m[1];
    }

    /**
     * The zone an order is delivered in: the order's own zone, else the
     * client's delivery_area_name ('' when neither exists).
     *
     * @param array<string, mixed> $client Row with delivery_area_name.
     */
    public static function effective_zone(?string $shipping_address_2, array $client): string {
        $order_zone = self::order_zone($shipping_address_2);
        if ($order_zone !== null) {
            return $order_zone;
        }
        return trim((string) ($client['delivery_area_name'] ?? ''));
    }

    /**
     * The weekday (lowercase) used to COMPUTE a delivery date for an order
     * with no _delivery_date, or null when there is none.
     *
     *   - Order zone absent or equal to the client's zone: the client's day,
     *     with today's precedence (MealsDB_Zone_Day::delivery_day_for_client —
     *     stored delivery_day first, then the zone schedule).
     *   - Order zone differs from the client's zone: that zone's SCHEDULED
     *     day. The client's stored day belongs to a different zone and must
     *     not be used. Null if the zone is unscheduled — the order then has no
     *     computed date.
     *
     * @param array<string, mixed> $client Row with delivery_area_name and delivery_day.
     */
    public static function effective_day(?string $shipping_address_2, array $client): ?string {
        $effective = self::effective_zone($shipping_address_2, $client);
        if (self::same_zone($effective, (string) ($client['delivery_area_name'] ?? ''))) {
            return MealsDB_Zone_Day::delivery_day_for_client($client);
        }
        $day = MealsDB_Zone_Day::day_for_zone($effective);
        return ($day !== null && $day !== '') ? $day : null;
    }

    /** Zone names compare case-insensitively, ignoring surrounding space. */
    public static function same_zone(string $a, string $b): bool {
        return strtolower(trim($a)) === strtolower(trim($b));
    }

    /**
     * Is $zone one of $zone_names (case-insensitive)?
     *
     * @param string[] $zone_names
     */
    public static function zone_in(string $zone, array $zone_names): bool {
        foreach ($zone_names as $name) {
            if (self::same_zone($zone, (string) $name)) {
                return true;
            }
        }
        return false;
    }

    // ----------------------------------------------------------------- //
    //  Printed fields
    // ----------------------------------------------------------------- //

    /**
     * Every field a slip prints, resolved from the ORDER with the client
     * profile as the fallback for a blank order value.
     *
     * | Field              | From the order                          | Fallback                         |
     * |--------------------|-----------------------------------------|----------------------------------|
     * | zone               | effective zone                          | client delivery_area_name        |
     * | street/city/postal | shipping address_1/city/postcode, as ONE | client delivery_* as one unit    |
     * |                    | unit when shipping address_1 is set     | (never mixed)                    |
     * | client_name        | shipping first + last                   | billing first + last, then client |
     * | phone              | billing phone                           | client_phone_1                   |
     * | phone_secondary    | shipping phone                          | client_phone_2                   |
     * | payment_method     | meta _mealsdb_payment_method            | client payment_method, then the  |
     * |                    |                                         | WC gateway id as the last resort |
     * | delivery_fee       | the order's delivery-fee line total     | client delivery_fee, ONLY when   |
     * |                    |                                         | the order has no such line       |
     * | client_contribution| the order's contribution line total     | client client_contribution, only |
     * |                    | (collected only when the line exists)   | when the line has no amount      |
     * | initials           | meta _mealsdb_delivery_initials         | client delivery_initials         |
     * | alt contact ×3     | meta _mealsdb_alt_contact_*             | client alternate_contact_*       |
     * | client_type        | meta _mealsdb_client_type               | client client_type               |
     *
     * $order_row is a row from MealsDB_WC_Order_Query (which attaches the
     * shipping/billing/meta columns in one batched fetch) with its 'items'.
     * A row that carries none of those keys — a pre-K26 caller, a test
     * fixture — resolves every field from the client: the pre-K26 output.
     *
     * $client is THIS order's client row. Callers key clients by the order's
     * own customer, so one client's profile can never fill another's order.
     *
     * @param array<string, mixed>                                    $order_row
     * @param array<string, mixed>                                    $client
     * @param array{client_contribution?: int, delivery_fee?: int}|null $fee_product_ids
     *        The configured fee product ids; null resolves them here.
     * @return array<string, mixed>
     */
    public static function slip_fields(array $order_row, array $client, ?array $fee_product_ids = null): array {
        $o = static function (string $key) use ($order_row): string {
            return trim((string) ($order_row[$key] ?? ''));
        };
        $c = static function (string $key) use ($client): string {
            return (string) ($client[$key] ?? '');
        };
        $pick = static function (string $order_value, string $client_value): string {
            return $order_value !== '' ? $order_value : $client_value;
        };

        // Address: all three parts from ONE source. Mixing an order street
        // with a profile city sends a driver to an address that does not exist.
        if ($o('shipping_address_1') !== '') {
            $street = $o('shipping_address_1');
            $city   = $o('shipping_city');
            $postal = $o('shipping_postcode');
        } else {
            $street = $c('delivery_street_name');
            $city   = $c('delivery_city');
            $postal = $c('delivery_postal_code');
        }

        $name = trim($o('shipping_first_name') . ' ' . $o('shipping_last_name'));
        if ($name === '') {
            $name = trim($o('billing_first_name') . ' ' . $o('billing_last_name'));
        }
        if ($name === '') {
            $name = trim($c('first_name') . ' ' . $c('last_name'));
        }

        if ($fee_product_ids === null) {
            $fee_product_ids = self::fee_product_ids();
        }
        $fee_line     = self::line_total($order_row, (int) ($fee_product_ids['delivery_fee'] ?? 0));
        $contrib_line = self::line_total($order_row, (int) ($fee_product_ids['client_contribution'] ?? 0));

        // Delivery fee: the order's line wins even at $0.00 (a waived fee on
        // this order must not be collected). No line at all -> the profile.
        // A line with no numeric total cannot come out of the order query
        // (it INNER JOINs _line_total); if one ever does, the profile fee is
        // the safer answer than silently collecting nothing.
        $delivery_fee = $fee_line['present'] && $fee_line['amount'] !== null
            ? $fee_line['amount']
            : (float) ($client['delivery_fee'] ?? 0);

        // Contribution: WHETHER it is collected is keyed on the line being on
        // this order (U06-slips-3, unchanged). The amount is the line's; the
        // profile amount stands in only for a line that carries no amount.
        $contribution = $contrib_line['present'] && $contrib_line['amount'] !== null
            ? $contrib_line['amount']
            : (float) ($client['client_contribution'] ?? 0);

        // Payment method (K26.1): the order's stamped MealsDB value, then the
        // profile, and only when BOTH are blank the WooCommerce gateway id —
        // the pre-K26 last resort for a client with no profile value. The
        // gateway must never outrank either: it is 'cod' / 'cheque' / blank,
        // and MealsDB_Collection_Calculator::for_private() collects the order
        // total only for 'cash'.
        $payment_method = $pick(
            $pick($o('mealsdb_payment_method'), trim($c('payment_method'))),
            $o('payment_method')
        );

        return [
            'zone'                      => self::effective_zone($order_row['shipping_zone_raw'] ?? null, $client),
            'street'                    => $street,
            'city'                      => $city,
            'postal'                    => $postal,
            'client_name'               => $name,
            'phone'                     => $pick($o('billing_phone'), $c('client_phone_1')),
            'phone_secondary'           => $pick($o('shipping_phone'), $c('client_phone_2')),
            'payment_method'            => $payment_method,
            'delivery_fee'              => $delivery_fee,
            'client_contribution'       => $contribution,
            'contribution_line_present' => $contrib_line['present'],
            'initials'                  => $pick($o('mealsdb_delivery_initials'), $c('delivery_initials')),
            'alt_contact_name'          => $pick($o('mealsdb_alt_contact_name'), $c('alternate_contact_name')),
            'alt_contact_phone_1'       => $pick($o('mealsdb_alt_contact_phone_1'), $c('alternate_contact_phone_1')),
            'alt_contact_phone_2'       => $pick($o('mealsdb_alt_contact_phone_2'), $c('alternate_contact_phone_2')),
            'client_type'               => $pick($o('mealsdb_client_type'), $c('client_type')),
        ];
    }

    /**
     * Sum of the order's line totals for one product.
     *
     * 'present' is true when the order has at least one such line. 'amount'
     * is null when no such line carries a numeric total (so "a line with no
     * amount" is distinguishable from "a $0.00 line").
     *
     * @param array<string, mixed> $order_row
     * @return array{present: bool, amount: ?float}
     */
    private static function line_total(array $order_row, int $product_id): array {
        $present = false;
        $cents   = null;
        if ($product_id > 0) {
            foreach ((array) ($order_row['items'] ?? []) as $item) {
                if (!is_array($item) || (int) ($item['wc_product_id'] ?? 0) !== $product_id) {
                    continue;
                }
                $present = true;
                $raw     = $item['line_total'] ?? null;
                if ($raw !== null && $raw !== '' && is_numeric($raw)) {
                    $cents = (int) $cents + MealsDB_Money::to_cents((float) $raw);
                }
            }
        }
        return ['present' => $present, 'amount' => $cents === null ? null : $cents / 100.0];
    }

    /** @return array{client_contribution: int, delivery_fee: int} */
    private static function fee_product_ids(): array {
        if (class_exists('MealsDB_Invoice_Generator')
            && method_exists('MealsDB_Invoice_Generator', 'get_fee_product_ids')) {
            $ids = MealsDB_Invoice_Generator::get_fee_product_ids();
        } else {
            $ids = MealsDB_Operational_Constants::default_fee_product_ids();
        }
        return [
            'client_contribution' => (int) ($ids['client_contribution'] ?? 0),
            'delivery_fee'        => (int) ($ids['delivery_fee'] ?? 0),
        ];
    }

    // ----------------------------------------------------------------- //
    //  Filling the order from the profile
    // ----------------------------------------------------------------- //

    /**
     * Write the MealsDB-only slip fields onto an order from its client's
     * profile — the "order is filled from the profile at creation" half of
     * the rule. Each key is written only when the profile value is non-blank,
     * and NEVER over a value the order already has (a reopened draft, a
     * second hook fire, an operator's edit all survive). Does not save the
     * order; the caller's save persists it.
     *
     * @param object               $order  WC_Order-like (get_meta / update_meta_data).
     * @param array<string, mixed> $client DB-side client row.
     * @return string[] The meta keys written.
     */
    public static function stamp_order($order, array $client): array {
        if (!is_object($order) || !method_exists($order, 'get_meta') || !method_exists($order, 'update_meta_data')) {
            return [];
        }
        $written = [];
        foreach (self::ORDER_META as $meta_key => [, $column]) {
            $value = trim((string) ($client[$column] ?? ''));
            if ($value === '') {
                continue;
            }
            if (trim((string) $order->get_meta($meta_key, true)) !== '') {
                continue;
            }
            $order->update_meta_data($meta_key, $value);
            $written[] = $meta_key;
        }
        return $written;
    }

    // ----------------------------------------------------------------- //
    //  Orders that land on no slip
    // ----------------------------------------------------------------- //

    /**
     * The delivery date slips select an order on: a well-formed
     * _delivery_date wins; otherwise the following-week date on the order's
     * EFFECTIVE day. Null when neither exists.
     *
     * @param array<string, mixed> $order_row Row with date_created_gmt and shipping_zone_raw.
     * @param array<string, mixed> $client
     */
    public static function resolved_delivery_date(array $order_row, array $client, ?string $delivery_date_override = null): ?string {
        $override = (string) $delivery_date_override;
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $override)) {
            return $override;
        }
        $created = substr((string) ($order_row['date_created_gmt'] ?? ''), 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $created)) {
            return null;
        }
        return MealsDB_Date_Calculator::next_week_delivery_date(
            $created,
            (string) (self::effective_day($order_row['shipping_zone_raw'] ?? null, $client) ?? '')
        );
    }

    /**
     * Why an order lands on NO slip, or null when it is fine (or is not an
     * order slips would ever carry).
     *
     * Only an order that SHOULD be delivered is classified: status not
     * excluded, at least one deliverable item, customer mapped to an active
     * client. Such an order is unslipped when
     *   (a) its effective zone has no scheduled day,
     *   (b) no delivery date can be worked out, or
     *   (c) its delivery date is not on its effective zone's scheduled day.
     *
     * @param array<string, mixed>      $order_row          status, items, date_created_gmt, shipping_zone_raw.
     * @param array<string, mixed>|null $client             The order's ACTIVE client row, or null.
     * @param string|null               $delivery_date_override Raw _delivery_date meta.
     * @param string[]                  $excluded_statuses  MealsDB_WC_Order_Query::excluded_order_statuses().
     * @param array<int, true>          $non_deliverable    MealsDB_Delivery_Slip_Generator::non_deliverable_product_id_set().
     */
    public static function unslipped_reason(
        array $order_row,
        ?array $client,
        ?string $delivery_date_override,
        array $excluded_statuses,
        array $non_deliverable
    ): ?string {
        if ($client === null) {
            return null;
        }
        if (array_key_exists('active', $client) && (int) $client['active'] !== 1) {
            return null;
        }
        if (!self::is_delivery_order($order_row, $excluded_statuses, $non_deliverable)) {
            return null;
        }

        $zone     = self::effective_zone($order_row['shipping_zone_raw'] ?? null, $client);
        $zone_day = MealsDB_Zone_Day::day_for_zone($zone);
        if ($zone_day === null || $zone_day === '') {
            return $zone !== ''
                /* translators: %s: zone name, e.g. "Zone 6" */
                ? sprintf(__('%s has no delivery day', 'meals-db'), $zone)
                : __('The order has no delivery zone', 'meals-db');
        }

        $date = self::resolved_delivery_date($order_row, $client, $delivery_date_override);
        if ($date === null) {
            return __('No delivery date could be worked out', 'meals-db');
        }

        $weekday = (new DateTimeImmutable($date . ' 00:00:00', new DateTimeZone('UTC')))->format('l');
        if (strtolower($weekday) !== $zone_day) {
            return sprintf(
                /* translators: 1: weekday of the delivery date, 2: zone name, 3: the zone's delivery weekday */
                __('Delivery date is a %1$s; %2$s delivers %3$s', 'meals-db'),
                $weekday,
                $zone,
                ucfirst($zone_day)
            );
        }
        return null;
    }

    /**
     * Why an order whose customer has NO MealsDB client record lands on no
     * slip, or null when it is not an order slips would carry.
     *
     * Every slip loader keys orders to a client by wp_user_id and skips an
     * order with no client, so a customer who registered at checkout and was
     * never added to MealsDB is on no slip at all — order 31980 (Dec 12) was
     * missed by the Zone 5 run this way. Before this, the warning
     * skipped such orders too (unslipped_reason() returns null for a null
     * client), so the miss was silent.
     *
     * The caller decides "no record": a customer with an INACTIVE record is
     * not this case and is still not listed (the record exists; deactivation
     * is how duplicates and lapsed clients are kept off slips).
     *
     * @param array<string, mixed> $order_row         status, items.
     * @param string[]             $excluded_statuses MealsDB_WC_Order_Query::excluded_order_statuses().
     * @param array<int, true>     $non_deliverable   MealsDB_Delivery_Slip_Generator::non_deliverable_product_id_set().
     */
    public static function no_client_reason(array $order_row, array $excluded_statuses, array $non_deliverable): ?string {
        if (!self::is_delivery_order($order_row, $excluded_statuses, $non_deliverable)) {
            return null;
        }
        return __('The customer has no Meals DB client record', 'meals-db');
    }

    /**
     * Is this an order slips should carry: status not excluded and at least
     * one deliverable item? The client test is the caller's.
     *
     * @param array<string, mixed> $order_row
     * @param string[]             $excluded_statuses
     * @param array<int, true>     $non_deliverable
     */
    private static function is_delivery_order(array $order_row, array $excluded_statuses, array $non_deliverable): bool {
        if (in_array((string) ($order_row['status'] ?? ''), $excluded_statuses, true)) {
            return false;
        }
        foreach ((array) ($order_row['items'] ?? []) as $item) {
            $pid = (int) (is_array($item) ? ($item['wc_product_id'] ?? 0) : 0);
            if ($pid > 0 && !isset($non_deliverable[$pid])) {
                return true;
            }
        }
        return false;
    }
}
