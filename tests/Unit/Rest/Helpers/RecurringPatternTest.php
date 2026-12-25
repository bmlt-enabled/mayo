<?php

namespace BmltEnabled\Mayo\Tests\Unit\Rest\Helpers;

use BmltEnabled\Mayo\Rest\Helpers\RecurringPattern;
use BmltEnabled\Mayo\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

class RecurringPatternTest extends TestCase {

    public function testKeepsValidPatterns(): void {
        $this->assertSame(
            ['type' => 'weekly', 'interval' => 2, 'endDate' => '2026-06-30', 'weekdays' => [1, 3]],
            RecurringPattern::sanitize(['type' => 'weekly', 'interval' => '2', 'endDate' => '2026-06-30', 'weekdays' => ['1', 3]])
        );
        $this->assertSame(
            ['type' => 'monthly', 'interval' => 1, 'endDate' => '', 'monthlyType' => 'date', 'monthlyDate' => '15'],
            RecurringPattern::sanitize(['type' => 'monthly', 'interval' => 1, 'endDate' => '', 'monthlyType' => 'date', 'monthlyDate' => '15', 'monthlyWeekday' => ''])
        );
        $this->assertSame(
            ['type' => 'monthly', 'interval' => 1, 'endDate' => '', 'monthlyType' => 'relative', 'monthlyWeekday' => '3,2', 'relativeOffsetWeekday' => 1, 'relativeOffsetDirection' => 'after'],
            RecurringPattern::sanitize(['type' => 'monthly', 'monthlyType' => 'relative', 'monthlyWeekday' => '3,2', 'relativeOffsetWeekday' => 1, 'relativeOffsetDirection' => 'after'])
        );
        // Patterns stored before monthlyType existed.
        $this->assertSame('weekday', RecurringPattern::sanitize(['type' => 'monthly', 'monthlyWeekday' => '0,5'])['monthlyType']);
    }

    /** @dataProvider intervals */
    public function testIntervalIsClamped($interval, int $expected): void {
        $this->assertSame($expected, RecurringPattern::sanitize(['type' => 'daily', 'interval' => $interval])['interval']);
    }

    public function intervals(): array {
        return [[0, 1], [-5, 1], [PHP_INT_MAX, 999], ['junk', 1], [[], 1], [null, 1], [3, 3]];
    }

    public function testDropsImpossibleValues(): void {
        foreach ([99, 0, -1, 'x', [1]] as $day) {
            $this->assertArrayNotHasKey('monthlyDate', RecurringPattern::sanitize(['type' => 'monthly', 'monthlyType' => 'date', 'monthlyDate' => $day]));
        }
        foreach (['9,1', '1,7', '1', 'x,y', ['1,1'], null] as $anchor) {
            $this->assertArrayNotHasKey('monthlyWeekday', RecurringPattern::sanitize(['type' => 'monthly', 'monthlyType' => 'weekday', 'monthlyWeekday' => $anchor]));
        }
        $this->assertArrayNotHasKey('weekdays', RecurringPattern::sanitize(['type' => 'weekly', 'weekdays' => [7, -1, 'x', []]]));
        foreach (['+9999 years', '0000-00-00', '99/99/2026', '12.31.27', 'tomorrow', '-0005-01-01', 'x', '', ['2026-01-01']] as $date) {
            $this->assertSame('', RecurringPattern::sanitize(['type' => 'daily', 'endDate' => $date])['endDate']);
        }
        $this->assertSame('none', RecurringPattern::sanitize(['type' => 'hourly'])['type']);
        $this->assertSame('none', RecurringPattern::sanitize('junk')['type']);
    }

    public function testAnUntouchedWeekdayIsTheOneTheEditorShows(): void {
        foreach (['weekday', 'relative'] as $type) {
            $this->assertSame('1,0', RecurringPattern::sanitize(['type' => 'monthly', 'monthlyType' => $type, 'monthlyWeekday' => ''])['monthlyWeekday']);
        }
        $this->assertSame('date', RecurringPattern::sanitize(['type' => 'monthly', 'monthlyWeekday' => ''])['monthlyType']);
    }

    public function testEndDatesInOtherFormatsStillEndTheSeries(): void {
        foreach (['2027-02-03T00:00:00', '2027-2-3', '02/03/2027', '3.2.2027', '2027/02/03', '20270203', 'February 3, 2027'] as $date) {
            $this->assertSame('2027-02-03', RecurringPattern::sanitize(['type' => 'daily', 'endDate' => $date])['endDate'], $date);
        }
    }

    /** The block editor can't open or save an event whose pattern doesn't match. */
    public function testTypesMatchTheMetaSchema(): void {
        $schema = null;
        Functions\when('register_post_meta')->alias(function ($type, $key, $args) use (&$schema) {
            $schema = $key === 'recurring_pattern' ? $args['show_in_rest']['schema']['properties'] : $schema;
        });
        \BmltEnabled\Mayo\Admin::register_meta_fields();

        $raw = ['interval' => '2', 'weekdays' => ['1'], 'monthlyDate' => 15, 'monthlyWeekday' => '2,2', 'relativeOffsetWeekday' => '3', 'endDate' => ''];
        foreach (RecurringPattern::TYPES as $type) {
            foreach (['date', 'weekday', 'relative'] as $monthly_type) {
                foreach (RecurringPattern::sanitize(['type' => $type, 'monthlyType' => $monthly_type] + $raw) as $key => $value) {
                    $this->assertSame($schema[$key]['type'], gettype($value), $key);
                }
            }
        }
    }
}
