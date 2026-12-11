<?php
/**
 * Defaults for orders clients place themselves on the website
 * (directive K24 ITEM 3).
 *
 * WHY. An online order — block checkout (created_via 'store-api') or classic
 * checkout ('checkout') — arrives with no _delivery_date and no
 * _mealsdb_wallclock_created, so staff opened every one to set the delivery
 * date by hand (e.g. order 30906). Quick Order and cloned orders already get
 * both at creation and are NOT online.
 *
 * RULE. An online order defaults to the client's next delivery day that is
 * not today: the first date strictly after the placement date (site
 * timezone, America/Halifax) on the client's delivery weekday, 1-7 days out
 * (MealsDB_Date_Calculator::next_delivery_date_after). This is for online
 * orders ONLY. The following-week rule (next_week_delivery_date: the Quick
 * Order prefill, the slip fallback for undated orders) is unchanged.
 *
 * WHAT THE HANDLER DOES, once per order however many times it fires:
 *   - stamps _mealsdb_wallclock_created = gmdate() if absent (the entry time
 *     Quick Order orders already carry; date_created is not touched);
 *   - stamps the MealsDB-only slip fields (MealsDB_Order_Zone::ORDER_META) from the client profile when
 *     absent (K26: the order is filled from the profile at creation);
 *   - writes _delivery_date when it is blank and a delivery day resolves —
 *     never over an existing value. The day is the order's EFFECTIVE day
 *     (MealsDB_Order_Zone::effective_day): the order's shipping zone day when
 *     that zone differs from the profile's, else the client's day;
 *   - after a date write, re-places the order in the allocation ledger
 *     (MealsDB_Allocation_Engine::reallocate_after_delivery_date_change, the
 *     same call the manual override save makes) and audit-logs the write;
 *   - otherwise leaves _delivery_date blank, adds a private order note with
 *     the reason, and records a degraded warning event (no client PII).
 *
 * It never throws: a failure here must never break checkout (Pattern 7).
 *
 * The "Online" badge is derived from created_via at render time (is_online),
 * so it needs no meta and shows on historical online orders too.
 *
 * No backfill: existing orders are not changed.
 *
 * @package MealsDB
 */

defined('ABSPATH') || exit;

final class MealsDB_Online_Order_Defaults {

    /** created_via values of orders the client placed on the website. */
    public const ONLINE_CREATED_VIA = ['store-api', 'checkout'];

    public const HOOK_STORE_API = 'woocommerce_store_api_checkout_order_processed';
    public const HOOK_CLASSIC   = 'woocommerce_checkout_order_processed';

    /**
     * Set when the "no delivery date" note has been added, so a second fire
     * (both hooks, or a retried block checkout re-using its draft order)
     * does not add a second note and event. Value: the reason code.
     */
    public const NOTED_META = '_mealsdb_no_delivery_date_noted';

    public const R_NO_CUSTOMER = 'no_customer';
    public const R_NO_CLIENT   = 'no_active_client';
    public const R_NO_DAY      = 'no_delivery_day';

    /** Order IDs already handled in this request (both hooks can fire). */
    private static array $handled = [];

    public static function register_hooks(): void {
        add_action(self::HOOK_STORE_API, [self::class, 'on_store_api_order_processed'], 10, 1);
        add_action(self::HOOK_CLASSIC, [self::class, 'on_checkout_order_processed'], 10, 3);
    }

    /** @param mixed $order WC_Order (Store API passes the order object). */
    public static function on_store_api_order_processed($order): void {
        self::handle($order, self::HOOK_STORE_API);
    }

    /**
     * @param mixed $order_id    Order ID.
     * @param mixed $posted_data Checkout POST data (unused).
     * @param mixed $order       WC_Order.
     */
    public static function on_checkout_order_processed($order_id, $posted_data = null, $order = null): void {
        if (!is_object($order) && function_exists('wc_get_order')) {
            $order = wc_get_order((int) $order_id);
        }
        self::handle($order, self::HOOK_CLASSIC);
    }

    /**
     * Is this an order the client placed on the website? The ONE definition,
     * used by the handler and by both badge renderers.
     *
     * @param mixed $order
     */
    public static function is_online($order): bool {
        if (!is_object($order) || !method_exists($order, 'get_created_via')) {
            return false;
        }
        return in_array((string) $order->get_created_via(), self::ONLINE_CREATED_VIA, true);
    }

