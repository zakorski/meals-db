<?php
/**
 * Tests for directive K24 ITEM 1: a field taken out of the sync registry
 * (delivery_frequency / ordering_frequency) leaves no conflict row live
 * forever, and nothing that reads stored rows dereferences a null registry
 * entry.
 *
 *   - The reconciler's sweep closes every live row whose field is not in the
 *     registry as superseded / field_removed — open AND dismissed, on an
 *     evaluated account AND on one that was not — and counts them under
 *     conflicts.superseded. Keyed on "not in the registry", not on a name.
 *   - A registered-field row on the same evaluated account is untouched.
 *   - Until the sweep runs, the conflict view's counts, field counts, account
 *     list and the dashboard count exclude such rows; dismiss / undismiss /
 *     keep on one are refused cleanly (code field_removed) and change nothing;
 *     the resolver refuses one directly.
 *
 * Run: php tests/test-sync-field-removed-k24.php
 */
if (!defined('ABSPATH')) { define('ABSPATH', dirname(__DIR__) . '/'); }
if (!defined('ARRAY_A')) { define('ARRAY_A', 'ARRAY_A'); }

require_once __DIR__ . '/../includes/class-autoloader.php';
MealsDB_Autoloader::register(dirname(__DIR__) . '/');
require_once __DIR__ . '/fixtures/k21-sync-fake.php';

$failures = []; $passed = 0;
function chk(bool $cond, string $label): void {
    global $failures, $passed;
    if ($cond) { $passed++; return; }
    $failures[] = $label;
}

$V  = 'MealsDB_Sync_Conflict_View';
$db = new wpdb();
$GLOBALS['wpdb'] = $db;
$GLOBALS['current_user_id'] = 7;

$client = static function (array $over): array {
    $row = ['client_type' => 'SDNB', 'active' => 1, 'delivery_area_zone' => '', 'delivery_day' => ''];
    foreach (array_keys(MealsDB_Sync_Registry::fields()) as $c) { $row[$c] = ''; }
    $row['client_type'] = 'SDNB';
    return array_merge($row, $over);
};
$user = static function (int $id, array $core, array $meta): void {
    $u = new WP_User($id);
    foreach ($core as $k => $v) { $u->$k = $v; }
    $u->roles = ['customer'];
    $GLOBALS['users'][$id] = $u;
    foreach ($meta as $k => $v) { $GLOBALS['meta']["$id|$k"] = $v; }
};
/** A stored row as a pre-K24 nightly would have left it. */
$stored_row = static function (wpdb $db, int $uid, string $field, string $status): int {
    $data = [
        'wp_user_id' => $uid, 'field' => $field, 'wp_value' => '2 weeks',
        'meals_values' => '{"10":"1"}', 'values_hash' => str_repeat('a', 64),
        'status' => $status, 'first_seen_at' => '2026-11-01 02:00:00', 'last_seen_at' => '2026-11-01 02:00:00',
        'open_dedup' => $uid . '|' . $field,
    ];
    if ($status === 'dismissed') {
        $data['resolution'] = 'dismissed';
        $data['dismissed_pair_hash'] = str_repeat('a', 64);
    }
    $db->insert('wp_meals_sync_conflicts', $data);
    return max(array_keys($db->conflicts));
};

// Account 100 (evaluated): a real last_name conflict, plus an open
// delivery_frequency row and a dismissed ordering_frequency row left over
// from before K24.
$db->clients[] = $client(['client_id' => 10, 'wp_user_id' => 100, 'first_name' => 'Ann', 'last_name' => 'Smith',
    'delivery_initials' => 'ANS']);
$user(100, ['first_name' => 'Ann', 'last_name' => 'Smyth'], ['nickname' => 'ANS', 'customer_group' => 'sdnb']);
MealsDB_Sync_Reconciler::run_detection();
chk(array_keys($db->live()) === ['100|last_name'], 'fixture: detection found only the last_name conflict');
$id_name = (int) $db->live()['100|last_name']['conflict_id'];

$id_freq_open = $stored_row($db, 100, 'delivery_frequency', 'open');
$id_freq_dism = $stored_row($db, 100, 'ordering_frequency', 'dismissed');
// Account 300: has an open row ONLY for a removed field. Without the K24
// filter it would be counted as an account with conflicts and given a card
// with no conflict on it.
$db->clients[] = $client(['client_id' => 30, 'wp_user_id' => 300, 'first_name' => 'Cy', 'last_name' => 'Doe']);
$user(300, ['first_name' => 'Cy', 'last_name' => 'Doe'], ['customer_group' => 'sdnb']);
$id_only = $stored_row($db, 300, 'delivery_frequency', 'open');

// ---------------------------------------------------------------------------
// Before the sweep: view and dashboard exclude removed-field rows
// ---------------------------------------------------------------------------
$page = $V::page('', 'open', 1);
chk($page['error'] === null, 'page: no error');
chk($page['status_counts']['open'] === 1 && $page['status_counts']['dismissed'] === 0,
    'page: status counts ignore removed-field rows (account 300 not counted, dismissed row not counted)');
chk(!isset($page['field_counts']['delivery_frequency']) && ($page['field_counts']['last_name'] ?? 0) === 1,
    'page: field counts exclude removed fields');
chk($page['total_accounts'] === 1 && array_column($page['cards'], 'wp_user_id') === [100], 'page: only account 100 listed');
$card = $page['cards'][0];
chk(array_column($card['conflicts'], 'column') === ['last_name'], 'card: only the registered conflict appears');
$all = array_merge(array_column($card['conflicts'], 'column'), array_column($card['others'], 'column'));
chk(!in_array('delivery_frequency', $all, true) && !in_array('ordering_frequency', $all, true), 'card: frequencies never shown');

