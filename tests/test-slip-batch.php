<?php
/**
 * Tests for MealsDB_Slip_Batch (directive 04, Midland packing documents;
 * extended for directive K25 — frozen membership + repeatable weekend runs).
 *
 *   T-1  create() → positive id, row persisted, status 'generated', count right
 *   T-2  doc4_payload is ENCRYPTED at rest (ciphertext, not the plaintext PII)
 *   T-3  get() round-trips the ordered doc 4 payloads exactly
 *   T-4  create() rejects a bad delivery date (returns 0)
 *   T-5  list_batches() returns meta only — NO orders/payload, no has_* flags
 *   T-9  cancel() hard-deletes the row
 *   K-1  payload schema 2: order_ids stored + returned in snapshot order
 *   K-2  create() fails CLOSED on a missing / duplicate order_id
 *   K-3  a schema-1 (pre-K25) payload reads back with order_ids === null
 *   K-4  find_weekend_children(): meta only, oldest first, weekend rows only
 *   K-5  get_family() / family_order_ids(): original first, weekends oldest
 *        first; NULL when the family cannot be fully read (fail closed)
 *   K-6  cancel() of an original deletes its weekend batches in one operation;
 *        cancel() of a weekend batch deletes only that batch
 *   K-7  weekend lock: acquired / refused while held elsewhere / released
 *
 * Uses the REAL MealsDB_Encryption + MealsDB_Slip_Batch (so the encrypt/decrypt
 * + fail-closed story is exercised) and an in-memory $wpdb.
 *
 * Run: php tests/test-slip-batch.php
 */
require __DIR__ . '/fixtures/slip-batch-fake.php';

/** A realistic positional doc 4 payload set (two orders). */
function sample_orders(): array {
    return [
        ['order_id' => 24738, 'order_number' => '#24738', 'client_name' => 'Magella Landry',
         'street' => '12 Rue Principale', 'city' => 'Dieppe', 'postal' => 'E1A 1A1',
         'phone' => '506-555-0101', 'collect_amount' => 0.0, 'collect_label' => 'Collect: $0.00'],
        ['order_id' => 27120, 'order_number' => '#27120', 'client_name' => 'Chuck Khan',
         'street' => '99 Main St', 'city' => 'Moncton', 'postal' => 'E1C 1C1',
         'phone' => '506-555-0202', 'collect_amount' => 14.66, 'collect_label' => 'Collect: $14.66'],
    ];
}

// ===========================================================================
// T-1 / T-2 / T-3 — create, encryption-at-rest, get() round-trip.
// ===========================================================================
$w  = slip_reset_env();
$id = MealsDB_Slip_Batch::create('Moncton Downtown', '2026-06-30', sample_orders());
chk_true($id > 0, 'T-1: create returns positive batch_id');
chk((string) ($w->rows[$id]['status'] ?? ''), 'generated', 'T-1: status is generated');
chk((int) ($w->rows[$id]['order_count'] ?? -1), 2, 'T-1: order_count = 2');

$stored = (string) ($w->rows[$id]['doc4_payload'] ?? '');
chk_true($stored !== '' && strpos($stored, 'Magella Landry') === false,
    'T-2: doc4_payload is encrypted at rest (no plaintext PII)');

$got = MealsDB_Slip_Batch::get($id);
chk_true(is_array($got) && isset($got['orders']), 'T-3: get() returns decoded orders');
// The payload is persisted as encrypted JSON, so the honest expectation is
// equality after the SAME json round-trip the storage layer applies (e.g. a
// float 0.0 returns as int 0 — harmless: doc 4 renders the pre-formatted
// collect_label string, not the raw number).
$json_norm = json_decode(json_encode(sample_orders()), true);
chk($got['orders'] ?? null, $json_norm, 'T-3: orders round-trip through json storage');

// K-1 — frozen membership.
chk($got['order_ids'] ?? null, [24738, 27120], 'K-1: order_ids returned in snapshot order');
$raw = MealsDB_Encryption::decode_payload($stored);
chk($raw['schema'] ?? null, 2, 'K-1: payload schema is 2');
chk($raw['order_ids'] ?? null, [24738, 27120], 'K-1: order_ids stored in the encrypted payload');
chk_true(strpos($stored, '24738') === false, 'K-1: order_ids are inside the ciphertext, not beside it');

