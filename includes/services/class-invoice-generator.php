<?php
/**
 * Government Invoice Generator
 *
 * Generates invoices for government agencies (SDNB and Veterans Affairs Canada)
 * in their required CSV and PDF formats. Data is sourced from meals_clients
 * joined to WooCommerce HPOS orders via MealsDB_WC_Order_Query.
 *
 * @package MealsDB
 * @since 1.0.249
 */

if (!defined('ABSPATH')) {
    exit;
}

class MealsDB_Invoice_Generator {

    /**
     * Vendor information (hardcoded as per sample)
     */
    const VENDOR_NUMBER = '60835264';
    const VENDOR_NAME = 'Meals and More';
    const VENDOR_ADDRESS = 'PO Box 6382 Sackville NB';
    const HST_NUMBER = '799244819';
    const CONTACT_PERSON = 'Janet O\'Brien';
    const CONTACT_AREA_CODE = '506';
    const CONTACT_PHONE = '5368102';
    const CONTACT_EMAIL = 'janet@mealsandmore.ca';

    /**
     * Service Center information by zone
     */
    private static $service_centers = [
        'M' => [
            'number' => '4801',
            'name' => 'Moncton',
            'address' => '770 Main Street Assumption PL., 5th Floor, Moncton NB E1C 8R3'
        ],
        'S' => [
            'number' => '4802',
            'name' => 'Sussex',
            'address' => 'Sussex Service Center Address'
        ]
    ];

    // INV-DRAFT-3 Step 4c: the old VAC billing-constant tables ($vac_allowances
    // and $vac_billing — per_main_allowance / sides_conversion_rate /
    // sides_cost_rate / sides_hst_rate) are RETIRED. The VAC model
    // (build_vac_draft_rows + serialize_vac_csv) reads its rates LIVE from
    // MealsDB_Rate_Definitions ('vac_per_main_coverage', 'vac_side'), and HST
    // stays WC-sourced (LB-7). Directive 5 (2026-09-04) then made VAC bill
    // mains + sides at those two separate rates, with a computed HST on the
    // taxable sides and a DVA-coverage dollar ceiling; the earlier hand-entered
    // fold_amount / fold_hst fields were removed at the same time (they existed
    // only while sides were unbilled).

    /**
     * Resolve the HST rate (as a decimal fraction, e.g. 0.15) from the
     * WooCommerce 'hst' tax class CA/NB row (via MealsDB_Tax::resolve_nb_hst_rate()).
     *
     * Per the operator's decision (LB-7 follow-up), the SDNB
     * government-invoice HST rate is sourced LIVE from WooCommerce
     * rather than from a plugin constant, so a rate change is made once
     * in WC Settings → Tax. This mirrors the Quick Order preview path
     * (MealsDB_Admin_UI::resolve_quick_order_tax_rate) so the invoice
     * and the QO preview agree on the rate.
     *
     * NO FALLBACK — by design: if WooCommerce is unavailable, tax is
     * disabled, or no standard rate is configured, this returns 0.0 and
     * the invoice's HST is 0. That means a misconfigured WC tax table
     * silently produces a 0% HST government invoice. The zero case is
     * LOGGED (logging does not change the returned value — it is not a
     * fallback) so the condition is at least traceable after the fact.
     *
     * The VAC path uses THIS same WC-sourced rate: Directive 5 computes VAC HST
     * as taxable_sides × side_rate × this rate (mirroring SDNB, per LB-7 — there
     * is no VAC HST constant). A 0 here means 0% HST on the VAC invoice too, so
     * keep the WC standard rate configured at 15%.
     */
    private static function resolve_hst_rate(): float {
        // DIRECTIVE hst-rate-source ITEM 1: NB HST is resolved from the WC
        // 'hst' class CA/NB row EXPLICITLY (was get_rates('') → store base,
        // correct only because the NS standard row happens to be 15%). The
        // resolver logs loudly and returns 0.0 rather than silently falling
        // back — see MealsDB_Tax::resolve_nb_hst_rate().
        return MealsDB_Tax::resolve_nb_hst_rate();
    }

    /**
     * The site's display timezone for turning stored dates into local period
     * windows. Single source of truth (audit T8): prefer WP's configured zone
     * (wp_timezone()) and fall back to the server default only outside WP (test
     * fixtures / CLI). Was duplicated verbatim at three serialize/window sites.
     */
    private static function site_tz(): DateTimeZone {
        return function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone(date_default_timezone_get());
    }

