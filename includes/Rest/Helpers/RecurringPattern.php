<?php

namespace BmltEnabled\Mayo\Rest\Helpers;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Validates recurring patterns.
 *
 * Used when a pattern is submitted and again whenever a stored one is
 * expanded, because existing events may hold values that were never checked.
 */
class RecurringPattern {

    const TYPES = ['none', 'daily', 'weekly', 'monthly', 'yearly'];

    const MAX_INTERVAL = 999;

    /** Last year an occurrence may fall in. */
    const MAX_YEAR = 9999;

    /**
     * Return the pattern with only known, in-range values. A `monthlyDate` or
     * `monthlyWeekday` that makes no sense is left out.
     *
     * The types have to match the schema of the recurring_pattern meta field,
     * or the block editor can't load or save the event.
     *
     * @param mixed $raw
     * @return array
     */
    public static function sanitize($raw) {
        $raw = is_array($raw) ? $raw : [];
        $type = self::text($raw, 'type');

        $pattern = [
            'type' => in_array($type, self::TYPES, true) ? $type : 'none',
            'interval' => max(1, min(self::MAX_INTERVAL, self::int($raw, 'interval') ?? 1)),
            'endDate' => self::date(self::text($raw, 'endDate')),
        ];

        if ($pattern['type'] === 'weekly') {
            $weekdays = self::weekdays($raw['weekdays'] ?? null);
            if (!empty($weekdays)) {
                $pattern['weekdays'] = $weekdays;
            }
        } elseif ($pattern['type'] === 'monthly') {
            $pattern += self::monthly($raw);
        }

        return $pattern;
    }

    /**
     * Dates of a weekly recurrence after the first occurrence.
     *
     * With an interval of N, every Nth calendar week is active, counted from the
     * week of $start, and only the chosen weekdays in an active week match.
     * Weeks run Monday to Sunday, the RFC 5545 default, so these dates are the
     * ones calendar apps work out from the feed's RRULE. Without weekdays, the
     * event repeats on the start date's weekday.
     *
     * @param \DateTimeInterface      $start   First occurrence. Its time of day is kept.
     * @param array                   $pattern Sanitized recurring pattern.
     * @param \DateTimeInterface|null $end     Last moment an occurrence may start, or null.
     * @param string[]                $skipped Skipped dates (Y-m-d); they don't count towards $limit.
     * @param int                     $limit   Maximum number of dates to return.
     * @return \DateTime[]
     */
    public static function weekly_dates($start, $pattern, $end, $skipped, $limit) {
        $start = \DateTimeImmutable::createFromInterface($start);
        $start_offset = (int) $start->format('N') - 1;

        // Days after Monday, in calendar order.
        $offsets = [$start_offset];
        if (!empty($pattern['weekdays'])) {
            $offsets = array_map(function ($weekday) {
                return ($weekday + 6) % 7;
            }, $pattern['weekdays']);
            sort($offsets);
        }

        $dates = [];
        // Bounded by weeks too, in case every date is skipped.
        for ($week = 0; $week <= $limit * 12; $week++) {
            foreach ($offsets as $offset) {
                $days = $week * $pattern['interval'] * 7 + $offset - $start_offset;
                if ($days <= 0) {
                    continue;
                }
                $date = $start->modify('+' . $days . ' days');
                if (count($dates) >= $limit || ($end !== null && $date > $end) || (int) $date->format('Y') > self::MAX_YEAR) {
                    return $dates;
                }
                if (!in_array($date->format('Y-m-d'), $skipped, true)) {
                    $dates[] = \DateTime::createFromImmutable($date);
                }
            }
        }

        return $dates;
    }

    private static function monthly($raw) {
        $day = self::int($raw, 'monthlyDate');
        $day = ($day !== null && $day >= 1 && $day <= 31) ? $day : null;

        // "week,weekday": "3,2" is the 3rd Tuesday, and week 0 means the last one.
        // The editor shows the first Sunday until another one is picked.
        $anchor = ($raw['monthlyWeekday'] ?? null) === '' ? '1,0' : str_replace(' ', '', self::text($raw, 'monthlyWeekday'));
        $anchor = preg_match('/^(?:-1|[0-5]),[0-6]$/', $anchor) ? $anchor : null;

        $type = self::text($raw, 'monthlyType');
        if (!in_array($type, ['date', 'weekday', 'relative'], true)) {
            $type = ($day === null && $anchor !== null && $raw['monthlyWeekday'] !== '') ? 'weekday' : 'date';
        }

        $pattern = ['monthlyType' => $type];
        if ($type === 'date') {
            if ($day !== null) {
                $pattern['monthlyDate'] = (string) $day;
            }
            return $pattern;
        }

        if ($anchor !== null) {
            $pattern['monthlyWeekday'] = $anchor;
        }
        if ($type === 'relative') {
            $pattern['relativeOffsetWeekday'] = max(0, min(6, self::int($raw, 'relativeOffsetWeekday') ?? 1));
            $pattern['relativeOffsetDirection'] = self::text($raw, 'relativeOffsetDirection') === 'after' ? 'after' : 'before';
        }
        return $pattern;
    }

    private static function weekdays($raw) {
        $weekdays = [];
        foreach (is_array($raw) ? $raw : [] as $weekday) {
            if (is_numeric($weekday) && $weekday >= 0 && $weekday <= 6) {
                $weekdays[(int) $weekday] = (int) $weekday;
            }
        }
        return array_values($weekdays);
    }

    /**
     * A date as Y-m-d, or '' if it isn't one. Custom code may have stored
     * other formats, such as 12/31/2027, and without a date a series never ends.
     */
    private static function date($value) {
        $date = date_parse($value);
        if (!$date['month'] || !$date['day'] || $date['year'] < 1 || $date['year'] > self::MAX_YEAR || isset($date['relative'])) {
            return '';
        }
        return (new \DateTime())->setDate($date['year'], $date['month'], $date['day'])->format('Y-m-d');
    }

    private static function int($raw, $key) {
        return isset($raw[$key]) && is_numeric($raw[$key]) ? (int) $raw[$key] : null;
    }

    private static function text($raw, $key) {
        return isset($raw[$key]) && is_scalar($raw[$key]) ? trim((string) $raw[$key]) : '';
    }
}