// Sequence is the snapshot's, not sorted.
$rev = MealsDB_Slip_Batch::create('Moncton Downtown', '2026-06-30', array_reverse(sample_orders()));
chk(MealsDB_Slip_Batch::get($rev)['order_ids'] ?? null, [27120, 24738], 'K-1: order_ids keep the snapshot sequence');

// ===========================================================================
// T-4 — bad delivery date rejected.
// ===========================================================================
slip_reset_env();
chk(MealsDB_Slip_Batch::create('Z', 'not-a-date', sample_orders()), 0, 'T-4: bad date → 0');
chk(MealsDB_Slip_Batch::create('', '2026-06-30', sample_orders()), 0, 'T-4: empty zone → 0');

// ===========================================================================
// K-2 — fail closed on missing / duplicate order ids.
// ===========================================================================
$w = slip_reset_env();
chk(MealsDB_Slip_Batch::create('Z', '2026-06-30', [['order_number' => '#1', 'client_name' => 'No Id']]), 0,
    'K-2: entry without order_id → 0');
chk(MealsDB_Slip_Batch::create('Z', '2026-06-30', [slip_entry(5), slip_entry(5)]), 0,
    'K-2: duplicate order_id → 0');
chk(count($w->rows), 0, 'K-2: nothing persisted');
chk_true(count($w->other_inserts) >= 2, 'K-2: refusal recorded on the event log');
chk((string) ($w->other_inserts[0]['data']['outcome'] ?? ''), 'failed', 'K-2: recorded as failed, not succeeded');

// ===========================================================================
// K-3 — legacy (schema 1) payload → order_ids null.
// ===========================================================================
slip_reset_env();
$legacy = slip_insert_legacy_batch('Moncton Downtown', '2026-06-30', [['order_number' => '#1', 'initials' => 'AAA']]);
$lg = MealsDB_Slip_Batch::get($legacy);
chk_true(is_array($lg), 'K-3: legacy batch still loads');
chk(array_key_exists('order_ids', $lg) ? $lg['order_ids'] : 'missing-key', null, 'K-3: legacy order_ids is null');
chk(count($lg['orders'] ?? []), 1, 'K-3: legacy snapshot still returned');
// Not confused with a schema-2 batch: that is always an array.
$new = MealsDB_Slip_Batch::create('Moncton Downtown', '2026-06-30', [slip_entry(1)]);
chk_true(is_array(MealsDB_Slip_Batch::get($new)['order_ids']), 'K-3: schema-2 order_ids is an array');

// ===========================================================================
// T-5 — list_batches returns meta only (no PII), no has_* flags.
// ===========================================================================
$w  = slip_reset_env();
$id = MealsDB_Slip_Batch::create('Sussex', '2026-07-02', sample_orders());
$list = MealsDB_Slip_Batch::list_batches();
chk(count($list), 1, 'T-5: one batch listed');
chk_true(!isset($list[0]['orders']) && !isset($list[0]['doc4_payload']) && !isset($list[0]['order_ids']),
    'T-5: list carries NO payload/orders/order_ids');
chk_true(!isset($list[0]['has_doc3']) && !isset($list[0]['has_merged']),
    'T-5: list no longer exposes has_doc3/has_merged');
// Filter by zone.
chk(count(MealsDB_Slip_Batch::list_batches(['zone_name' => 'Nowhere'])), 0, 'T-5: zone filter excludes');

// ===========================================================================
// T-9 — cancel hard-deletes the row.
// ===========================================================================
chk_true(MealsDB_Slip_Batch::cancel($id), 'T-9: cancel returns true');
chk_true(!isset($w->rows[$id]), 'T-9: row removed');
chk(MealsDB_Slip_Batch::cancel($id), false, 'T-9: cancelling again → false');
chk(MealsDB_Slip_Batch::cancel(0), false, 'T-9: cancel(0) → false');