$d = $V::page('', 'dismissed', 1);
chk($d['total_accounts'] === 0 && $d['cards'] === [], 'dismissed view: the dismissed ordering_frequency row is not listed');
chk($V::page('delivery_frequency', 'open', 1)['total_accounts'] === 1, 'a removed field is not accepted as a filter (falls back to all)');
chk($V::open_account_count() === 1, 'dashboard count: 1 account (300 excluded)');

// Every action on a removed-field row is refused cleanly and changes nothing.
foreach ([
    [$id_freq_open, 'dismiss', 'open'],
    [$id_freq_open, 'keep', 'open'],
    [$id_freq_dism, 'undismiss', 'dismissed'],
] as [$cid, $action, $before]) {
    $r = $V::apply_choices(100, [['conflict_id' => $cid, 'values_hash' => str_repeat('a', 64), 'action' => $action, 'side' => 'wp']], 7);
    chk($r['error'] === null && $r['results'][0]['ok'] === false && $r['results'][0]['code'] === 'field_removed',
        "$action on a removed-field row: refused as field_removed");
    chk($db->conflicts[$cid]['status'] === $before, "$action on a removed-field row: status unchanged");
}
chk($db->client_writes === [] && $GLOBALS['wp_writes'] === [], 'refusals wrote nothing to either system');

// The resolver refuses directly, too (no null registry dereference).
$store = new MealsDB_Sync_Conflicts($db);
$r = MealsDB_Sync_Resolver::resolve($store, $db->conflicts[$id_freq_open], 'wp', $GLOBALS['users'][100], [], 7, '2026-12-07 00:00:00');
chk($r['ok'] === false && $r['code'] === 'invalid_field', 'resolver: removed field refused as invalid_field');
chk(MealsDB_Sync_Resolver::is_extra_mural_conflict('delivery_frequency', 'x', [10 => 'y']) === false
    && MealsDB_Sync_Resolver::writes_wp('delivery_frequency', 'client:10', 'x', [10 => 'y']) === false,
    'resolver helpers tolerate a removed field');
$k = $V::keep_options('delivery_frequency', '2', [10 => '1']);
chk($k['wp']['enabled'] === false && $k['client:10']['enabled'] === false, 'keep_options: removed field offers no Keep');

// ---------------------------------------------------------------------------
// The sweep
// ---------------------------------------------------------------------------
// Account 400 is NOT evaluated (no active client): its registered-field row
// is closed as relinked (pre-K24 behaviour), its removed-field row as
// field_removed.
$id_gone_reg = $stored_row($db, 400, 'city', 'open');
$id_gone_rem = $stored_row($db, 400, 'ordering_frequency', 'open');

$stats = MealsDB_Sync_Reconciler::run_detection();

foreach ([$id_freq_open => 'open delivery_frequency (evaluated account)',
          $id_freq_dism => 'dismissed ordering_frequency (evaluated account)',
          $id_only      => 'open delivery_frequency (account with nothing else)',
          $id_gone_rem  => 'ordering_frequency (unevaluated account)'] as $cid => $label) {
    $row = $db->conflicts[$cid];
    chk($row['status'] === 'superseded' && $row['resolution'] === 'field_removed' && $row['open_dedup'] === null
        && $row['resolved_at'] !== null, "sweep: $label closed as superseded / field_removed");
}
chk($db->conflicts[$id_gone_reg]['status'] === 'superseded' && $db->conflicts[$id_gone_reg]['resolution'] === 'relinked',
    'sweep: a registered-field row on an unevaluated account is still closed as relinked');
chk($db->conflicts[$id_name]['status'] === 'open' && $db->conflicts[$id_name]['resolution'] === null,
    'sweep: the registered last_name row on the same evaluated account is unaffected');
chk(($stats['conflicts']['superseded'] ?? 0) === 5, 'stats: all five closures counted under conflicts.superseded');
chk((int) $stats['store_errors'] === 0, 'stats: no store errors');
chk(array_keys($db->live()) === ['100|last_name'], 'only the registered conflict is live after the sweep');

// Idempotent: the next run closes nothing more.
$stats = MealsDB_Sync_Reconciler::run_detection();
chk(($stats['conflicts']['superseded'] ?? 0) === 0 && array_keys($db->live()) === ['100|last_name'], 'second run: nothing further to close');

// Generic: a field name never in the registry is swept the same way, with no
// per-field code.
$id_other = $stored_row($db, 100, 'some_future_removed_field', 'dismissed');
MealsDB_Sync_Reconciler::run_detection();
chk($db->conflicts[$id_other]['status'] === 'superseded' && $db->conflicts[$id_other]['resolution'] === 'field_removed',
    'sweep is keyed on "not in the registry", not on named fields');

// The apply (nightly) run sweeps too: it shares run().
$id_apply = $stored_row($db, 100, 'delivery_frequency', 'open');
MealsDB_Sync_Reconciler::run_reconcile();
chk($db->conflicts[$id_apply]['resolution'] === 'field_removed', 'the nightly apply run closes removed-field rows');

$total = $passed + count($failures);
echo "Ran {$total} checks: {$passed} passed, " . count($failures) . " failed\n";
foreach ($failures as $f) { echo "FAIL: {$f}\n"; }
exit($failures === [] ? 0 : 1);
