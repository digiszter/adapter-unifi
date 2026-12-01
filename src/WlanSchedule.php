<?php

declare(strict_types=1);

namespace SchoolOsAdapter\Unifi;

/**
 * The conversion between a UniFi WLAN's schedule (`schedule_with_duration`) and the weekly on-windows of School OS.
 * A UniFi entry says when the network is NOT available: an empty list broadcasts all the time, one `mon 00:00, 10080
 * minutes` entry is off the whole week. Switching on means cutting holes into a block that covers the week.
 *
 * The week in minutes: 0 = Monday 00:00, 10080 = the next Monday 00:00. When reading, an entry may span several days and
 * wrap around the end of the week (it can be set so by hand); the adapter writes one entry per day.
 */
final class WlanSchedule
{
    public const WEEK = 7 * 1440;
    /** UniFi's day names from Monday (the day's number is the index + 1). */
    public const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
    /** The name of the entries the adapter writes (shown in the controller's interface). */
    public const ENTRY_NAME = 'school-os';

    /**
     * The on-windows of the week from the blocking entries, in minutes, sorted.
     *
     * @param list<array<string,mixed>> $entries `schedule_with_duration`
     * @return list<array{0:int,1:int}> [start, end) in minutes of the week
     */
    public static function onWindows(array $entries): array
    {
        $blocked = [];
        foreach ($entries as $b) {
            $length = max(0, Value::int($b['duration_minutes'] ?? 0));
            $start = Value::int($b['start_hour'] ?? 0) * 60 + Value::int($b['start_minute'] ?? 0);
            foreach ((array) ($b['start_days_of_week'] ?? []) as $day) {
                $i = array_search(Value::string($day), self::DAYS, true);
                if ($i === false || $length === 0) {
                    continue;
                }
                $from = $i * 1440 + $start;
                $to = $from + min($length, self::WEEK);
                // the part wrapping around the end of the week goes to its start
                $blocked[] = [$from, min($to, self::WEEK)];
                if ($to > self::WEEK) {
                    $blocked[] = [0, $to - self::WEEK];
                }
            }
        }
        return self::complement(self::merge($blocked));
    }

    /**
     * The blocking entries to write for the on-windows (their complement), ONE PER DAY: an entry never spans midnight.
     * The controller accepts and stores an entry spanning several days, but the access points did not keep a hole
     * opened behind it (measured on a room network); split by day, they do. No window = off all week (seven whole-day
     * entries); the whole week on = no entry.
     *
     * @param list<array{0:int,1:int}> $windows [start, end) in minutes of the week
     * @return list<array{name:string,start_days_of_week:list<string>,start_hour:int,start_minute:int,duration_minutes:int}>
     */
    public static function offEntries(array $windows): array
    {
        $entries = [];
        foreach (self::complement(self::merge($windows)) as [$from, $to]) {
            for ($a = $from; $a < $to; $a = $b) {
                $b = min($to, (intdiv($a, 1440) + 1) * 1440);
                $entries[] = [
                    'name' => self::ENTRY_NAME, 'start_days_of_week' => [self::DAYS[intdiv($a, 1440)]],
                    'start_hour' => intdiv($a % 1440, 60), 'start_minute' => $a % 60, 'duration_minutes' => $b - $a,
                ];
            }
        }
        return $entries;
    }

    /**
     * Overlapping or touching windows merged (clipped to the week).
     *
     * @param list<array{0:int,1:int}> $windows
     * @return list<array{0:int,1:int}>
     */
    public static function merge(array $windows): array
    {
        $windows = array_values(array_filter(array_map(
            static fn (array $s): array => [max(0, $s[0]), min(self::WEEK, $s[1])],
            $windows
        ), static fn (array $s): bool => $s[0] < $s[1]));
        usort($windows, static fn (array $a, array $b): int => $a <=> $b);
        $result = [];
        foreach ($windows as [$from, $to]) {
            $n = count($result) - 1;
            if ($n >= 0 && $from <= $result[$n][1]) {
                $result[$n][1] = max($result[$n][1], $to);
                continue;
            }
            $result[] = [$from, $to];
        }
        return $result;
    }

    /**
     * @param list<array{0:int,1:int}> $windows
     * @return list<array{0:int,1:int}> the part of the week outside the windows
     */
    private static function complement(array $windows): array
    {
        $result = [];
        $cursor = 0;
        foreach ($windows as [$from, $to]) {
            if ($from > $cursor) {
                $result[] = [$cursor, $from];
            }
            $cursor = max($cursor, $to);
        }
        if ($cursor < self::WEEK) {
            $result[] = [$cursor, self::WEEK];
        }
        return $result;
    }
}