    /**
     * Canonical billing data fetcher.
     *
     * Returns ONE ROW PER CLIENT for the billing month, holding what the
     * allocation engine assigned plus the contribution line-item sum for
     * the same scope. The engine already enforced the monthly allowance
     * (phase 1 fill with single-month spill), so the generators never need
     * to cap or compare to allowance anymore.
     *
     * Clients with no mains AND no sides attributed this month are omitted
     * entirely — a contribution line alone does not put a client on the
     * invoice (operator ruling 2026-07-30).
     *
     * Tax follows the allocated taxable-side count: HST = taxable sides ×
     * the (rurality-resolved) pre-tax side rate × the WC-sourced HST rate
     * (see resolve_hst_rate). Mains are never taxed. This SDNB tax figure is not
     * consumed by the VAC path — VAC computes its own HST in
     * compute_vac_row_derived() from the VAC side rate (Directive 5).
     *
     * @param array<int, array<string, mixed>> $client_rows  Rows from meals_clients
     *                                                       (must include client_id, wp_user_id,
     *                                                       default_rate_id, client_contribution).
     * @param string                            $billing_month YYYY-MM.
     *
     * @return array<int, array<string, mixed>> Indexed by client_id. Each row:
     *   client_id, wp_user_id, first_name, last_name, [other client cols passed through],
     *   resolved_rate (float), allocated_mains (int), allocated_tax_sides (int),
     *   allocated_nontax_sides (int), allocated_sides (int),
     *   contribution_cents (int) — summed from monthly orders' product-5675 line items,
     *   basic_cents (int), tax_cents (int) — HST per the rate tier when applicable,
     *   two_course (bool, SDNB rows only — K24 ITEM 4; basic_cents bills
     *   billed_meals() of the row).
     */
    private static function get_phase2_billing_data(array $client_rows, string $billing_month): array {
        if (empty($client_rows) || !preg_match('/^\d{4}-\d{2}$/', $billing_month)) {
            return [];
        }

        global $wpdb;
        $summary_table = MealsDB_DB::get_table_name(MealsDB_Tables::CLIENT_ALLOCATIONS);
        $alloc_table   = MealsDB_DB::get_table_name(MealsDB_Tables::DELIVERY_ALLOCATIONS);

        // Build the client_id list once.
        $client_ids = [];
        foreach ($client_rows as $c) {
            $cid = (int) ($c['client_id'] ?? 0);
            if ($cid > 0) { $client_ids[$cid] = true; }
        }
        if (empty($client_ids)) { return []; }
        $cid_list = implode(',', array_map('intval', array_keys($client_ids)));

        // Bulk-fetch all summary rows for this (clients, month) in one shot.
        $summary_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT client_id, used_mains, used_sides, used_tax_sides, used_nontax_sides
             FROM `{$summary_table}`
             WHERE billing_month = %s AND client_id IN ({$cid_list})",
            $billing_month
        ), ARRAY_A);
        $summary_by_cid = [];
        foreach ((array) $summary_rows as $r) {
            $summary_by_cid[(int) $r['client_id']] = $r;
        }

        // DIRECTIVE K8: the client contribution is sourced from the client
        // record (meals_clients.client_contribution), NOT from order line items,
        // so the per-order fetch and the BC-5 primary-month plumbing that used to
        // live here are gone. (Tax does NOT ride on the orders either — it is
        // computed from the allocated taxable-side count in the summary below —
        // so nothing else needs the order list.)
        $order_query = new MealsDB_WC_Order_Query($wpdb);

        // Resolve the HST rate once for the whole batch (sourced live from
        // WooCommerce — see resolve_hst_rate). No fallback: a 0 here means
        // 0% HST on the invoice.
        $hst_rate = self::resolve_hst_rate();

        $out = [];
        // SDNB clients billed with a blank delivery_area_zone default to
        // URBAN rates (main-rate fallback and the HST side rate below).
        // Rural rates are higher, so that default UNDER-bills — collect the
        // affected client_ids and surface them as one degraded event after
        // the loop, instead of defaulting silently. (VAC rows never select
        // the zone column and are exempt.)
        $sdnb_missing_zone = [];
        foreach ($client_rows as $client) {
            $cid = (int) ($client['client_id'] ?? 0);
            if ($cid <= 0) { continue; }

            $s = $summary_by_cid[$cid] ?? [
                'used_mains'        => 0,
                'used_sides'        => 0,
                'used_tax_sides'    => 0,
                'used_nontax_sides' => 0,
            ];

            $allocated_mains        = (int) $s['used_mains'];
            $allocated_sides        = (int) $s['used_sides'];
            $allocated_tax_sides    = (int) $s['used_tax_sides'];
            $allocated_nontax_sides = (int) $s['used_nontax_sides'];

            $rate_id       = isset($client['default_rate_id']) ? (int) $client['default_rate_id'] : 0;
            $resolved_rate = $order_query->resolve_rate_for_order($rate_id, $cid, $client['client_type'] ?? '', $client['delivery_area_zone'] ?? null);

            // DIRECTIVE K8: the client contribution is the client record's own
            // monthly figure (meals_clients.client_contribution), full stop — the
            // order line items (a $1.00 placeholder contribution product on some
            // orders) are NOT consulted. Sourcing from the orders made the
            // deduction move whenever unrelated order data changed and under-
            // deducted six SDNB clients to $1.00 (SDNB over-billed ~$380/month).
            //
            // NO PRORATING: this monthly figure is billed IN FULL regardless of a
            // mid-month service start/end. Do NOT apply the effective_days
            // proration that permitted_mains uses — the next reader will assume
            // proration by analogy with the allowance; it does not apply here.
            $contribution_cents = MealsDB_Money::to_cents($client['client_contribution'] ?? 0);

            // DIRECTIVE K24 ITEM 4: an SDNB client with a sides allowance is a
            // TWO-COURSE client and is billed per meal = max(mains, sides); a
            // main-only SDNB client (and every VAC row, which carries no
            // two_course key) is billed per main. billed_meals() is the ONE
            // definition of that quantity.
            $is_sdnb    = strtoupper((string) ($client['client_type'] ?? '')) === 'SDNB';
            $two_course = $is_sdnb && (int) ($client['allowance_sides'] ?? 0) > 0;
            $billing_row = [
                'allocated_mains'        => $allocated_mains,
                'allocated_tax_sides'    => $allocated_tax_sides,
                'allocated_nontax_sides' => $allocated_nontax_sides,
            ];
            if ($is_sdnb) {
                $billing_row['two_course'] = $two_course;
            }

            // Basic = billed meals × rate. Legacy two-line splitting of a
            // main-only client may put sides on line 2 — that lives downstream
            // in split_into_invoice_lines.
            $basic_cents = MealsDB_Money::multiply(self::billed_meals($billing_row), $resolved_rate);

            // HST: taxable sides only, at the pre-tax side rate × the
            // WC-sourced HST rate. Mains are never taxed. Side rate is
            // resolved from the client's zone, NOT from the price (LB-7 —
            // replaces the obsolete net-portion multiplier table).
            // Non-SDNB tax (VAC) is computed in its own path.
            $tax_cents = 0;
            if ($allocated_tax_sides > 0) {
                $rural       = MealsDB_Operational_Constants::is_rural_zone($client['delivery_area_zone'] ?? null);
                $side_rate   = MealsDB_Operational_Constants::get_sdnb_side_rate($rural);
                $sides_cents = MealsDB_Money::multiply($allocated_tax_sides, $side_rate);
                $tax_cents   = MealsDB_Money::percent_of($sides_cents, $hst_rate);
            }

            // Suppress zero-attribution clients: per the operator's ruling
            // (2026-07-30), a client with no mains and no sides attributed in
            // the month does NOT appear on the invoice — even when a
            // contribution line item exists on one of their orders. (The
            // previous behavior kept contribution-only rows, which produced
            // units-0 lines the serializers had to skip and a negative
            // Dept. Cost on the legacy layout.)
            $has_attribution = ($allocated_mains > 0)
                || ($allocated_tax_sides > 0)
                || ($allocated_nontax_sides > 0);
            if (!$has_attribution) {
                continue;
            }

            // Only flag the missing zone for clients actually billed this
            // month — an idle client's data gap costs nothing yet.
            if (strtoupper((string) ($client['client_type'] ?? '')) === 'SDNB'
                && trim((string) ($client['delivery_area_zone'] ?? '')) === '') {
                $sdnb_missing_zone[] = $cid;
            }

            $out[$cid] = array_merge($client, [
                'allocated_mains'        => $allocated_mains,
                'allocated_sides'        => $allocated_sides,
                'allocated_tax_sides'    => $allocated_tax_sides,
                'allocated_nontax_sides' => $allocated_nontax_sides,
                'resolved_rate'          => $resolved_rate,
                'contribution_cents'     => $contribution_cents,
                'basic_cents'            => $basic_cents,
                'tax_cents'              => $tax_cents,
            ]);
            if ($is_sdnb) {
                $out[$cid]['two_course'] = $two_course;
            }
        }

        if (!empty($sdnb_missing_zone) && class_exists('MealsDB_Event_Log')) {
            MealsDB_Event_Log::record([
                'severity'  => 'warning',
                'category'  => 'billing',
                'subsystem' => 'invoice_generator',
                'event'     => 'sdnb_zone.missing',
                'outcome'   => MealsDB_Event_Log::OUTCOME_DEGRADED,
                'message'   => count($sdnb_missing_zone) . ' SDNB client(s) on the ' . $billing_month
                    . ' invoice have no delivery_area_zone and were billed at URBAN rates by default.'
                    . ' Set the zone on each client (Sussex = S) and regenerate if any are rural.',
                'context'   => ['billing_month' => $billing_month, 'client_ids' => $sdnb_missing_zone],
            ]);
        }
        return $out;
    }

    // DIRECTIVE K8: sum_contribution_for_orders() and contribution_orders_for_month()
    // were DELETED. They existed only to derive the client contribution from
    // order line items — the wrong source (see get_phase2_billing_data). The
    // contribution now comes exclusively from meals_clients.client_contribution;
    // leaving a second, order-based path present is how this class of defect
    // returns, so it is removed rather than left dangling.

    /**
     * The number of meals an SDNB row bills (DIRECTIVE K24 ITEM 4) — the ONE
     * definition; every SDNB consumer of a billed quantity calls this.
     *
     *   two_course === true  -> max(allocated_mains,
     *                               allocated_tax_sides + allocated_nontax_sides)
     *   anything else        -> allocated_mains
     *
     * A two-course client (meals_clients.allowance_sides > 0) is billed per
     * MEAL: a main with its side is one meal, and so is a main alone or a side
     * alone, so the count is whichever of mains / sides is larger. A main-only
     * client is billed per main, as before. A row with no two_course key — a
     * VAC row, or an SDNB draft row generated before K24 — bills mains, so old
     * drafts serialize byte-identically. Pure.
     *
     * @param array<string, mixed> $row A phase-2 / draft row.
     */
    public static function billed_meals(array $row): int {
        $mains = (int) ($row['allocated_mains'] ?? 0);
        if (($row['two_course'] ?? null) !== true) {
            return $mains;
        }
        $sides = (int) ($row['allocated_tax_sides'] ?? 0) + (int) ($row['allocated_nontax_sides'] ?? 0);
        return max($mains, $sides);
    }

    /**
     * Split a client's allowance row into one or two invoice lines.
     *
     * @param array $row Single client row from get_phase2_billing_data()
     *                   adapted into the shape this method expects
     *                   (bill_mains/bill_sides/bill_tax_sides/bill_nontax_sides/
     *                   client_contribution/resolved_rate + nested 'client').
     * @return array Array of 1 or 2 invoice line arrays.
     */
    private static function split_into_invoice_lines(array $row): array {
        $rate = (float) $row['resolved_rate'];

        $client = $row['client'];
        // Rurality comes from the client's delivery zone, NOT the rate
        // value — the price must not be the source of truth for which
        // rate tier applies (LB-7). The side rate and the line-2 main
        // rate are then sourced from MealsDB_Operational_Constants.
        $rural     = MealsDB_Operational_Constants::is_rural_zone($client['delivery_area_zone'] ?? null);
        $side_rate = MealsDB_Operational_Constants::get_sdnb_side_rate($rural);
        // HST rate sourced live from WooCommerce (no fallback) — see resolve_hst_rate.
        $hst_rate  = self::resolve_hst_rate();

        $bill_mains        = (int) $row['bill_mains'];
        $bill_sides        = (int) $row['bill_sides'];
        $bill_tax_sides    = (int) $row['bill_tax_sides'];
        $bill_nontax_sides = (int) $row['bill_nontax_sides'];
        $client_contribution_cents = MealsDB_Money::to_cents($row['client_contribution'] ?? 0);

        // DIRECTIVE K24 ITEM 4: a two-course client is ONE line — units =
        // billed meals at the client's resolved rate, the contribution on it,
        // HST on the actual taxable sides exactly as before (taxable sides ×
        // side rate × HST rate), and no line 2. The main-only path below is
        // unchanged.
        if (!empty($row['two_course'])) {
            $units = (int) ($row['bill_units'] ?? 0);
            return [[
                'service_id'                => $client['service_id'] ?? '',
                'requisition_id'            => $client['requisition_id'] ?? '',
                'individual_id'             => $client['individual_id'] ?? '',
                'last_name'                 => $client['last_name'] ?? '',
                'first_name'                => $client['first_name'] ?? '',
                'units'                     => $units,
                'unit_type'                 => 'Meal',
                'rate'                      => $rate,
                'basic_cost_cents'          => MealsDB_Money::multiply($units, $rate),
                'client_contribution_cents' => $client_contribution_cents,
                'tax_cents'                 => ($bill_tax_sides > 0)
                    ? MealsDB_Money::percent_of(MealsDB_Money::multiply($bill_tax_sides, $side_rate), $hst_rate)
                    : 0,
            ]];
        }

        // Line 1 calculations.
        $mains_on_line_1 = ($bill_sides == 0) ? $bill_mains : min($bill_mains, $bill_sides);
        $tax_sides_on_line_1 = ($bill_sides == 0 || $bill_tax_sides == 0)
            ? 0 : min($mains_on_line_1, $bill_tax_sides);
        $nontax_sides_on_line_1 = ($bill_sides == 0 || $bill_nontax_sides == 0)
            ? 0 : min($mains_on_line_1 - $tax_sides_on_line_1, $bill_nontax_sides);
        // HST per line: taxable sides × pre-tax side rate × 15%. (LB-7)
        $hst_line_1_cents = ($tax_sides_on_line_1 > 0)
            ? MealsDB_Money::percent_of(MealsDB_Money::multiply($tax_sides_on_line_1, $side_rate), $hst_rate)
            : 0;

        // Line 2 calculations.
        $mains_on_line_2        = max(0, $bill_mains - $mains_on_line_1);
        $tax_sides_on_line_2    = $bill_tax_sides - $tax_sides_on_line_1;
        $nontax_sides_on_line_2 = $bill_nontax_sides - $nontax_sides_on_line_1;
        $hst_line_2_cents = ($tax_sides_on_line_2 > 0)
            ? MealsDB_Money::percent_of(MealsDB_Money::multiply($tax_sides_on_line_2, $side_rate), $hst_rate)
            : 0;

        // $hst_line_2_cents is intentionally NOT summed here: it is nonzero only
        // when $tax_sides_on_line_2 > 0 (see above), which is already a term of
        // this sum, so it can never change the > 0 outcome — and it is money
        // cents, not a unit count, so mixing it in would be a units/money
        // confusion for the next reader.
        $has_second_line = ($mains_on_line_2 + $tax_sides_on_line_2 + $nontax_sides_on_line_2) > 0;

        // Line-2 rate from constants, not the deleted tier table. (LB-7)
        // A line-2 carrying mains bills at the secondary main rate; a
        // sides-only line-2 bills at the side rate.
        $second_line_rate = 0;
        if ($has_second_line) {
            $second_line_rate = ($mains_on_line_2 > 0)
                ? MealsDB_Operational_Constants::get_sdnb_main_rate('secondary', $rural)
                : (($tax_sides_on_line_2 + $nontax_sides_on_line_2 > 0)
                    ? $side_rate
                    : 0);
        }

        $lines = [];

        // Line 1.
        $units_l1 = $mains_on_line_1;
        $lines[] = [
            'service_id'                => $client['service_id'] ?? '',
            'requisition_id'            => $client['requisition_id'] ?? '',
            'individual_id'             => $client['individual_id'] ?? '',
            'last_name'                 => $client['last_name'] ?? '',
            'first_name'                => $client['first_name'] ?? '',
            'units'                     => $units_l1,
            'unit_type'                 => 'Meal',
            'rate'                      => $rate,
            'basic_cost_cents'          => MealsDB_Money::multiply($units_l1, $rate),
            'client_contribution_cents' => $client_contribution_cents,
            'tax_cents'                 => $hst_line_1_cents,
        ];

        // Line 2 (if needed).
        if ($has_second_line) {
            $units_l2 = $mains_on_line_2 + $tax_sides_on_line_2 + $nontax_sides_on_line_2;
            $lines[] = [
                'service_id'                => $client['service_id'] ?? '',
                'requisition_id'            => $client['requisition_id'] ?? '',
                'individual_id'             => $client['individual_id'] ?? '',
                'last_name'                 => $client['last_name'] ?? '',
                'first_name'                => $client['first_name'] ?? '',
                'units'                     => $units_l2,
                'unit_type'                 => 'Meal',
                'rate'                      => $second_line_rate,
                'basic_cost_cents'          => MealsDB_Money::multiply($units_l2, $second_line_rate),
                'client_contribution_cents' => 0, // Always 0 on second line
                'tax_cents'                 => $hst_line_2_cents,
            ];
        }

        return $lines;
    }

    /**
     * Adapt a stored SDNB-legacy phase-2 row into the shape
     * split_into_invoice_lines expects. SINGLE source of truth shared by
     * serialize_sdnb_legacy (finalize) and recompute_sdnb_legacy_lines (the
     * draft grid) — directive INVOICE-DRAFT-SPREADSHEET SDNB scope 3a.
     *
     * bill_sides is DERIVED from tax+nontax rather than read from
     * allocated_sides. This is provably a no-op for generated data —
     * MealsDB_Allocation_Rebuilder writes sides_count = tax_sides + nontax_sides
     * on every detail row (put_nontax = put_sides − put_tax), so the summed
     * allocated_sides always equals tax+nontax — AND it keeps an edited side
     * count consistent with the line-1 gate (editing tax/nontax on the grid
     * would otherwise desync against a stale allocated_sides).
     *
     * Returns null for a row that bills no meals (matching the serializer's
     * `continue`): for a main-only row that is a zero-mains row, as before;
     * for a two-course row (K24 ITEM 4) it is one with no mains AND no sides
     * — a sides-only two-course month (0 mains, 5 sides) bills 5 meals.
     */
    private static function adapt_sdnb_legacy_row(array $b): ?array {
        $billed = self::billed_meals($b);
        if ($billed <= 0) {
            return null;
        }
        $tax    = (int) ($b['allocated_tax_sides'] ?? 0);
        $nontax = (int) ($b['allocated_nontax_sides'] ?? 0);
        return [
            // K24 ITEM 4: two_course routes split_into_invoice_lines to the
            // single-line path, which bills bill_units. Absent (pre-K24 rows,
            // main-only clients) -> the unchanged two-line logic.
            'two_course'          => ($b['two_course'] ?? null) === true,
            'bill_units'          => $billed,
            'client'              => $b,
            'resolved_rate'       => $b['resolved_rate'] ?? 0,
            'bill_mains'          => (int) $b['allocated_mains'],
            'bill_sides'          => $tax + $nontax, // derived; == allocated_sides by construction
            'bill_tax_sides'      => $tax,
            'bill_nontax_sides'   => $nontax,
            // Contribution stored as cents on the row; split_into_invoice_lines
            // converts the float back to cents via to_cents.
            'client_contribution' => (int) ($b['contribution_cents'] ?? 0) / 100,
        ];
    }

    /**
     * Derive the ORDERED 1–2 invoice lines for one stored SDNB-legacy row —
     * the shared compute fn the draft grid renders and the live recompute
     * endpoint returns (directive INVOICE-DRAFT-SPREADSHEET SDNB scope 3a).
     * Each line carries split_into_invoice_lines' fields plus a 1-based
     * line_number and line_total_cents (= basic + tax − contribution, the same
     * per-line total the serializer sums for the header). Returns [] for a
     * row that bills no meals (adapt_sdnb_legacy_row).
     *
     * @return array<int,array> ordered list of line arrays.
     */
    public static function recompute_sdnb_legacy_lines(array $row): array {
        $adapted = self::adapt_sdnb_legacy_row($row);
        if ($adapted === null) {
            return [];
        }
        $out = [];
        foreach (self::split_into_invoice_lines($adapted) as $i => $line) {
            $line['line_number']      = $i + 1;
            $line['line_total_cents'] = (int) $line['basic_cost_cents']
                + (int) $line['tax_cents']
                - (int) $line['client_contribution_cents'];
            $out[] = $line;
        }
        return $out;
    }

    /**
     * K17: the invoice grand total in integer cents for a draft's `current`
     * rows, reusing the EXACT per-row/per-line computations the serializers sum
     * for the header — so the receivables-ledger program charge equals precisely
     * what the finalized invoice bills. VAC = Σ vac_total_cents; SDNB legacy =
     * Σ line_total_cents (basic + tax − contribution) over its 1–2 invoice
     * lines; SDNB new portal = Σ (units × rate + tax − contribution) over the
     * CSV's rows (K24 ITEM 4).
     *
     * @param string $pipeline PIPELINE_VAC | PIPELINE_SDNB_LEGACY | PIPELINE_SDNB_NEW
     * @param array<int|string, array<string,mixed>> $current
     */
    public static function draft_grand_total_cents(string $pipeline, array $current): int {
        $total = 0;
        if ($pipeline === 'vac') {
            foreach ($current as $row) {
                if (is_array($row)) {
                    $total += (int) self::compute_vac_row_derived($row)['vac_total_cents'];
                }
            }
            return $total;
        }
        if ($pipeline === 'sdnb_new_portal') {
            // K24 ITEM 4: the new-portal CSV is ONE row per client — units ×
            // rate, with the tax and contribution as separate fields (the
            // portal does the arithmetic). The total is exactly what that CSV
            // bills, row for row, through the serializer's own units rule.
            // (Before K24 this summed the LEGACY line split, which for a
            // client with more sides than mains added a line 2 the portal CSV
            // never carried.)
            foreach ($current as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $units = self::sdnb_new_portal_units($row);
                if ($units <= 0) {
                    continue; // the serializer skips it — nothing billed
                }
                $total += MealsDB_Money::multiply($units, (float) ($row['resolved_rate'] ?? 0))
                    + (int) ($row['tax_cents'] ?? 0)
                    - (int) ($row['contribution_cents'] ?? 0);
            }
            return $total;
        }
        // SDNB legacy: recompute_sdnb_legacy_lines is the single source of
        // truth the serializer's header sum uses.
        foreach ($current as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach (self::recompute_sdnb_legacy_lines($row) as $line) {
                $total += (int) ($line['line_total_cents'] ?? 0);
            }
        }
        return $total;
    }

    /**
     * Validate a client row and return error messages.
     *
     * @param array  $client       Client row from meals_clients.
     * @param string $client_type  'SDNB' or 'Veteran'.
     * @param array  $duplicate_counts Map of individual_id_index => count of clients sharing that index.
     * @param int    $duplicate_threshold How many is too many (SDNB = 2, Veteran = 1).
     * @return string Comma-separated error messages, or 'No' if none.
     */
    private static function validate_client_row(
        array $client,
        string $client_type,
        array $duplicate_counts,
        int $duplicate_threshold = 2
    ): string {
        $errors = [];

        // Missing field checks.
        if ($client_type === 'SDNB') {
            if (empty($client['service_id'])) {
                $errors[] = 'Missing service ID';
            }
            if (empty($client['requisition_id'])) {
                $errors[] = 'Missing requisition ID';
            }
        }

        if (empty($client['individual_id'])) {
            $errors[] = 'Missing individual ID';
        }

        // Threshold check via deterministic individual_id hash.
        // "Duplicate person" was the historical wording but it's
        // misleading for legitimate multi-person households sharing
        // an individual_id across more than the threshold — which is
        // the designed-for behaviour, not an error. Reword so the
        // admin reading the error list understands what actually
        // tripped the check.
        $id_index = $client['individual_id_index'] ?? '';
        if ($id_index !== '' && isset($duplicate_counts[$id_index]) && $duplicate_counts[$id_index] > $duplicate_threshold) {
            $errors[] = 'Shared individual_id exceeds household threshold';
        }

        return !empty($errors) ? implode(', ', $errors) : 'No';
    }

    /**
     * Check if a WordPress user was created during the billing period.
     *
     * @param int    $wp_user_id  WordPress user ID.
     * @param string $start_date  Y-m-d.
     * @param string $end_date    Y-m-d.
     * @return string Flag text or empty string.
     */
    private static function check_new_user_flag(int $wp_user_id, string $start_date, string $end_date): string {
        if ($wp_user_id <= 0) {
            return '';
        }

        $user = get_userdata($wp_user_id);
        if (!$user || empty($user->user_registered)) {
            return '';
        }

        // `user_registered` is stored in UTC. The billing period boundaries
        // are typed by a human in site-local time. Parse each in its own
        // timezone, then compare — PHP DateTime handles the cross-tz
        // comparison correctly. Without this, a server set to a non-UTC
        // default timezone re-interprets `user_registered` as local time
        // and can drop the registration into the wrong billing month.
        $site_tz = self::site_tz();
        $utc_tz  = new DateTimeZone('UTC');

        try {
            $registered   = new DateTime($user->user_registered, $utc_tz);
            $period_start = new DateTime($start_date . ' 00:00:00', $site_tz);
            $period_end   = new DateTime($end_date . ' 23:59:59', $site_tz);
        } catch (Exception $e) {
            return '';
        }

        if ($registered >= $period_start && $registered <= $period_end) {
            // Render the registration date in the site timezone so the
            // flag text matches what the user sees in wp-admin.
            $registered->setTimezone($site_tz);
            return 'New - account - user created on ' . $registered->format('Y-m-d');
        }

        return '';
    }

    /**
     * Phase 1 integration: rebuild any dirty (client_id, billing_month)
     * entries for the clients on this invoice for this billing month.
     * Scope A — only the clients matching the generator's own filter, only
     * this month — so other invoices' clients are not touched.
     *
     * @param string                          $start_date  YYYY-MM-DD (first day of the billing month).
     * @param array<int, array<string,mixed>> $client_rows Already-filtered client rows.
     */
    private static function rebuild_dirty_for_invoice(string $start_date, array $client_rows): void {
        if (empty($client_rows) || !preg_match('/^(\d{4}-\d{2})/', $start_date, $m)) {
            return;
        }
        $billing_month = $m[1];

        $client_ids = [];
        foreach ($client_rows as $c) {
            $cid = (int) ($c['client_id'] ?? 0);
            if ($cid > 0) {
                $client_ids[$cid] = true;
            }
        }
        if (empty($client_ids)) {
            return;
        }

        (new MealsDB_Allocation_Rebuilder())->rebuild_for_invoice($billing_month, array_keys($client_ids));
    }

    /**
     * Query meals_clients from the DB with a prepared statement.
     *
     * @param string $sql    SQL with %s/%d placeholders (wpdb format).
     * @param array  $params Parameters to bind (empty array if none).
     *
     * @return array Client rows.
     */
    private static function query_clients(string $sql, array $params = []): array {
        global $wpdb;

        if (!empty($params)) {
            $prepared = $wpdb->prepare($sql, ...$params);
        } else {
            $prepared = $sql;
        }

        $rows = $wpdb->get_results($prepared, ARRAY_A);

        return is_array($rows) ? $rows : [];
    }

    // ------------------------------------------------------------------
    // Shared "collect client rows" top-halves (INV-DRAFT-1 Step 5).
    //
    // Each pipeline's generate_*() and its build_*_draft_rows() builder run
    // the IDENTICAL query → dirty-rebuild → PII-decrypt sequence. Factoring it
    // here keeps exactly one code path producing the rows (refactor, don't
    // fork) and is output-preserving: the generators' serialization is
    // unchanged, they just source their rows from here.
    // ------------------------------------------------------------------

    /**
     * Veteran clients for a VAC billing run: query, pre-rebuild dirty
     * client-months, decrypt the PII fields the generator reads. Note
     * vet_health_card is NOT decrypted here — the VAC serializer decrypts it
     * inline at output time (matching pre-refactor behaviour).
     *
     * @return array Decrypted client rows (DB-side column names).
     */
    private static function collect_vac_client_rows(string $start_date): array {
        $clients_table = MealsDB_DB::get_table_name(MealsDB_Tables::CLIENTS);
        $sql = "SELECT client_id, wp_user_id, first_name, last_name, client_type, requisition_id,
                    vet_health_card, requisition_period, client_contribution, default_rate_id,
                    street_name, city, postal_code, client_phone_1,
                    individual_id, individual_id_index
             FROM `{$clients_table}`
             WHERE client_type = %s AND active = 1 AND wp_user_id > 0";

        $client_rows = self::query_clients($sql, ['Veteran']);

        // Phase 1: pre-rebuild dirty client-months in this filter (scope A).
        self::rebuild_dirty_for_invoice($start_date, $client_rows);

        // Decrypt encrypted PII fields.
        foreach ($client_rows as &$c) {
            foreach (['requisition_id', 'individual_id'] as $field) {
                if (!empty($c[$field])) {
                    $c[$field] = MealsDB_Encryption::safe_decrypt($c[$field]);
                }
            }
        }
        unset($c);

        return $client_rows;
    }

    /**
     * SDNB legacy (zone-based) clients: query, pre-rebuild dirty months,
     * decrypt PII fields the generator reads. allowance_sides marks a
     * two-course client (K24 ITEM 4).
     *
     * @return array Decrypted client rows (DB-side column names).
     */
    private static function collect_sdnb_legacy_client_rows($zone, string $start_date): array {
        $clients_table = MealsDB_DB::get_table_name(MealsDB_Tables::CLIENTS);
        $sql = "SELECT client_id, wp_user_id, first_name, last_name, client_type, service_id, requisition_id,
                    individual_id, individual_id_index, client_contribution, delivery_area_zone,
                    default_rate_id, allowance_sides
             FROM `{$clients_table}`
             WHERE client_type = %s AND use_legacy_billing = 1
               AND delivery_area_zone = %s AND active = 1 AND wp_user_id > 0";

        $client_rows = self::query_clients($sql, ['SDNB', $zone]);

        // Phase 1: before computing this invoice, rebuild any dirty
        // client-months for the clients in this filter (scope A: only the
        // clients on THIS invoice for THIS month).
        self::rebuild_dirty_for_invoice($start_date, $client_rows);

        // Decrypt encrypted PII fields.
        foreach ($client_rows as &$c) {
            foreach (['requisition_id', 'individual_id'] as $field) {
                if (!empty($c[$field])) {
                    $c[$field] = MealsDB_Encryption::safe_decrypt($c[$field]);
                }
            }
        }
        unset($c);

        return $client_rows;
    }

    /**
     * SDNB new-portal clients: query and pre-rebuild dirty months. No PII
     * decryption — the new-portal CSV reads no encrypted columns directly.
     * delivery_area_zone is selected so get_phase2_billing_data resolves the
     * correct urban/rural side rate for HST (LB-7); allowance_sides so it can
     * tell a two-course client (K24 ITEM 4).
     *
     * @return array Client rows (DB-side column names).
     */
    private static function collect_sdnb_new_portal_client_rows(string $start_date): array {
        $clients_table = MealsDB_DB::get_table_name(MealsDB_Tables::CLIENTS);
        $sql = "SELECT client_id, wp_user_id, first_name, last_name, client_type, sdnb_service_request_id,
                    client_contribution, default_rate_id, delivery_area_zone, allowance_sides
             FROM `{$clients_table}`
             WHERE client_type = %s AND use_legacy_billing = 0
               AND active = 1 AND wp_user_id > 0";

        $client_rows = self::query_clients($sql, ['SDNB']);

        // Phase 1: pre-rebuild dirty client-months in this filter (scope A).
        self::rebuild_dirty_for_invoice($start_date, $client_rows);

        return $client_rows;
    }

    // ------------------------------------------------------------------
    // Draft-row builders (INV-DRAFT-1 Step 5).
    //
    // These run the SAME query + phase-2 assembly the generators do, but
    // RETURN the per-client billing-row map (keyed by client_id) instead of
    // serializing. They are what INV-DRAFT-2's "Generate draft" button will
    // call, then hand to MealsDB_Invoice_Draft::create(). The rows are
    // self-contained (identity fields + phase-2 figures) so finalize can
    // serialize without re-querying.
    //
    // NOTE (half-done state, per the directive's allowance): pipeline-specific
    // finalize SERIALIZATION over these rows lands in INV-DRAFT-3 (VAC first).
    // VAC-specific extras (vet_health_card decryption for display, and — since
    // Directive 5 — the frozen side/coverage/HST rates) are added onto the
    // payload row, which is an open associative array, so those keys need no
    // schema or shape change here.
    // ------------------------------------------------------------------

    /**
     * Build the VAC per-client billing-row map for a draft.
     *
     * @param string $start_date Y-m-d (first day of billing month).
     * @param string $end_date   Y-m-d (last day). Kept for signature parity with
     *                           the sibling build_*_draft_rows() entry points and
     *                           used for the new-user check; the billing month
     *                           itself keys off $start_date.
     * @return array<int,array> client_id => phase-2 row (+ identity fields).
     */
    public static function build_vac_draft_rows($start_date, $end_date): array {
        $client_rows = self::collect_vac_client_rows($start_date);
        if (empty($client_rows)) {
            return [];
        }
        $billing_month = substr($start_date, 0, 7);
        $rows = self::get_phase2_billing_data($client_rows, $billing_month);

        // Directive 5 (2026-09-04) — the VAC billing row.
        //
        // VAC is billed mains + sides at two SEPARATE rates, with a computed HST
        // on the taxable sides and a DVA-coverage dollar ceiling (see
        // compute_vac_row_derived, the single source of truth for the figures).
        // Only bill_mains and bill_rate are operator-editable on the grid; sides,
        // sides value, HST, VAC total and the ceiling are all derived. The rates
        // (side, coverage, HST) are frozen onto each row below so the compute
        // function stays a pure rows→figures transform.
        //
        // HISTORY: before Directive 5, VAC was billed MAINS-ONLY and the HST on
        // sides was hand-entered as fold_amount / fold_hst. Those fields were
        // removed — sides are now billed directly, so a hand-entered fold would
        // be a second path to the same money. Their absence is intentional.
        //
        // The serializer (serialize_vac_csv) reads ONLY these row fields and
        // never re-queries, so the draft's edited values flow straight to the
        // output. new_user_flag is computed HERE (it depends on the billing
        // PERIOD, not "now") to keep the serializer a pure rows→string fn.
        $engine        = class_exists('MealsDB_Allocation_Engine') ? new MealsDB_Allocation_Engine() : null;
        $vac_side_rate = MealsDB_Rate_Definitions::get('vac_side');
        $vac_side_rate = is_float($vac_side_rate) ? $vac_side_rate : 0.0;
        $coverage      = MealsDB_Rate_Definitions::get('vac_per_main_coverage');
        $coverage      = is_float($coverage) ? $coverage : 0.0;
        // Directive 5: HST for VAC sides is WC-sourced, same as SDNB (LB-7). A 0
        // here means 0% HST — keep the WC standard rate configured at 15%.
        $vac_hst_rate  = self::resolve_hst_rate();

        foreach ($rows as $cid => &$row) {
            $cid_int = (int) $cid;

            // Decrypt vet_health_card for display/PDF. The draft payload is
            // encrypted at rest (encode_payload), so carrying the plaintext
            // here is consistent with the rest of the draft's PII.
            $row['vet_health_card'] = !empty($row['vet_health_card'])
                ? MealsDB_Encryption::safe_decrypt($row['vet_health_card'])
                : '';

            // U04-billing-9: get_phase2_billing_data() computes tax_cents from the
            // SDNB side rate for ANY row with taxable sides, but collect_vac_client_rows()
            // never selects delivery_area_zone — so a veteran's tax_cents is an
            // urban-SDNB-rate figure with no meaning for VAC (VAC computes its own
            // HST from the VAC side rate in compute_vac_row_derived, Directive 5).
            // serialize_vac_csv() and compute_vac_row_derived() ignore tax_cents,
            // and the VAC draft grid omits it, so zeroing it changes NO output — it
            // just stops a bogus SDNB-derived value from riding on the encrypted VAC
            // draft row for a future consumer to trust. Shape-stable (keeps the key).
            $row['tax_cents'] = 0;

            // --- Editable corrected-model fields (Step 4a) ---
            $row['bill_mains'] = (int) ($row['allocated_mains'] ?? 0);
            // bill_rate: the per-main dollar figure ON THE WIRE.
            // DECISION-GATE DEFAULT (directive INV-DRAFT-3): seeds from the
            // per-client resolved_rate (the COST rate), NOT the VAC coverage
            // ceiling. The Decision gate (cost-rate vs coverage on the wire)
            // is the one open operator question — if the operator answers
            // "seed coverage", change this single line to:
            //   $row['bill_rate'] = $coverage;
            // That is a seed change, not a re-architecture.
            $row['bill_rate'] = (float) ($row['resolved_rate'] ?? 0);

            // Directive 5 (ITEM 2): fold_amount / fold_hst are GONE. They existed
            // only because sides were unbilled; sides are now billed directly and
            // HST is computed, so keeping them would be a second path to the same
            // money (double-count risk). Their draft-grid inputs are removed too.
            //
            // Directive 5 (ITEM 1): freeze the rates onto the row so
            // compute_vac_row_derived stays a pure rows→figures function and the
            // draft is a stable point-in-time snapshot. Side rate + DVA coverage
            // come from Rate Definitions (read the rate, never hard-code); HST is
            // WC-sourced.
            $row['vac_side_rate']     = $vac_side_rate;
            $row['vac_coverage_rate'] = $coverage;
            $row['vac_hst_rate']      = $vac_hst_rate;

            // --- Informational context (reference only) ---
            // Permitted figures for the operator's reference (permitted_mains
            // also drives the DVA ceiling in compute_vac_row_derived). Computed
            // here (build time) so the serializer never re-queries.
            if ($engine !== null) {
                $permitted = $engine->calculate_permitted_for_month($cid_int, $billing_month);
                $row['info_mains_allowance'] = (int) ($permitted['permitted_mains'] ?? 0);
                $row['info_sides_allowance'] = (int) ($permitted['permitted_sides'] ?? 0);
            } else {
                $row['info_mains_allowance'] = 0;
                $row['info_sides_allowance'] = 0;
            }
            // Monthly coverage dollars — sourced from Definitions
            // (vac_per_main_coverage), NOT the dead VAC_SIDES_CONVERSION_RATE
            // or a constant. Informational only.
            $row['info_monthly_allowance_cents'] = MealsDB_Money::multiply($row['info_mains_allowance'], $coverage);
            // Side COST for reference (Definitions vac_side × allocated sides),
            // explicitly NOT part of the billed total.
            $allocated_sides = (int) ($row['allocated_tax_sides'] ?? 0) + (int) ($row['allocated_nontax_sides'] ?? 0);
            $row['info_sides_cost_cents'] = MealsDB_Money::multiply($allocated_sides, $vac_side_rate);

            $row['new_user_flag'] = self::check_new_user_flag((int) ($row['wp_user_id'] ?? 0), $start_date, $end_date) ?: 'No';
        }
        unset($row);

        return $rows;
    }

    /**
     * Build the SDNB legacy per-client billing-row map for a draft.
     *
     * @return array<int,array> client_id => phase-2 row (+ identity fields).
     */
    public static function build_sdnb_legacy_draft_rows($zone, $start_date, $end_date): array {
        $client_rows = self::collect_sdnb_legacy_client_rows($zone, $start_date);
        if (empty($client_rows)) {
            return [];
        }
        $billing_month = substr($start_date, 0, 7);
        return self::get_phase2_billing_data($client_rows, $billing_month);
    }

    /**
     * Build the SDNB new-portal per-client billing-row map for a draft.
     *
     * @return array<int,array> client_id => phase-2 row (+ identity fields).
     */
    public static function build_sdnb_new_portal_draft_rows($start_date, $end_date): array {
        $client_rows = self::collect_sdnb_new_portal_client_rows($start_date);
        if (empty($client_rows)) {
            return [];
        }
        $billing_month = substr($start_date, 0, 7);
        $rows = self::get_phase2_billing_data($client_rows, $billing_month);
        // K24 ITEM 4: the units the portal CSV bills, frozen on the row (and
        // editable on the draft grid's "Units" column). billed_meals() is the
        // one rule: max(mains, sides) for a two-course client, else mains.
        foreach ($rows as &$row) {
            $row['bill_units'] = self::billed_meals($row);
        }
        unset($row);
        return $rows;
    }

    /**
     * Pure serializer for the SDNB legacy zone-based CSV (INV-DRAFT-3 Step 1).
     *
     * Takes phase-2 rows (from build_sdnb_legacy_draft_rows OR a draft's
     * edited `current`) plus invoice context; returns the CSV string. NO DB
     * access, NO finalize_month — output is byte-identical to the
     * pre-refactor generate_sdnb_legacy for the same rows with no edits
     * (characterization test T-A1). The merged phase-2 row carries every
     * client identity field, so it doubles as the 'client' sub-array
     * split_into_invoice_lines expects.
     *
     * @param array<int|string,array> $rows phase-2 rows keyed by client_id.
     * @param array                   $ctx  ['zone','start_date','end_date'].
     */
    public static function serialize_sdnb_legacy(array $rows, array $ctx): string {
        $zone       = (string) ($ctx['zone'] ?? 'M');
        $start_date = (string) ($ctx['start_date'] ?? '');
        $end_date   = (string) ($ctx['end_date'] ?? '');

        // Get service center info
        $service_center = isset(self::$service_centers[$zone]) ? self::$service_centers[$zone] : self::$service_centers['M'];

        // Format invoice number: "2025 Jan 31 M". $end_date is a user-typed
        // Y-m-d string, so parse it in the site timezone rather than the
        // server default (which on some hosts is UTC and can shift the
        // label across the midnight boundary).
        $site_tz = self::site_tz();
        try {
            $end_date_obj = new DateTime($end_date, $site_tz);
        } catch (Exception $e) {
            $end_date_obj = new DateTime('now', $site_tz);
        }
        $invoice_number = $end_date_obj->format('Y M d') . ' ' . $zone;

        // Pre-compute duplicate individual_id counts for error checking
        // (over ALL rows handed in, matching the pre-refactor pass over
        // every queried client_row).
        $sdnb_duplicate_counts = [];
        foreach ($rows as $c) {
            $idx = is_array($c) ? ($c['individual_id_index'] ?? '') : '';
            if ($idx !== '') {
                if (!isset($sdnb_duplicate_counts[$idx])) {
                    $sdnb_duplicate_counts[$idx] = 0;
                }
                $sdnb_duplicate_counts[$idx]++;
            }
        }

        // Adapt phase-2 rows into the shape split_into_invoice_lines expects
        // via the SHARED adapter (also used by the draft grid's
        // recompute_sdnb_legacy_lines — directive INVOICE-DRAFT-SPREADSHEET
        // SDNB scope 3a). adapt_sdnb_legacy_row returns null for a zero-mains
        // row (no allocation this month → no line). bill_sides is derived from
        // tax+nontax there; this is a no-op for generated data (the ledger
        // writes sides_count = tax + nontax) and keeps an edited side count
        // consistent with the line-1 gate.
        $invoice_rows = [];
        foreach ($rows as $b) {
            if (!is_array($b)) {
                continue;
            }
            $adapted = self::adapt_sdnb_legacy_row($b);
            if ($adapted !== null) {
                $invoice_rows[] = $adapted;
            }
        }

        // Apply two-line splits to get final invoice lines.
        $all_invoice_lines = [];
        foreach ($invoice_rows as $row) {
            $client = $row['client'];
            $error_string  = self::validate_client_row($client, 'SDNB', $sdnb_duplicate_counts, 2);
            $new_user_flag = self::check_new_user_flag((int) ($client['wp_user_id'] ?? 0), $start_date, $end_date);

            $lines = self::split_into_invoice_lines($row);
            foreach ($lines as $line) {
                $line['errors']        = $error_string;
                $line['new_user_flag'] = $new_user_flag;
                $all_invoice_lines[]   = $line;
            }
        }

        // Accumulate totals for header, in integer cents.
        // Summing many rounded floats drifts; the header total must agree
        // with the penny-exact sum of every line's (basic + tax − contribution).
        $total_invoice_amount_cents = 0;
        $total_tax_amount_cents     = 0;
        foreach ($all_invoice_lines as $line) {
            $line_total_cents = $line['basic_cost_cents'] + $line['tax_cents'] - $line['client_contribution_cents'];
            $total_invoice_amount_cents += $line_total_cents;
            $total_tax_amount_cents     += $line['tax_cents'];
        }

        // Build CSV content.
        $csv = [];

        // Row 1: Blank row with commas (unchanged from current implementation)
        $csv[] = str_repeat(',', 99);

        // Row 3: Header with version (unchanged)
        //
        // The four top-of-file rows below were previously concatenated
        // with implode(',', $rowN). That broke on any value containing
        // a comma (notably the service-centre addresses with street
        // names like "770 Main Street Assumption PL., 5th Floor,
        // Moncton NB E1C 8R3") — the row's cells silently shifted right
        // and misaligned every downstream column. Routing through
        // MealsDB_CSV::row() fixes the RFC-4180 quoting AND
        // neutralises formula-injection triggers in the same pass.
        $row3 = array_fill(0, 100, '');
        $row3[0] = '1';
        $row3[1] = 'Social Development';
        $row3[5] = 'Electronic Invoice Datasheet';
        $row3[9] = 'version 36e';
        $csv[] = MealsDB_CSV::row($row3);

        // Row 4: Invoice metadata header row (unchanged from current)
        $row4 = array_fill(0, 100, '');
        $row4[0] = '1';
        $row4[1] = 'Invoice No.';
        $row4[2] = 'Vendor No.';
        $row4[3] = 'Vendor Name';
        $row4[5] = 'Vendor Address';
        $row4[6] = 'Service Center No';
        $row4[7] = 'Service Center Name';
        $row4[10] = 'Service Center Address';
        $row4[12] = 'Billing Period Start Date';
        $row4[13] = 'Billing Period End Date';
        $row4[14] = 'Tax Indicator';
        $row4[15] = 'HST / GST #';
        $row4[16] = 'Tax Amount';
        $row4[17] = 'Total Invoice Amount';
        $row4[18] = 'Contact Person';
        $row4[20] = 'Contact Area Code';
        $row4[21] = 'Contact Phone No.';
        $row4[22] = 'Contact E-mail';
        $row4[23] = '# of Invoice Lines';
        $csv[] = MealsDB_CSV::row($row4);

        // Row 5: Invoice metadata values (unchanged structure, updated totals)
        $row5 = array_fill(0, 100, '');
        $row5[0] = '2';
        $row5[1] = $invoice_number;
        $row5[2] = self::VENDOR_NUMBER;
        $row5[3] = self::VENDOR_NAME;
        $row5[5] = self::VENDOR_ADDRESS;
        $row5[6] = $service_center['number'];
        $row5[7] = $service_center['name'];
        $row5[10] = $service_center['address'];
        $row5[12] = str_replace('-', '', $start_date);
        $row5[13] = str_replace('-', '', $end_date);
        $row5[14] = 'Full';
        $row5[15] = self::HST_NUMBER;
        $row5[16] = MealsDB_Money::format($total_tax_amount_cents);
        $row5[17] = MealsDB_Money::format($total_invoice_amount_cents);
        $row5[18] = self::CONTACT_PERSON;
        $row5[20] = self::CONTACT_AREA_CODE;
        $row5[21] = self::CONTACT_PHONE;
        $row5[22] = self::CONTACT_EMAIL;
        $row5[23] = count($all_invoice_lines);
        $row5[24] = 'F';
        $csv[] = MealsDB_CSV::row($row5);

        // Row 6: Column headers for data rows (unchanged)
        $row6 = array_fill(0, 100, '');
        $row6[0] = '1';
        $row6[1] = 'Service Id';
        $row6[2] = 'Requisition Id';
        $row6[3] = 'Individual Id';
        $row6[4] = 'Client Last Name';
        $row6[5] = 'Client First Name';
        $row6[6] = 'No. of Units';
        $row6[7] = 'Unit Type';
        $row6[8] = 'Rate';
        $row6[9] = 'Basic Cost';
        $row6[10] = 'Total Kilometers - (transportation - home support)';
        $row6[11] = 'Other Cost (transportation - home support)';
        $row6[12] = 'Total Kilometers (transportation - family support worker)';
        $row6[13] = 'Other Cost (transportation - family support worker)';
        $row6[14] = 'Other Cost (transportation - medical)';
        $row6[15] = 'Other Cost (transportation - daycare)';
        $row6[16] = 'Other Cost (transportation - other)';
        $row6[17] = 'Other Cost (meals)';
        $row6[18] = 'Other Cost (sundry)';
        $row6[19] = 'Other Cost  (admin fees)';
        $row6[20] = 'Other Cost (lodging)';
        $row6[21] = 'Other Cost (recreation)';
        $row6[22] = 'Other Cost (parking)';
        $row6[23] = 'Client Contribution';
        $row6[24] = 'Dept. Cost';
        $row6[25] = 'Mileage Cost Indicator';
        $row6[26] = 'Mileage Cost';
        $row6[27] = 'Stat Holiday Units';
        $row6[28] = 'Stat. Holiday Amt';
        $row6[29] = 'Shift Diff. Units';
        $row6[30] = 'Shift Diff. Rate';
        $row6[31] = 'Shift Diff. Cost';
        $row6[32] = 'Shift Diff. Stat Holiday Units';
        $row6[33] = 'Shift Diff. Stat Holiday Cost';
        $row6[34] = 'Tax';
        $row6[35] = 'Total Invoice Line Cost';
        $csv[] = MealsDB_CSV::row($row6);

        // Data rows — one per invoice line.
        foreach ($all_invoice_lines as $line) {
            $basic_cost_cents  = (int) $line['basic_cost_cents'];
            $tax_cents         = (int) $line['tax_cents'];
            $contribution_cents = (int) $line['client_contribution_cents'];
            $total_line_cost_cents = $basic_cost_cents + $tax_cents - $contribution_cents;

            $row = array_fill(0, 100, '');
            $row[0]  = '3';
            $row[1]  = $line['service_id'] ?: '356029';
            $row[2]  = $line['requisition_id'] ?: '';
            $row[3]  = $line['individual_id'] ?: '';
            $row[4]  = $line['last_name'] ?: '';
            $row[5]  = $line['first_name'] ?: '';
            $row[6]  = number_format($line['units'], 2, '.', '');
            $row[7]  = 'Meal';
            $row[8]  = number_format($line['rate'], 2, '.', '');
            $row[9]  = MealsDB_Money::format($basic_cost_cents);
            $row[23] = MealsDB_Money::format($contribution_cents);
            // Dept. Cost (col 25 in the spec / row[24] zero-indexed) is
            // Basic Cost minus Client Contribution — what the department
            // (government) pays. Confirmed against Janet's Jan 2025 Moncton
            // submission (Brammah: basic 366.50, contrib 10.24, dept 356.26).
            $row[24] = MealsDB_Money::format($basic_cost_cents - $contribution_cents);
            $row[27] = number_format(0, 2, '.', '');
            $row[30] = number_format(0, 2, '.', '');
            $row[33] = number_format(0, 2, '.', '');
            $row[34] = MealsDB_Money::format($tax_cents);
            $row[35] = MealsDB_Money::format($total_line_cost_cents);
            $row[36] = 'I';
            $csv[] = MealsDB_CSV::row($row);
        }

        return implode("\n", $csv);
    }

    /**
     * The "No. Of Units" the new-portal CSV bills for one row (K24 ITEM 4):
     * bill_units when the row has it (set at build time from billed_meals(),
     * operator-editable on the grid), else allocated_mains — a draft row
     * generated before K24 has no bill_units and serializes exactly as
     * before. Shared by serialize_sdnb_new_portal and draft_grand_total_cents
     * so the ledger charge equals the CSV.
     */
    private static function sdnb_new_portal_units(array $b): int {
        return array_key_exists('bill_units', $b)
            ? (int) $b['bill_units']
            : (int) ($b['allocated_mains'] ?? 0);
    }

    /**
     * Pure serializer for the SDNB new-portal CSV (INV-DRAFT-3 Step 1).
     * Takes phase-2 rows (build or a draft's edited `current`) → CSV string.
     * NO DB access, NO finalize — byte-identical to the pre-refactor output
     * for the same rows (characterization test T-A2).
     *
     * @param array<int|string,array> $rows phase-2 rows keyed by client_id.
     */
    public static function serialize_sdnb_new_portal(array $rows): string {
        $csv = [];

        // Header row — 18 columns, matches Janet's Nov 2025 submission.
        $csv[] = 'Service Confirmation Item Id,Product Name,Service Request Id,Client Name,No. Of Units,Unit Type,Rate,Kilometres,Kilometre Rate,Other Cost (transportation),Other Cost (meals),Other Cost (sundry),Other Cost (admin fees),Other Cost (recreation),Other Cost (parking),Client Contribution,Stat Holiday Units,Tax';

        // Sort rows by name for stable output. The merged phase-2 row carries
        // first_name/last_name, so we sort the row VALUES directly (keys are
        // client_id and are irrelevant to serialization order).
        $list = array_values($rows);
        usort($list, function ($a, $b) {
            $na = strtoupper((($a['first_name'] ?? '') . ' ' . ($a['last_name'] ?? '')));
            $nb = strtoupper((($b['first_name'] ?? '') . ' ' . ($b['last_name'] ?? '')));
            return strcmp($na, $nb);
        });

        foreach ($list as $b) {
            if (!is_array($b)) {
                continue;
            }
            $units = self::sdnb_new_portal_units($b);
            if ($units <= 0) {
                continue; // Skip zero-meal rows; nothing to bill.
            }

            $client_name = strtoupper($b['first_name'] ?? '') . ' ' . strtoupper($b['last_name'] ?? '');

            // The new-portal CSV has no Total column — the portal computes
            // the total from Units, Rate, Contribution, Tax. The plugin
            // emits those four as separate fields and lets the portal do
            // the math. (Confirmed against Janet's Nov 2025 submission.)
            $csv[] = MealsDB_CSV::row([
                '', // Service Confirmation Item Id — assigned by the SDNB portal on upload, left blank.
                'Meal Services - Services de repas',
                $b['sdnb_service_request_id'] ?? '',
                $client_name,
                $units,
                'Meal',
                number_format((float) ($b['resolved_rate'] ?? 0), 2, '.', ''),
                '', // Kilometres
                '', // Kilometre Rate
                '', // Other Cost (transportation)
                '', // Other Cost (meals)
                '', // Other Cost (sundry)
                '', // Other Cost (admin fees)
                '', // Other Cost (recreation)
                '', // Other Cost (parking)
                (int) ($b['contribution_cents'] ?? 0) > 0 ? MealsDB_Money::format((int) $b['contribution_cents']) : '',
                '', // Stat Holiday Units
                (int) ($b['tax_cents'] ?? 0) > 0 ? MealsDB_Money::format((int) $b['tax_cents']) : '0',
            ]);
        }

        return implode("\n", $csv);
    }

    /**
     * Pure serializer for the VAC data CSV (INV-DRAFT-3 Steps 1 + 4b).
     *
     * Takes VAC draft rows (from build_vac_draft_rows OR a draft's edited
     * `current`) → 37-column CSV string. NO DB access, NO finalize, NO
     * re-derivation: it serializes EXACTLY the fields on the rows, so Janet's
     * grid edits (bill_mains, bill_rate) flow straight to output.
     *
     * THE VAC MODEL (Directive 5): VAC is billed mains + sides at two separate
     * rates, with a computed HST and a DVA-coverage dollar ceiling:
     *     vac_total = (bill_mains × bill_rate) + (sides × side_rate)
     *                 + (taxable_sides × side_rate × hst_rate)
     * (see compute_vac_row_derived — the single source for the figures). Before
     * Directive 5 VAC was mains-only and the side HST was hand-entered as
     * fold_amount / fold_hst; those fields were removed.
     *
     * COLUMN LAYOUT: positions 0-35 are the legacy 36-column Blue Cross layout
     * and are LOAD-BEARING — the VAC PDF renderer (serialize_vac_pdf_from_csv →
     * build_vac_pdf_html) maps positionally onto indices
     * 0-6 (identity), 11 (Bill Mains = meal count), 32 (Bill HST = computed HST),
     * 33 (New Total = vac_total). DO NOT reorder or remove a column before
     * index 33 or the PDF stamps the wrong cells. The appended index 36 carries
     * the billed sides value (was "Fold Amount"), keeping the column COUNT — and
     * thus the PDF contract — unchanged.
     *
     * @param array<int|string,array> $rows VAC draft rows keyed by client_id.
     */
    /**
     * Derive the VAC per-row money figures from a stored `current` row.
     *
     * SINGLE SOURCE OF TRUTH for VAC derivation (directive
     * INVOICE-DRAFT-SPREADSHEET 3a): both serialize_vac_csv (finalize) and the
     * draft grid (render + live recompute over the edit endpoint) call THIS
     * function, so what Janet sees on the grid is byte-for-byte what finalize
     * emits. Never reimplement this math in JavaScript.
     *
     * VAC is billed mains + sides at two separate rates (Directive 5), with a
     * computed HST on the taxable sides and a DVA-coverage dollar ceiling. The
     * side rate, coverage rate and HST rate are read from the row (frozen there
     * at build time). bill_mains / bill_rate fall back to allocated_mains /
     * resolved_rate so a bare phase-2 row (no bill_* yet) still derives
     * correctly. (The old hand-entered fold_amount / fold_hst inputs were
     * removed by Directive 5 — sides are billed directly now.)
     *
     * @param array $row A VAC `current` row (build_vac_draft_rows shape).
     * @return array{vet_mains_cost_cents:int, vac_total_cents:int,
     *               remaining_sides:int, allowance_remaining_cents:int}
     */
    public static function compute_vac_row_derived(array $row): array {
        // Directive 5: VAC is now billed mains + sides, with a computed HST and a
        // DVA-coverage dollar ceiling. The old fold_amount/fold_hst hand-entered
        // fields are GONE — sides are billed directly (they existed only because
        // sides were previously unbilled).
        $bill_rate    = (float) ($row['bill_rate'] ?? ($row['resolved_rate'] ?? 0));
        $bill_mains   = (int) ($row['bill_mains'] ?? ($row['allocated_mains'] ?? 0));
        $tax_sides    = (int) ($row['allocated_tax_sides'] ?? 0);
        $nontax_sides = (int) ($row['allocated_nontax_sides'] ?? 0);
        $total_sides  = $tax_sides + $nontax_sides;

        // Rates are frozen onto the row at draft-build time (build_vac_draft_rows)
        // so this stays a pure rows→figures function: the side rate and DVA
        // coverage come from Rate Definitions; the HST rate is WC-sourced
        // (resolve_hst_rate), consistent with SDNB and the LB-7 decision.
        $side_rate       = (float) ($row['vac_side_rate'] ?? 0);
        $coverage_rate   = (float) ($row['vac_coverage_rate'] ?? 0);
        $hst_rate        = (float) ($row['vac_hst_rate'] ?? 0);
        $permitted_mains = (int) ($row['info_mains_allowance'] ?? 0);

        // Total value = (mains × main rate) + (sides × side rate). Two rates,
        // applied separately — never a blended rate.
        $mains_value_cents = MealsDB_Money::multiply($bill_mains, $bill_rate);
        $sides_value_cents = MealsDB_Money::multiply($total_sides, $side_rate);

        // HST = taxable sides × side rate × HST rate. Non-taxable sides and
        // mains are never taxed.
        $tax_sides_value_cents = MealsDB_Money::multiply($tax_sides, $side_rate);
        $hst_cents             = MealsDB_Money::percent_of($tax_sides_value_cents, $hst_rate);

        $vac_total_cents = $mains_value_cents + $sides_value_cents + $hst_cents;

        // Dollar ceiling = permitted_mains × DVA coverage rate ($11.14) — the
        // COVERAGE rate, not the $9.50 billing rate. The whole invoice (mains
        // value + sides value + HST) must not exceed it; when it does the client
        // is flagged and finalization is blocked (enforced in the finalize path).
        $ceiling_cents = MealsDB_Money::multiply($permitted_mains, $coverage_rate);
        $over_ceiling  = ($ceiling_cents > 0 && $vac_total_cents > $ceiling_cents);

        return [
            // Kept keys (grid + serializer already read these).
            'vet_mains_cost_cents'      => $mains_value_cents,
            'vac_total_cents'           => $vac_total_cents,
            'remaining_sides'           => max(0, (int) ($row['info_sides_allowance'] ?? 0) - $total_sides),
            'allowance_remaining_cents' => max(0, $ceiling_cents - $vac_total_cents),
            // New Directive 5 figures.
            'sides_value_cents'         => $sides_value_cents,
            'hst_cents'                 => $hst_cents,
            'total_items'               => $bill_mains + $total_sides,
            'billed_sides'              => $total_sides,
            'taxable_sides'             => $tax_sides,
            'ceiling_cents'             => $ceiling_cents,
            'over_ceiling'              => $over_ceiling,
        ];
    }

    public static function serialize_vac_csv(array $rows): string {
        // Pre-compute duplicate individual_id counts (over ALL rows handed in).
        $vet_duplicate_counts = [];
        foreach ($rows as $c) {
            $idx = is_array($c) ? ($c['individual_id_index'] ?? '') : '';
            if ($idx !== '') {
                if (!isset($vet_duplicate_counts[$idx])) {
                    $vet_duplicate_counts[$idx] = 0;
                }
                $vet_duplicate_counts[$idx]++;
            }
        }

        // Sort by last_name, first_name (stable output). Sort the row VALUES;
        // the client_id keys are irrelevant to serialization order.
        $list = array_values($rows);
        usort($list, function ($a, $b) {
            $cmp = strcmp((string) ($a['last_name'] ?? ''), (string) ($b['last_name'] ?? ''));
            return $cmp !== 0 ? $cmp : strcmp((string) ($a['first_name'] ?? ''), (string) ($b['first_name'] ?? ''));
        });

        $csv = [];

        // Header — 36 legacy columns + appended "Bill Sides Value" (37th).
        // Directive 5: column 32 "Bill HST" now carries the COMPUTED HST (was the
        // hand-entered fold_hst); the 37th column carries the billed sides value
        // (was "Fold Amount"). Column COUNT is unchanged so the PDF renderer's
        // positional parsing is unaffected.
        $csv[] = 'K#,Client Last Name,Client First Name,Billing Address 1,Billing City,Billing Postcode,Billing Phone,Unit Type,Rate,Mains Ordered,Mains Allowance,Bill Mains,BNM Mains,Sides Ordered,Sides Allowance,Desserts,Muffin,Total Tax Sides Ordered,Bill Tax Sides,Overage Tax Sides,Remaining Sides,Cereal,Soup,Total Non-Tax Sides Ordered,Bill Non-Taxable Sides,Overage Non Taxable Sides,Bill Sides,Service,Monthly Allowance,Vet Mains Cost,Allowance Remaining,Sides Cost (Info Only),Bill HST,New Total,Errors,New User flag,Bill Sides Value';

        foreach ($list as $vet) {
            if (!is_array($vet)) {
                continue;
            }

            // vet_health_card was decrypted at build time (build_vac_draft_rows);
            // safe_decrypt again would be a no-op on plaintext, but read it as-is.
            $health_card      = (string) ($vet['vet_health_card'] ?? '');
            $billing_address  = trim((string) ($vet['street_name'] ?? ''));
            $billing_city     = $vet['city'] ?? '';
            $billing_postcode = $vet['postal_code'] ?? '';
            // K20: a placeholder phone (fewer than 7 digits, e.g. `-`, `n/a`)
            // exports as blank, not as junk in the government CSV. A bare `0`
            // was already blanked by accident — `'0' ?: ''` is '' because PHP
            // treats the string '0' as falsy — but no other placeholder was.
            // The guard makes the rule explicit and shared with slips/orders.
            // Operator decision 2026-11-02: blank, not `0`.
            $billing_phone    = MealsDB_Phone::dialable_or_empty((string) ($vet['client_phone_1'] ?? ''));
            $service          = strtolower((string) ($vet['requisition_period'] ?? '') ?: 'week');

            // The two operator-editable billing fields on the grid (Directive 5:
            // sides/HST/ceiling are derived, not edited).
            $bill_rate              = (float) ($vet['bill_rate'] ?? ($vet['resolved_rate'] ?? 0));
            $bill_mains             = (int) ($vet['bill_mains'] ?? ($vet['allocated_mains'] ?? 0));
            $allocated_mains        = (int) ($vet['allocated_mains'] ?? 0);
            $allocated_tax_sides    = (int) ($vet['allocated_tax_sides'] ?? 0);
            $allocated_nontax_sides = (int) ($vet['allocated_nontax_sides'] ?? 0);
            $allocated_sides        = $allocated_tax_sides + $allocated_nontax_sides;

            // Derived money — the SINGLE source of truth shared with the draft
            // grid. Directive 5: vac_total is now mains value + sides value +
            // computed HST; the old fold fields are gone.
            $derived                   = self::compute_vac_row_derived($vet);
            $vet_mains_cost_cents      = $derived['vet_mains_cost_cents'];
            $vac_total_cents           = $derived['vac_total_cents'];
            $remaining_sides           = $derived['remaining_sides'];
            $allowance_remaining_cents = $derived['allowance_remaining_cents'];
            $hst_cents                 = $derived['hst_cents'];
            $sides_value_cents         = $derived['sides_value_cents'];

            // Informational figures — reference only, NEVER summed into the total.
            $mains_allowance         = (int) ($vet['info_mains_allowance'] ?? 0);
            $sides_allowance         = (int) ($vet['info_sides_allowance'] ?? 0);
            $monthly_allowance_cents = (int) ($vet['info_monthly_allowance_cents'] ?? 0);
            $info_sides_cost_cents   = (int) ($vet['info_sides_cost_cents'] ?? 0);

            $errors        = self::validate_client_row($vet, 'Veteran', $vet_duplicate_counts, 1);
            $new_user_flag = (string) ($vet['new_user_flag'] ?? 'No');

            $csv[] = MealsDB_CSV::row([
                $health_card,                                      // 0  K#
                $vet['last_name'] ?? '',                           // 1  Last Name
                $vet['first_name'] ?? '',                          // 2  First Name
                $billing_address, // MealsDB_CSV::cell() quotes embedded commas. // 3 Address
                $billing_city ?: '',                               // 4  City
                $billing_postcode ?: '',                           // 5  Postcode
                $billing_phone ?: '',                              // 6  Phone
                'Meal',                                            // 7  Unit Type
                number_format($bill_rate, 2, '.', ''),             // 8  Rate (bill_rate, on the wire)
                $allocated_mains,                                  // 9  Mains Ordered
                $mains_allowance,                                  // 10 Mains Allowance (info)
                $bill_mains,                                       // 11 Bill Mains  ← PDF: meal count
                0,                                                 // 12 BNM Mains
                $allocated_sides,                                  // 13 Sides Ordered (info)
                $sides_allowance,                                  // 14 Sides Allowance (info)
                0,                                                 // 15 Desserts
                0,                                                 // 16 Muffin
                $allocated_tax_sides,                              // 17 Total Tax Sides Ordered (info)
                $allocated_tax_sides,                              // 18 Bill Tax Sides (info — not billed)
                0,                                                 // 19 Overage Tax Sides
                $remaining_sides,                                  // 20 Remaining Sides (info)
                0,                                                 // 21 Cereal
                $allocated_nontax_sides,                           // 22 Soup
                $allocated_nontax_sides,                           // 23 Total Non-Tax Sides Ordered (info)
                $allocated_nontax_sides,                           // 24 Bill Non-Taxable Sides (info — not billed)
                0,                                                 // 25 Overage Non Taxable Sides
                $allocated_sides,                                  // 26 Bill Sides (info — not billed)
                $service,                                          // 27 Service
                MealsDB_Money::format($monthly_allowance_cents),   // 28 Monthly Allowance (info, Definitions coverage)
                MealsDB_Money::format($vet_mains_cost_cents),       // 29 Vet Mains Cost = bill_mains × bill_rate
                MealsDB_Money::format($allowance_remaining_cents),  // 30 Allowance Remaining (info)
                MealsDB_Money::format($info_sides_cost_cents),      // 31 Sides Cost (INFO — allocated sides × side rate)
                MealsDB_Money::format($hst_cents),                  // 32 Bill HST = computed HST ← PDF: "(includes HST)"
                MealsDB_Money::format($vac_total_cents),            // 33 New Total = mains + sides + HST ← PDF: total
                $errors,                                           // 34 Errors
                $new_user_flag,                                    // 35 New User flag
                MealsDB_Money::format($sides_value_cents),          // 36 Bill Sides Value (appended — auditable)
            ]);
        }

        return implode("\n", $csv);
    }

    /**
     * Render a VAC reimbursement PDF from an already-built VAC data CSV
     * (INV-DRAFT-3 Step 2). PURE renderer: it parses the CSV and stamps each
     * row onto the Blue Cross form — it does NOT query the DB or regenerate
     * the data. Called by the draft-finalize path (the draft's edited CSV),
     * so the bytes a finalized draft yields are exactly the bytes Janet
     * reviewed.
     *
     * The signature date stamped on the form (date of service / signature) is
     * the billing-period END — passed in rather than re-derived, since the
     * CSV itself carries no per-invoice date.
     *
     * @param string $csv_content The VAC data CSV (serialize_vac_csv output).
     * @param string $end_date    YYYY-MM-DD billing-period end (stamped date).
     * @return string PDF bytes ('' when there is nothing to render).
     */
    public static function serialize_vac_pdf_from_csv(string $csv_content, string $end_date): string {
        if (!class_exists('Dompdf\\Dompdf')) {
            throw new RuntimeException(
                'DomPDF is not available — run `composer install` in the meals-db plugin directory.'
            );
        }

        // Date-of-service / signature date in DD/MM/YY format (same as the
        // pre-printed form expects).
        $site_tz = self::site_tz();
        try {
            $end_date_obj = new DateTime($end_date, $site_tz);
        } catch (Exception $e) {
            $end_date_obj = new DateTime('now', $site_tz);
        }
        $formatted_date = $end_date_obj->format('d/m/y');

        // Parse the CSV back into rows. Stage 2 is a pure renderer — the same
        // CSV the operator can download is what feeds the PDF.
        $lines = explode("\n", $csv_content);
        if (!empty($lines)) {
            array_shift($lines); // drop header
        }

        // Background-image path. dompdf chroot constrains where the renderer
        // can read files from; the image MUST live under MEALS_DB_PLUGIN_DIR.
        $plugin_dir = defined('MEALS_DB_PLUGIN_DIR') ? MEALS_DB_PLUGIN_DIR : (dirname(__DIR__, 2) . '/');
        $bg_path    = $plugin_dir . 'assets/images/vac-blue-cross-form.jpg';
        if (!file_exists($bg_path)) {
            throw new RuntimeException(
                'VAC form background image not found at ' . $bg_path
            );
        }

        // Parse the CSV lines into structured rows; the HTML builder is
        // testable independently of dompdf and the database.
        $data_rows = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') { continue; }
            // Explicit delimiter/enclosure/escape: PHP 8.4 deprecates calling
            // str_getcsv() without $escape. These are the historical defaults,
            // so parsing is unchanged.
            $data = str_getcsv($line, ',', '"', '\\');
            if (count($data) < 34) { continue; }
            $data_rows[] = $data;
        }
        if (empty($data_rows)) {
            return ''; // nothing to render
        }

        $bg_url = 'file://' . $bg_path;
        $html   = self::build_vac_pdf_html($data_rows, $formatted_date, $bg_url);

        $options = new \Dompdf\Options();
        $options->set('isHtml5ParserEnabled', true);
        // The background-image url uses file:// — dompdf requires either
        // isRemoteEnabled or a chroot that includes the file path. The
        // image lives under MEALS_DB_PLUGIN_DIR; chroot to that dir lets
        // dompdf read it without permitting arbitrary remote fetches.
        $options->set('isRemoteEnabled', false);
        $options->set('chroot', $plugin_dir);

        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper([0, 0, 612, 1008], 'portrait'); // Legal: 8.5" x 14"
        $dompdf->render();

        $output = $dompdf->output();
        return is_string($output) ? $output : '';
    }

    /**
     * Build the multi-page HTML document that dompdf renders into the VAC
     * PDF. Extracted from the VAC PDF render path (serialize_vac_pdf_from_csv)
     * so it can be tested without touching the DB or dompdf.
     *
     * Field coordinates are in Legal points (612 wide x 1008 tall), sourced
     * verbatim from the legacy print.php positions array — the background
     * image is the same 2550x4200 px scan it was calibrated against.
     *
     * FPDF::Text(x, y) anchors text at the BASELINE. dompdf positions an
     * absolutely-positioned element by its TOP edge. We translate by
     * subtracting ~font_pt * 0.85 (approximate Helvetica ascent) so the
     * visible glyphs land in the same place the legacy generator placed
     * them.
     *
     * @param array<int, array<int, string>> $data_rows Parsed CSV rows.
     * @param string                          $formatted_date DD/MM/YY.
     * @param string                          $bg_url file:// URL of the
     *                                                Blue Cross form image.
     */
    public static function build_vac_pdf_html(array $data_rows, string $formatted_date, string $bg_url): string {
        $coords = [
            'fullname'   => ['x' => 90,  'y' => 743, 'font_pt' => 12],
            'knumber'    => ['x' => 270, 'y' => 761, 'font_pt' => 12],
            'address'    => ['x' => 110, 'y' => 785, 'font_pt' => 12],
            'city'       => ['x' => 380, 'y' => 785, 'font_pt' => 12],
            'province'   => ['x' => 75,  'y' => 809, 'font_pt' => 12],
            'postal'     => ['x' => 275, 'y' => 808, 'font_pt' => 12],
            'telephone'  => ['x' => 463, 'y' => 809, 'font_pt' => 12],
            'meals'      => ['x' => 320, 'y' => 450, 'font_pt' => 14],
            'hst'        => ['x' => 360, 'y' => 490, 'font_pt' => 12],
            'report_dt'  => ['x' => 130, 'y' => 429, 'font_pt' => 14],
            'total'      => ['x' => 508, 'y' => 697, 'font_pt' => 12],
            'second_dt'  => ['x' => 483, 'y' => 909, 'font_pt' => 12],
        ];

        $html  = '<!DOCTYPE html><html><head><meta charset="UTF-8">';
        $html .= '<style>
            @page { size: 612pt 1008pt; margin: 0; }
            body  { margin: 0; padding: 0; font-family: Helvetica, Arial, sans-serif; }
            .vac-page {
                position: relative;
                width: 612pt;
                height: 1008pt;
                page-break-after: always;
                background-image: url("' . self::h($bg_url) . '");
                background-size: 612pt 1008pt;
                background-repeat: no-repeat;
                background-position: 0 0;
            }
            .vac-page:last-child { page-break-after: auto; }
            .vac-field { position: absolute; line-height: 1; }
        </style></head><body>';

        foreach ($data_rows as $data) {
            // Column mapping (phase-2 VAC CSV, same indices as legacy print.php):
            $full_name = trim(($data[2] ?? '') . ' ' . ($data[1] ?? '')); // First Last
            $knumber   = $data[0]  ?? '';
            $address   = $data[3]  ?? '';
            $city      = $data[4]  ?? '';
            $postal    = $data[5]  ?? '';
            $phone     = $data[6]  ?? '';
            $meals     = $data[11] ?? '0';
            $hst_amt   = number_format((float) ($data[32] ?? 0), 2, '.', '');
            $total_amt = '$' . number_format((float) ($data[33] ?? 0), 2, '.', '');

            $fields = [
                ['key' => 'fullname',  'text' => $full_name],
                ['key' => 'knumber',   'text' => $knumber],
                ['key' => 'address',   'text' => $address],
                ['key' => 'city',      'text' => $city],
                ['key' => 'province',  'text' => 'NB'],
                ['key' => 'postal',    'text' => $postal],
                ['key' => 'telephone', 'text' => $phone],
                ['key' => 'meals',     'text' => (string) $meals],
                ['key' => 'hst',       'text' => $hst_amt],
                ['key' => 'report_dt', 'text' => $formatted_date],
                ['key' => 'total',     'text' => $total_amt],
                ['key' => 'second_dt', 'text' => $formatted_date],
            ];

            $html .= '<div class="vac-page">';
            foreach ($fields as $f) {
                $c    = $coords[$f['key']];
                $top  = $c['y'] - ($c['font_pt'] * 0.85);
                $html .= sprintf(
                    '<span class="vac-field" style="left:%spt;top:%spt;font-size:%spt;">%s</span>',
                    self::h((string) $c['x']),
                    self::h((string) $top),
                    self::h((string) $c['font_pt']),
                    self::h((string) $f['text'])
                );
            }
            $html .= '</div>';
        }
        $html .= '</body></html>';
        return $html;
    }

    /**
     * HTML-escape helper for the dompdf templating.
     */
    private static function h(string $s): string {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }



    /**
     * Get WooCommerce product IDs for fee line items (contribution and delivery fee).
     *
     * @return array{client_contribution: int, delivery_fee: int}
     */
    public static function get_fee_product_ids(): array {
        $defaults = MealsDB_Operational_Constants::default_fee_product_ids();

        $saved = get_option('mealsdb_fee_product_ids', []);
        if (!is_array($saved)) {
            $saved = [];
        }

        return [
            'client_contribution' => (int) ($saved['client_contribution'] ?? $defaults['client_contribution']),
            'delivery_fee'        => (int) ($saved['delivery_fee'] ?? $defaults['delivery_fee']),
        ];
    }


}
