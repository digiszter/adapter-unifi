<?php

declare(strict_types=1);

namespace SchoolOsAdapter\Unifi\Tests;

use PHPUnit\Framework\TestCase;
use SchoolOsAdapter\Unifi\WlanSchedule;

/** The controller's blocking entries and the weekly on-windows: the unusual entries, midnight and the end of the week. */
final class WlanScheduleTest extends TestCase
{
    public function testNoEntryBroadcastsAllWeekAndAWholeWeekBlockNever(): void
    {
        $this->assertSame([[0, WlanSchedule::WEEK]], WlanSchedule::onWindows([]));
        $this->assertSame([], WlanSchedule::onWindows([['start_days_of_week' => ['mon'], 'start_hour' => 0, 'duration_minutes' => WlanSchedule::WEEK]]));
        $this->assertSame([], WlanSchedule::offEntries([[0, WlanSchedule::WEEK]]), 'the whole week on: no entry');
        $this->assertCount(7, WlanSchedule::offEntries([]), 'no window: seven whole-day entries');
        $this->assertSame([], WlanSchedule::onWindows(WlanSchedule::offEntries([])));
    }

    public function testMissingFieldsOfAnEntryCountAsZero(): void
    {
        $this->assertSame([[0, WlanSchedule::WEEK]], WlanSchedule::onWindows([['start_days_of_week' => ['mon'], 'start_hour' => 8]]), 'no length: no block');
        $this->assertSame([[0, 30], [90, WlanSchedule::WEEK]], WlanSchedule::onWindows([['start_days_of_week' => ['mon'], 'start_minute' => 30, 'duration_minutes' => 60]]),
            'no hour: hour 0');
        $this->assertSame([[0, 480], [540, WlanSchedule::WEEK]], WlanSchedule::onWindows([['start_days_of_week' => ['mon'], 'start_hour' => 8, 'duration_minutes' => 60]]),
            'no minute: the full hour');
        $this->assertSame([[0, WlanSchedule::WEEK]], WlanSchedule::onWindows([['start_hour' => 8, 'duration_minutes' => 60]]), 'no day: no block');
        $this->assertSame([[0, 2 * 1440 + 480], [2 * 1440 + 540, WlanSchedule::WEEK]],
            WlanSchedule::onWindows([['start_days_of_week' => 'wed', 'start_hour' => '8', 'start_minute' => '0', 'duration_minutes' => '60']]), 'one day as text');
        $this->assertSame([[0, 480], [540, WlanSchedule::WEEK]],
            WlanSchedule::onWindows([['start_days_of_week' => ['xyz', 'mon'], 'start_hour' => 8, 'duration_minutes' => 60]]), 'an unknown day is skipped');
    }

    public function testAnEntryByHandMaySpanDaysAndWrapAroundTheWeek(): void
    {
        $this->assertSame([[60, 6 * 1440 + 1380]], WlanSchedule::onWindows([['start_days_of_week' => ['sun'], 'start_hour' => 23, 'duration_minutes' => 120]]));
        $this->assertSame([[1440, WlanSchedule::WEEK]], WlanSchedule::onWindows([['start_days_of_week' => ['mon'], 'duration_minutes' => 1440 + 0]]));
        $this->assertSame([], WlanSchedule::onWindows([['start_days_of_week' => ['wed'], 'start_hour' => 12, 'duration_minutes' => 3 * WlanSchedule::WEEK]]),
            'longer than a week: the whole week');
    }

    public function testMergingDropsEmptyWindowsAndClipsToTheWeek(): void
    {
        $this->assertSame([], WlanSchedule::merge([[600, 600], [900, 800]]));
        $this->assertSame([[0, 60], [WlanSchedule::WEEK - 30, WlanSchedule::WEEK]], WlanSchedule::merge([[WlanSchedule::WEEK - 30, WlanSchedule::WEEK + 90], [-30, 60]]));
        $this->assertSame([[100, 300]], WlanSchedule::merge([[200, 300], [100, 200]]), 'touching windows merge');
    }

    public function testTheEntriesAreSplitAtEveryMidnight(): void
    {
        $entries = WlanSchedule::offEntries([[0, 1439], [1500, WlanSchedule::WEEK]]);
        $this->assertSame([
            ['name' => WlanSchedule::ENTRY_NAME, 'start_days_of_week' => ['mon'], 'start_hour' => 23, 'start_minute' => 59, 'duration_minutes' => 1],
            ['name' => WlanSchedule::ENTRY_NAME, 'start_days_of_week' => ['tue'], 'start_hour' => 0, 'start_minute' => 0, 'duration_minutes' => 60],
        ], $entries);
        $this->assertSame([[0, 1439], [1500, WlanSchedule::WEEK]], WlanSchedule::onWindows($entries));
        foreach (WlanSchedule::offEntries([[600, 700], [4000, 4100]]) as $entry) {
            $this->assertLessThanOrEqual(1440, $entry['start_hour'] * 60 + $entry['start_minute'] + $entry['duration_minutes'], 'never past midnight');
        }
    }

    public function testWindowsSurviveTheRoundTrip(): void
    {
        $cases = [[[465, 540]], [[0, 1]], [[WlanSchedule::WEEK - 1, WlanSchedule::WEEK]], [[1435, 1445], [3000, 9000]], [[0, 5000], [5001, WlanSchedule::WEEK]]];
        foreach ($cases as $windows) {
            $this->assertSame($windows, WlanSchedule::onWindows(WlanSchedule::offEntries($windows)));
        }
    }
}
