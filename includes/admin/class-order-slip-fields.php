<?php
/**
 * MealsDB_Order_Slip_Fields — the "Delivery details (Meals DB)" box on the
 * WooCommerce order-edit screen (directive K26 ITEM 3).
 *
 * Slips read the ORDER. The order's native name, address and phones are
 * edited in WooCommerce's own address boxes; the MealsDB-only fields a
 * slip also prints (delivery initials, alternate contact name + two phones,
 * client type, and since K26.1 the payment method —
 * MealsDB_Order_Zone::ORDER_META) had nowhere to be changed for
 * a single order. This box shows and edits them.
 *
 * A change here is a SHORT-TERM change: it is written to this order's meta
 * and affects this order's slip only. It never touches the client profile —
 * a long-term change is made on the profile and flows into new orders.
 * Blank means "use the profile" (the profile value is shown as the
 * placeholder), so clearing a field reverts the order to the profile.
 *
 * Gating (Pattern 1): the box renders only for a user with plugin access; the
 * save re-checks the nonce (the delivery-date field's — same form, same save,
 * same kind of per-order override, so no new nonce context), edit_shop_orders
 * and plugin access. Each changed key is audit-logged (Pattern 6: a committed
 * change to a data record).
 *
 * @package MealsDB
 */

defined('ABSPATH') || exit;

class MealsDB_Order_Slip_Fields {

    /** POST array the box's inputs are named under. */
    public const POST_KEY = 'mealsdb_slip_field';

    public const AUDIT_ACTION = 'order_slip_field_override';

    /** Longest value accepted for a text field (meta is free text). */
    private const MAX_LENGTH = 191;

    public static function register_hooks(): void {
        // Priority 11: directly after MealsDB_Admin_UI::render_delivery_date_field
        // (priority 10), which also prints the nonce this save verifies.
        add_action('woocommerce_admin_order_data_after_order_details', [self::class, 'render'], 11, 1);
        add_action('woocommerce_process_shop_order_meta', [self::class, 'save'], 11, 1);
    }

    /** @return array<string, string> meta key => field label */
    private static function labels(): array {
        return [
            '_mealsdb_delivery_initials'   => __('Delivery initials', 'meals-db'),
            '_mealsdb_alt_contact_name'    => __('Alternate contact name', 'meals-db'),
            '_mealsdb_alt_contact_phone_1' => __('Alternate contact phone 1', 'meals-db'),
            '_mealsdb_alt_contact_phone_2' => __('Alternate contact phone 2', 'meals-db'),
            '_mealsdb_client_type'         => __('Client type', 'meals-db'),
            '_mealsdb_payment_method'      => __('Payment method', 'meals-db'),
        ];
    }

    /** @param mixed $order WC_Order (or an order id). */
    public static function render($order): void {
        if (!MealsDB_Permissions::can_access_plugin()) {
            return;
        }
        $wc_order = is_object($order) && is_a($order, 'WC_Order')
            ? $order
            : (function_exists('wc_get_order') ? wc_get_order($order) : null);
        if (!is_object($wc_order) || !method_exists($wc_order, 'get_meta')) {
            return;
        }

        $client = MealsDB_Unslipped_Orders::active_client_for_user((int) $wc_order->get_customer_id());
        $labels = self::labels();
        $payment_methods = self::payment_method_suggestions();
        ?>
        <div class="form-field form-field-wide mealsdb-delivery-details">
            <h4 style="margin:12px 0 4px;"><?php esc_html_e('Delivery details (Meals DB)', 'meals-db'); ?></h4>
            <span class="description">
                <?php esc_html_e('What the slip prints for THIS order only. Leave a field blank to use the client profile (shown in grey). Does not change the client profile.', 'meals-db'); ?>
            </span>
            <?php foreach (MealsDB_Order_Zone::ORDER_META as $meta_key => [, $column]) :
                $value   = trim((string) $wc_order->get_meta($meta_key, true));
                $profile = $client !== null ? trim((string) ($client[$column] ?? '')) : '';
                $id      = 'mealsdb_slip_field' . $meta_key;
                $name    = self::POST_KEY . '[' . $meta_key . ']';
                ?>
                <p class="form-field form-field-wide" style="margin:6px 0;">
                    <label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($labels[$meta_key] ?? $meta_key); ?></label>
                    <?php if ($meta_key === '_mealsdb_client_type') : ?>
                        <select name="<?php echo esc_attr($name); ?>" id="<?php echo esc_attr($id); ?>">
                            <option value=""><?php
                                echo esc_html($profile !== ''
                                    /* translators: %s: the client profile's client type */
                                    ? sprintf(__('Use profile (%s)', 'meals-db'), $profile)
                                    : __('Use profile', 'meals-db'));
                            ?></option>
                            <?php foreach (MealsDB_Order_Zone::CLIENT_TYPES as $type) : ?>
                                <option value="<?php echo esc_attr($type); ?>" <?php selected($value, $type); ?>><?php echo esc_html($type); ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php else : ?>
                        <input type="text"
                               name="<?php echo esc_attr($name); ?>"
                               id="<?php echo esc_attr($id); ?>"
                               value="<?php echo esc_attr($value); ?>"
                               <?php if ($meta_key === '_mealsdb_payment_method' && $payment_methods !== []) : ?>list="mealsdb_payment_method_options"<?php endif; ?>
                               placeholder="<?php echo esc_attr($profile); ?>" />
                        <?php if ($meta_key === '_mealsdb_payment_method' && $payment_methods !== []) : ?>
                            <datalist id="mealsdb_payment_method_options">
                                <?php foreach ($payment_methods as $method) : ?>
                                    <option value="<?php echo esc_attr($method); ?>"></option>
                                <?php endforeach; ?>
                            </datalist>
                        <?php endif; ?>
                    <?php endif; ?>
                </p>
            <?php endforeach; ?>
        </div>
        <?php
    }

