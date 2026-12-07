<?php
/**
 * DIRECTIVE K25 test — the weekend cutoff.
 *
 * MealsDB_Slip_Batch::weekend_cutoff($created_at) returns, as a UTC datetime,
 * 23:59:59 SITE time (America/Halifax) on the Sunday on or after the original
 * batch's created_at — the same Sunday when the batch was generated on a
 * Sunday. "Sunday" and its end-of-day are resolved in the site timezone and
 * only then converted to UTC.
 *
 * This replaces the pre-K25 weekend_window(), which did both in UTC: its bound
 * was 7:59 PM Atlantic in winter, so Sunday-evening orders were dropped, and a
 * batch generated late Sunday evening Atlantic (already Monday in UTC) was
 * given the FOLLOWING Sunday.
 *
 * The old UTC window survives only as legacy_weekend_window(), used to render
 * the downloads of batches generated before K25 exactly as before; the last
 * section pins that it is unchanged.
 *
 * wp_timezone() is deliberately NOT stubbed here, so this also covers
 * site_timezone()'s outside-WordPress fallback (America/Halifax, never UTC).
 *
 * Run: php tests/test-slip-weekend-window.php
 */
if (!defined('ABSPATH')) { define('ABSPATH', dirname(__DIR__) . '/'); }
require_once __DIR__ . '/../includes/class-autoloader.php';
MealsDB_Autoloader::register(dirname(__DIR__) . '/');

$failures = []; $passed = 0;
function chk($got, $exp, $label) {
    global $failures, $passed;
    if ($got === $exp) { $passed++; }
    else { $failures[] = "$label: expected " . var_export($exp, true) . " got " . var_export($got, true); }
}

$cut = static fn(string $created) => MealsDB_Slip_Batch::weekend_cutoff($created);

chk(MealsDB_Slip_Batch::site_timezone()->getName(), 'America/Halifax', 'fallback site timezone is Atlantic, not UTC');

// --- Winter (AST, UTC-4). 2026-12-03 = Thursday, -06 = Sunday, -07 = Monday.
// Thursday 20:00 UTC → Sunday 23:59:59 AST = Monday 03:59:59 UTC.
chk($cut('2026-12-03 20:00:00'), '2026-12-07 03:59:59', 'December Thursday → Sun 23:59:59 AST = Mon 03:59:59 UTC');
chk($cut('2026-12-04 18:30:00'), '2026-12-07 03:59:59', 'December Friday → same Sunday (gapless with a Thursday run)');
chk($cut('2026-12-05 13:00:00'), '2026-12-07 03:59:59', 'December Saturday → next day');

// --- Summer (ADT, UTC-3). 2026-07-02 = Thursday, -05 = Sunday.
chk($cut('2026-07-02 20:00:00'), '2026-07-06 02:59:59', 'July Thursday → Sun 23:59:59 ADT = Mon 02:59:59 UTC');

// --- Created on a Sunday → that same Sunday.
chk($cut('2026-12-06 15:00:00'), '2026-12-07 03:59:59', 'Sunday 11:00 AST → same Sunday');

// --- Created Sunday 22:00 Atlantic = Monday 02:00 UTC. The site-time Sunday is
// what counts: that same Sunday, NOT the following one (2026-12-14).
chk($cut('2026-12-07 02:00:00'), '2026-12-07 03:59:59', 'Sunday 22:00 Atlantic (Monday UTC) → that Sunday, not the next');

// --- One minute into Monday Atlantic → the FOLLOWING Sunday.
chk($cut('2026-12-07 04:01:00'), '2026-12-14 03:59:59', 'Monday 00:01 Atlantic → following Sunday');

// --- A DST change between the batch and its Sunday does not shift the bound:
// 2026-11-01 (Sunday) is fall-back day; 23:59:59 that night is AST (UTC-4).
chk($cut('2026-10-29 18:00:00'), '2026-11-02 03:59:59', 'fall-back Sunday → 23:59:59 AST');
// 2026-03-08 (Sunday) is spring-forward day; 23:59:59 that night is ADT (UTC-3).
chk($cut('2026-03-05 18:00:00'), '2026-03-09 02:59:59', 'spring-forward Sunday → 23:59:59 ADT');

// --- Order entry times against the December cutoff (UTC string compare, as
// the generator's filter does: included when entry <= cutoff).
$cutoff = $cut('2026-12-03 20:00:00');
chk('2026-12-07 01:00:00' <= $cutoff, true,  'order at 21:00 Atlantic Sunday is INCLUDED');
chk('2026-12-07 03:59:59' <= $cutoff, true,  'order at 23:59:59 Atlantic Sunday is included (inclusive bound)');
chk('2026-12-07 04:05:00' <= $cutoff, false, 'order at 00:05 Atlantic Monday is EXCLUDED');
// The pre-K25 bound (23:59:59 UTC Sunday) would have dropped the 21:00 order.
chk('2026-12-07 01:00:00' <= '2026-12-06 23:59:59', false, 'pre-K25 UTC bound dropped the 21:00 Atlantic order');

// --- Garbage in → '' (caller refuses to generate).
chk($cut('not-a-date'), '', 'invalid created_at → empty cutoff');
chk($cut(''), '', 'empty created_at → empty cutoff');
chk($cut('2026-12-03'), '', 'date without time → empty cutoff');

// --- LEGACY window (schema-1 batch downloads only) is the pre-K25 arithmetic,
// unchanged: [created_at, 23:59:59 UTC on the UTC Sunday].
$rm = new ReflectionMethod('MealsDB_Ajax_Slip_Batch', 'legacy_weekend_window');
$rm->setAccessible(true);
$win = static fn(string $created) => $rm->invokeArgs(null, [$created]);
chk($win('2026-09-04 14:30:00'), ['2026-09-04 14:30:00', '2026-09-06 23:59:59'], 'legacy: Friday → UTC Sunday 06');
chk($win('2026-09-03 20:00:00'), ['2026-09-03 20:00:00', '2026-09-06 23:59:59'], 'legacy: Thursday → UTC Sunday 06');
chk($win('2026-09-06 08:00:00'), ['2026-09-06 08:00:00', '2026-09-06 23:59:59'], 'legacy: Sunday → same Sunday');
chk($win('not-a-date'), ['', ''], 'legacy: invalid created_at → empty window');
chk(method_exists('MealsDB_Ajax_Slip_Batch', 'weekend_window'), false, 'the UTC weekend_window() is gone for new batches');

echo "Ran " . ($passed + count($failures)) . " checks: {$passed} passed, " . count($failures) . " failed\n";
foreach ($failures as $f) echo "FAIL: $f\n";
exit(empty($failures) ? 0 : 1);
