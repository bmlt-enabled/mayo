<?php

namespace BmltEnabled\Mayo\Tests\Unit\Rest\Helpers;

use BmltEnabled\Mayo\Rest\Helpers\SubmittedDates;
use BmltEnabled\Mayo\Tests\Unit\TestCase;

class SubmittedDatesTest extends TestCase {

    /** @dataProvider values */
    public function testOnlyReadableDatesAndTimesAreAccepted(string $field, $value, bool $valid): void {
        $error = SubmittedDates::check([$field => $value], ['date'], ['time']);

        $this->assertSame($valid, $error === null);
        if ($valid && $value) {
            $this->assertNotFalse(new \DateTime($field === 'date' ? "$value 10:00" : "2027-01-05 $value"));
        }
    }

    public static function values(): array {
        return [
            ['date', '2027-01-05', true], ['date', '01/05/2027', true], ['date', 'Jan 5, 2027', true],
            ['date', '', true], ['date', null, true],
            ['date', 'soon', false], ['date', '2099-01-01 foo', false], ['date', '2027-01-05 10:00', false],
            ['date', '+1 day', false], ['date', '2027-01-05 UTC', false], ['date', "2027-01-05\0x", false],
            ['time', '10:00', true], ['time', '23:59:59', true], ['time', '7:00 PM', true], ['time', '', true],
            ['time', 'late', false], ['time', '99:99', false], ['time', '2027-01-05 10:00', false], ['time', '10:00 +5 days', false],
        ];
    }

    public function testUnknownTimezonesAreLeftOut(): void {
        $this->assertSame('America/New_York', SubmittedDates::timezone('America/New_York'));
        $this->assertSame('US/Eastern', SubmittedDates::timezone('US/Eastern'));
        $this->assertSame('', SubmittedDates::timezone('Nowhere/City'));
        $this->assertSame('', SubmittedDates::timezone('+05:00'));
        $this->assertSame('', SubmittedDates::timezone("UTC\0x"));
        $this->assertSame('', SubmittedDates::timezone(null));
    }
}