    /**
     * The distinct non-blank payment_method values currently on client
     * profiles, for the payment-method input's <datalist> (K26.1). The field
     * is free text on the profile, so the suggestions are whatever is in use
     * — not a fixed list. Suggestions only: a failed read returns [] and the
     * input still works.
     *
     * @return string[]
     */
    public static function payment_method_suggestions(): array {
        global $wpdb;
        if (!is_object($wpdb)) {
            return [];
        }
        try {
            $table = str_replace('`', '``', MealsDB_DB::get_table_name(MealsDB_Tables::CLIENTS));
            $rows  = $wpdb->get_col(
                "SELECT DISTINCT TRIM(payment_method) FROM `{$table}`
                 WHERE payment_method IS NOT NULL AND TRIM(payment_method) <> ''
                 ORDER BY 1 ASC"
            );
        } catch (\Throwable $e) {
            MealsDB_Logger::error('[MealsDB Order Slip Fields] payment-method suggestions failed: ' . $e->getMessage());
            return [];
        }
        $out = [];
        foreach ((array) $rows as $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                $out[$value] = $value;
            }
        }
        return array_values($out);
    }

    /**
     * Save handler for the order-edit screen.
     *
     * @param mixed $order_id WC order ID.
     */
    public static function save($order_id): void {
        // Same nonce as the delivery-date field: it only exists when our
        // render ran on this screen; absent means some other save context.
        $nonce = isset($_POST['mealsdb_delivery_date_nonce'])
            ? sanitize_text_field(wp_unslash((string) $_POST['mealsdb_delivery_date_nonce']))
            : '';
        if ($nonce === '' || !wp_verify_nonce($nonce, 'mealsdb_delivery_date_save')) {
            return;
        }
        if (!current_user_can('edit_shop_orders') || !MealsDB_Permissions::can_access_plugin()) {
            return;
        }
        if (!isset($_POST[self::POST_KEY]) || !is_array($_POST[self::POST_KEY])) {
            return;
        }

        $order_id = (int) $order_id;
        $wc_order = $order_id > 0 && function_exists('wc_get_order') ? wc_get_order($order_id) : null;
        if (!$wc_order) {
            return;
        }

        $posted = [];
        foreach (wp_unslash($_POST[self::POST_KEY]) as $key => $raw) {
            if (is_string($key) && is_scalar($raw)) {
                $posted[$key] = sanitize_text_field((string) $raw);
            }
        }

        try {
            self::apply_edits($wc_order, $posted);
        } catch (\Throwable $e) {
            MealsDB_Logger::error('[MealsDB Order Slip Fields] save failed: ' . $e->getMessage());
            if (class_exists('MealsDB_Event_Log')) {
                MealsDB_Event_Log::record([
                    'severity'    => 'error',
                    'category'    => 'quick_order',
                    'subsystem'   => 'order_slip_fields',
                    'event'       => 'order_slip_field.save_failed',
                    'outcome'     => 'degraded',
                    'message'     => $e->getMessage(),
                    'entity_type' => 'wc_order',
                    'entity_id'   => $order_id,
                ]);
            }
        }
    }

    /**
     * Apply posted values to the order's meta: write only the keys that
     * CHANGED, delete a key that was cleared (the order reverts to the
     * profile), and audit-log each change. Unknown keys and an invalid client
     * type are ignored. Writes order meta ONLY — never the client profile.
     *
     * @param object                $order  WC_Order-like (get_id, get_meta,
     *                                      update_meta_data, delete_meta_data, save).
     * @param array<string, string> $posted meta key => sanitized posted value.
     * @return array<string, array{old: string, new: string}> The changes made.
     */
    public static function apply_edits($order, array $posted): array {
        $changes = [];
        foreach (array_keys(MealsDB_Order_Zone::ORDER_META) as $meta_key) {
            if (!array_key_exists($meta_key, $posted)) {
                continue; // field absent from the request — never clobber
            }
            $new = trim((string) $posted[$meta_key]);
            if (strlen($new) > self::MAX_LENGTH) {
                $new = substr($new, 0, self::MAX_LENGTH);
            }
            if ($meta_key === '_mealsdb_client_type' && $new !== ''
                && !in_array($new, MealsDB_Order_Zone::CLIENT_TYPES, true)) {
                continue; // not an ENUM value — leave the stored value alone
            }
            $old = trim((string) $order->get_meta($meta_key, true));
            if ($new === $old) {
                continue;
            }
            if ($new === '') {
                $order->delete_meta_data($meta_key);
            } else {
                $order->update_meta_data($meta_key, $new);
            }
            $changes[$meta_key] = ['old' => $old, 'new' => $new];
        }

        if (empty($changes)) {
            return [];
        }
        $order->save();

        $order_id = (int) $order->get_id();
        foreach ($changes as $meta_key => $change) {
            MealsDB_Logger::log(
                self::AUDIT_ACTION,
                $order_id,
                $meta_key,
                $change['old'] !== '' ? $change['old'] : null,
                $change['new'] !== '' ? $change['new'] : null
            );
        }
        return $changes;
    }
}