// ===========================================================================
// K-4 / K-5 — weekend children + family.
// ===========================================================================
$w = slip_reset_env();
$orig  = MealsDB_Slip_Batch::create('Moncton Downtown', '2026-12-09', [slip_entry(1), slip_entry(2)]);
$other = MealsDB_Slip_Batch::create('Moncton Downtown', '2026-12-09', [slip_entry(90)]);
$wk2   = MealsDB_Slip_Batch::create('Moncton Downtown', '2026-12-09', [slip_entry(5)], 'weekend', $orig);
$wk1   = MealsDB_Slip_Batch::create('Moncton Downtown', '2026-12-09', [slip_entry(4), slip_entry(3)], 'weekend', $orig);
$wk_other = MealsDB_Slip_Batch::create('Moncton Downtown', '2026-12-09', [slip_entry(91)], 'weekend', $other);
// Make $wk1 the OLDER one although it has the higher batch_id.
$w->rows[$orig]['created_at'] = '2026-12-03 20:00:00';
$w->rows[$wk1]['created_at']  = '2026-12-05 15:00:00';
$w->rows[$wk2]['created_at']  = '2026-12-06 22:00:00';

chk(MealsDB_Slip_Batch::find_weekend_children(0), [], 'K-4: id 0 → []');
chk(MealsDB_Slip_Batch::find_weekend_children($wk1), [], 'K-4: a weekend batch has no children');
$kids = MealsDB_Slip_Batch::find_weekend_children($orig);
chk(array_map(static fn($k) => (int) $k['batch_id'], $kids), [$wk1, $wk2], 'K-4: children oldest first, other original\'s excluded');
chk_true(!isset($kids[0]['orders']) && !isset($kids[0]['doc4_payload']) && !isset($kids[0]['order_ids']),
    'K-4: children are meta only');
chk(method_exists('MealsDB_Slip_Batch', 'find_weekend_child'), false, 'K-4: find_weekend_child() is gone');

$family = MealsDB_Slip_Batch::get_family($orig);
chk_true(is_array($family), 'K-5: family loads');
chk(count($family['weekends'] ?? []), 2, 'K-5: two weekend batches');
chk(MealsDB_Slip_Batch::family_order_ids($family), [1, 2, 4, 3, 5],
    'K-5: original first, then weekends oldest first, each in its own sequence');

// Fail closed: a child that cannot be decrypted makes the whole family unknown.
$good_payload = $w->rows[$wk1]['doc4_payload'];
$w->rows[$wk1]['doc4_payload'] = 'not-a-valid-ciphertext';
chk(MealsDB_Slip_Batch::get_family($orig), null, 'K-5: undecryptable child → null (fail closed)');
$w->rows[$wk1]['doc4_payload'] = $good_payload;
chk(MealsDB_Slip_Batch::get_family(987654), null, 'K-5: missing original → null');
$lg_orig = slip_insert_legacy_batch('Moncton Downtown', '2026-12-09', [['order_number' => '#1']]);
chk(MealsDB_Slip_Batch::get_family($lg_orig), null, 'K-5: legacy original → null');

// ===========================================================================
// K-6 — cancel cascade.
// ===========================================================================
chk_true(MealsDB_Slip_Batch::cancel($wk2), 'K-6: cancel a weekend batch');
chk_true(!isset($w->rows[$wk2]) && isset($w->rows[$orig]) && isset($w->rows[$wk1]),
    'K-6: only that weekend batch is deleted');
chk_true(MealsDB_Slip_Batch::cancel($orig), 'K-6: cancel the original');
chk_true(!isset($w->rows[$orig]) && !isset($w->rows[$wk1]), 'K-6: original and its weekend batch both deleted');
chk_true(isset($w->rows[$other]) && isset($w->rows[$wk_other]), 'K-6: another original and its weekend batch untouched');

// ===========================================================================
// K-7 — weekend lock.
// ===========================================================================
$w = slip_reset_env();
chk(MealsDB_Slip_Batch::acquire_weekend_lock(0), false, 'K-7: no lock for id 0');
chk_true(MealsDB_Slip_Batch::acquire_weekend_lock(12), 'K-7: lock acquired');
chk(array_keys($w->held_locks), ['wp_mealsdb_slip_weekend_12'], 'K-7: lock is keyed on the parent batch id, scoped by table prefix');
MealsDB_Slip_Batch::release_weekend_lock(12);
chk($w->held_locks, [], 'K-7: lock released');
$w->foreign_locks = ['wp_mealsdb_slip_weekend_12'];
chk(MealsDB_Slip_Batch::acquire_weekend_lock(12), false, 'K-7: held elsewhere → refused');
chk_true(MealsDB_Slip_Batch::acquire_weekend_lock(13), 'K-7: a different original is not blocked');

slip_finish('MealsDB_Slip_Batch');