    /**
     * Badge text for the orders list / order edit screen: '' for a non-online
     * order, "Online", or "Online · no delivery date".
     *
     * @param mixed $order
     */
    public static function badge_text($order): string {
        if (!self::is_online($order)) {
            return '';
        }
        $date = method_exists($order, 'get_meta') ? trim((string) $order->get_meta('_delivery_date', true)) : '';
        return $date === ''
            ? __('Online · no delivery date', 'meals-db')
            : __('Online', 'meals-db');
    }

    /**
     * Apply the defaults to one order. Never throws.
     *
     * @param mixed $order
     * @return array{status: string, reason?: string, delivery_date?: string}
     *         status: skipped_not_online | skipped_handled | applied | no_date | error
     */
    public static function handle($order, string $hook): array {
        $order_id = (is_object($order) && method_exists($order, 'get_id')) ? (int) $order->get_id() : 0;
        try {
            if ($order_id <= 0 || !self::is_online($order)) {
                return ['status' => 'skipped_not_online'];
            }
            if (isset(self::$handled[$order_id])) {
                return ['status' => 'skipped_handled'];
            }
            self::$handled[$order_id] = true;

            $result  = self::apply($order);
            $outcome = $result['status'] === 'applied' || $result['status'] === 'no_date'
                ? MealsDB_Hook_Logger::OUTCOME_PROCESSED
                : MealsDB_Hook_Logger::OUTCOME_SKIPPED;
            self::record_hook($hook, $order_id, $outcome, ['result' => $result['status']]);
            return $result;
        } catch (\Throwable $e) {
            // Same posture as MealsDB_Allocation_Hooks: record, swallow, and
            // let checkout complete.
            MealsDB_Logger::error('[MealsDB Online Order] defaults failed for order ' . $order_id . ': ' . $e->getMessage());
            self::record_hook($hook, $order_id, MealsDB_Hook_Logger::OUTCOME_ERRORED, ['exception' => get_class($e)], $e->getMessage());
            return ['status' => 'error', 'reason' => $e->getMessage()];
        }
    }

    /**
     * @param WC_Order|object $order
     * @return array{status: string, reason?: string, delivery_date?: string}
     */
    private static function apply($order): array {
        $order_id = (int) $order->get_id();
        $dirty    = false;

        if (trim((string) $order->get_meta('_mealsdb_wallclock_created', true)) === '') {
            // UTC wall-clock entry time, exactly as Quick Order stamps it.
            $order->update_meta_data('_mealsdb_wallclock_created', gmdate('Y-m-d H:i:s'));
            $dirty = true;
        }

        // K26 ITEM 3: fill the order from the profile. The MealsDB-only
        // slip fields are stamped when absent — whether or not a delivery date
        // is set below — so the slip reads them from the order. Never
        // overwrites; blank profile values are not written.
        [$client, $reason] = self::load_client((int) $order->get_customer_id());
        if ($client !== null && !empty(MealsDB_Order_Zone::stamp_order($order, $client))) {
            $dirty = true;
        }

        $existing = trim((string) $order->get_meta('_delivery_date', true));
        if ($existing !== '') {
            // Never overwrite a delivery date, whoever set it.
            if ($dirty) {
                $order->save();
            }
            return ['status' => 'skipped_has_date'];
        }

        // K26 ITEM 4: the day comes from the ORDER's effective zone — the
        // shipping address_2 the customer checked out with when it is a zone
        // that differs from the profile's, else the client's own day — through
        // the one resolver slips use, so the default date lands on a day the
        // order's zone actually delivers.
        $day = null;
        if ($client !== null) {
            $shipping_zone = method_exists($order, 'get_shipping_address_2')
                ? (string) $order->get_shipping_address_2()
                : null;
            $day = MealsDB_Order_Zone::effective_day($shipping_zone, $client);
            if ($day === null) {
                $reason = self::R_NO_DAY;
            }
        }
        $date = $day !== null
            ? MealsDB_Date_Calculator::next_delivery_date_after(self::placement_date($order), $day)
            : null;
        if ($day !== null && $date === null) {
            $reason = self::R_NO_DAY; // stored day is not a weekday name
        }

        if ($date === null) {
            if ($dirty) {
                $order->save();
            }
            self::note_no_date($order, (string) $reason);
            return ['status' => 'no_date', 'reason' => (string) $reason];
        }

        $order->update_meta_data('_delivery_date', $date);
        $order->save();

        // A committed change to an order record -> the audit log (Pattern 6).
        MealsDB_Logger::log('order_delivery_date_default', $order_id, '_delivery_date', null, $date, 'online_checkout');

        // The date decides the billing month: re-place the order exactly as
        // the manual override save does.
        (new MealsDB_Allocation_Engine())->reallocate_after_delivery_date_change($order_id);

        return ['status' => 'applied', 'delivery_date' => $date];
    }

