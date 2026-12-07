/**
 * Packing Slips batch UI (directive 06).
 *
 * Drives the history table rendered by MealsDB_Slip_Batch_Page: generate a
 * batch, generate its weekend runs, and cancel either. All state is server-side (the meals_slip_batches
 * table); this is a thin view over it. Downloads are plain GET links rendered
 * server-side, so this file only handles the mutating actions.
 *
 * jQuery note: uses modern event binding + .trigger('submit') (never the
 * deprecated .submit()), per the JQMIGRATE fix precedent.
 *
 * @package MealsDB
 */
(function ($) {
    'use strict';

    var cfg = window.mealsdbSlipBatch || {};
    var i18n = cfg.i18n || {};

    function notice(type, message, opts) {
        if (typeof window.MealsDBNotice === 'function') {
            window.MealsDBNotice(type, message, opts || {});
        } else if (window.console && window.console.error) {
            // No native alert() fallback (directive): fail closed to the console.
            window.console.error('[MealsDB] ' + message);
        }
    }

    function post(action, data) {
        data = data || {};
        data.action = action;
        data.nonce = cfg.nonce;
        return $.post(cfg.ajaxUrl, data);
    }

    function rowMsg($row, text) {
        $row.find('.mealsdb-slip-row-msg').text(text || '');
    }

    $(document).ready(function () {

        // --- Generate a batch -> reload to show the new row ---
        $('#mealsdb-slip-generate-btn').on('click', function () {
            var zone = $('#mealsdb-slip-zone').val();
            var date = $('#mealsdb-slip-date').val();
            var $msg = $('#mealsdb-slip-generate-msg');

            if (!zone || !date) {
                $msg.text(i18n.pickZone || 'Choose a zone and delivery date first.');
                return;
            }
            var $btn = $(this);
            $btn.prop('disabled', true);
            $msg.text(i18n.working || 'Working…');

            post('mealsdb_slip_generate_batch', { zone: zone, delivery_date: date })
                .done(function (resp) {
                    if (resp && resp.success) {
                        window.location.reload();
                    } else {
                        $msg.text((resp && resp.data && resp.data.message) || i18n.genericErr);
                        $btn.prop('disabled', false);
                    }
                })
                .fail(function () {
                    $msg.text(i18n.genericErr);
                    $btn.prop('disabled', false);
                });
        });

        // --- Generate Weekend Orders (K25: repeatable) ---
        // Each click creates a NEW weekend batch holding whatever qualifies now
        // and has not already been printed under this original. On success the
        // page reloads to show the new "Weekend N" line. When nothing is new the
        // button STAYS enabled and shows an in-place message (no empty PDF, no
        // batch row created). A batch generated before K25 is refused server-
        // side; that message is shown in the row the same way.
        $('#mealsdb-slip-table').on('click', '.mealsdb-slip-weekend-btn', function () {
            var $btn = $(this);
            var $row = $btn.closest('tr');
            $btn.prop('disabled', true);
            rowMsg($row, i18n.working || 'Working…');

            post('mealsdb_slip_generate_weekend', { batch_id: $row.data('batch-id') })
                .done(function (resp) {
                    if (resp && resp.success) {
                        if (resp.data && resp.data.no_weekend) {
                            rowMsg($row, (resp.data && resp.data.message) || i18n.noWeekend || 'No new weekend orders since the last run');
                            $btn.prop('disabled', false);
                            return;
                        }
                        window.location.reload();
                    } else {
                        rowMsg($row, (resp && resp.data && resp.data.message) || i18n.genericErr);
                        $btn.prop('disabled', false);
                    }
                })
                .fail(function () {
                    rowMsg($row, i18n.genericErr);
                    $btn.prop('disabled', false);
                });
        });

        // --- Cancel: in-page confirm modal -> hard delete ---
        // One handler for both Cancel buttons (K25). The batch id comes from the
        // NEAREST [data-batch-id]: a weekend line carries its own, the original's
        // button falls through to the <tr>.
        //   - Original: its weekend batches are deleted with it (the confirm
        //     says how many); the row is dropped.
        //   - Weekend: only that batch goes; reload so the remaining lines
        //     renumber and the "All" row disappears when none are left.
        $('#mealsdb-slip-table').on('click', '.mealsdb-slip-cancel-btn', function () {
            // Capture the row refs before the async confirm resolves.
            var $btn = $(this);
            var $row = $btn.closest('tr');
            var isWeekend = $btn.hasClass('mealsdb-slip-cancel-btn--weekend');
            var batchId = $btn.closest('[data-batch-id]').data('batch-id');

            var message;
            if (isWeekend) {
                message = i18n.confirmCancelWeekend || 'Cancel this weekend batch? This cannot be undone.';
            } else {
                message = i18n.confirmCancel || 'Cancel this batch? This cannot be undone.';
                var weekendCount = parseInt($row.data('weekend-count'), 10) || 0;
                if (weekendCount > 0) {
                    message += ' ' + (i18n.confirmCancelAlso || 'This also deletes %d weekend batch(es).')
                        .replace('%d', String(weekendCount));
                }
            }

            window.MealsDBConfirm.confirm({
                title: isWeekend ? 'Cancel weekend batch' : 'Cancel batch',
                message: message,
                confirmLabel: isWeekend ? 'Cancel weekend batch' : 'Cancel batch',
                destructive: true
            }).then(function (ok) {
                if (!ok) { return; }
                $btn.prop('disabled', true);
                rowMsg($row, i18n.working || 'Working…');

                post('mealsdb_slip_cancel', { batch_id: batchId })
                    .done(function (resp) {
                        if (resp && resp.success) {
                            if (isWeekend) {
                                window.location.reload();
                            } else {
                                $row.remove();
                            }
                        } else {
                            rowMsg($row, (resp && resp.data && resp.data.message) || i18n.genericErr);
                            $btn.prop('disabled', false);
                            notice('error', (resp && resp.data && resp.data.message) || i18n.genericErr);
                        }
                    })
                    .fail(function () {
                        rowMsg($row, i18n.genericErr);
                        $btn.prop('disabled', false);
                        notice('error', i18n.genericErr);
                    });
            });
        });
    });

})(jQuery);
