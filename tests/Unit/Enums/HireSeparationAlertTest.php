<?php

use App\Enums\HireSeparationAlert;
use Illuminate\Support\Carbon;

/*
 * How early a hire left (owner, 2026-12-22): within 10 days of joining is a high alert, within a month a medium one,
 * anything later a normal one.
 */
test('the alert follows the days between the joining day and the last working day', function (string $joinedOn, string $lastWorkingDay, HireSeparationAlert $alert): void {
    expect(HireSeparationAlert::for(Carbon::parse($joinedOn), Carbon::parse($lastWorkingDay)))->toBe($alert);
})->with([
    'left on the joining day' => ['2026-12-01', '2026-12-01', HireSeparationAlert::High],
    'left on the tenth day after joining' => ['2026-12-01', '2026-12-11', HireSeparationAlert::High],
    'left on the eleventh day' => ['2026-12-01', '2026-12-12', HireSeparationAlert::Medium],
    'left the day before a month is full' => ['2026-12-01', '2026-12-31', HireSeparationAlert::Medium],
    'left a full month after joining' => ['2026-12-01', '2027-01-01', HireSeparationAlert::Normal],
    'a short month counts as a month' => ['2027-01-31', '2027-02-28', HireSeparationAlert::Normal],
    'a long stay' => ['2025-06-01', '2026-12-01', HireSeparationAlert::Normal],
]);