    /**
     * The customer's active client row, through the same client lookup Quick
     * Order uses. Carries what the delivery-day resolver needs (delivery_day,
     * delivery_area_name) and the profile values stamped onto the order
     * (K26). None of these columns is encrypted.
     *
     * @return array{0: ?array<string, mixed>, 1: ?string} [client row, reason-code when null]
     */
    private static function load_client(int $customer_id): array {
        if ($customer_id <= 0) {
            return [null, self::R_NO_CUSTOMER];
        }
        $client_id = MealsDB_Quick_Order_Ajax::get_active_client_id_for_user($customer_id);
        if ($client_id <= 0) {
            return [null, self::R_NO_CLIENT];
        }

        global $wpdb;
        $table = str_replace('`', '``', MealsDB_DB::get_table_name(MealsDB_Tables::CLIENTS));
        $row   = $wpdb->get_row($wpdb->prepare(
            "SELECT delivery_day, delivery_area_name, delivery_initials, client_type, payment_method,
                    alternate_contact_name, alternate_contact_phone_1, alternate_contact_phone_2
             FROM `{$table}` WHERE client_id = %d LIMIT 1",
            $client_id
        ), ARRAY_A);
        return is_array($row) ? [$row, null] : [null, self::R_NO_CLIENT];
    }

    /**
     * The placement date in the SITE timezone. date_created is an absolute
     * time; at 23:30 Atlantic on a Tuesday it is already Wednesday in UTC,
     * and the order must count as placed on Tuesday.
     *
     * @param WC_Order|object $order
     */
    private static function placement_date($order): string {
        $created = $order->get_date_created();
        $ts      = $created ? $created->getTimestamp() : time();
        return wp_date('Y-m-d', $ts);
    }

    /** @param WC_Order|object $order */
    private static function note_no_date($order, string $reason): void {
        if (trim((string) $order->get_meta(self::NOTED_META, true)) !== '') {
            return; // already noted on an earlier fire
        }
        $order_id = (int) $order->get_id();
        $order->add_order_note(
            sprintf(
                /* translators: %s: why no delivery date could be set */
                __('No delivery date set automatically: %s.', 'meals-db'),
                self::reason_text($reason)
            ),
            0 // private note, not sent to the customer
        );
        $order->update_meta_data(self::NOTED_META, $reason);
        $order->save();

        MealsDB_Event_Log::record([
            'severity'    => 'warning',
            'category'    => 'order',
            'subsystem'   => 'online_order_defaults',
            'event'       => 'online_order.no_delivery_date',
            'outcome'     => MealsDB_Event_Log::OUTCOME_DEGRADED,
            'message'     => sprintf('Online order %d has no delivery date: %s.', $order_id, $reason),
            'entity_type' => 'wc_order',
            'entity_id'   => $order_id,
            // Order id and a reason code only — no client PII.
            'context'     => ['order_id' => $order_id, 'reason' => $reason],
        ]);
    }

    private static function reason_text(string $reason): string {
        switch ($reason) {
            case self::R_NO_CUSTOMER:
                return __('the order has no customer account', 'meals-db');
            case self::R_NO_CLIENT:
                return __('the customer has no active Meals DB client', 'meals-db');
            default:
                return __('the client has no delivery day (no stored day and no matching delivery zone)', 'meals-db');
        }
    }

    private static function record_hook(string $hook, int $order_id, string $outcome, array $context = [], ?string $error = null): void {
        if (!class_exists('MealsDB_Hook_Logger')) {
            return;
        }
        try {
            MealsDB_Hook_Logger::record($hook, 'order', $order_id, $context, $outcome, $error);
        } catch (\Throwable $e) {
            MealsDB_Logger::error('[MealsDB Online Order] hook logging threw: ' . $e->getMessage());
        }
    }

    /** Test seam: forget which orders this request has handled. */
    public static function reset_request_state(): void {
        self::$handled = [];
    }
}
