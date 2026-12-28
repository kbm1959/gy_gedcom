<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tests\Unit\Merge;

use KBM\GyGedcom\Gedcom\DateParser;
use KBM\GyGedcom\Merge\DateAgreement;
use KBM\GyGedcom\Merge\EventDate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventDateTest extends TestCase
{
    #[DataProvider('dates')]
    public function testCompare(string $one, string $two, DateAgreement $expected, bool $isMoreExact, int $gap = 0): void
    {
        $first = $this->create($one);
        $second = $this->create($two);

        self::assertSame($expected, $first->compare($second));
        self::assertSame($expected, $second->compare($first));
        self::assertSame($isMoreExact, $first->isMoreExactThan($second));
        self::assertSame($gap, $first->getGap($second));
    }

    /**
     * @return iterable<string, array{0:string, 1:string, 2:DateAgreement, 3:bool, 4?:int}>
     */
    public static function dates(): iterable
    {
        yield 'day' => ['12 MAR 1850', '12 MAR 1850', DateAgreement::Day, false];
        yield 'year' => ['12 MAR 1850', '1850', DateAgreement::Year, true];
        yield 'less exact' => ['1850', '12 MAR 1850', DateAgreement::Year, false];
        yield 'month' => ['12 MAR 1850', 'MAR 1850', DateAgreement::Year, true];
        yield 'other month' => ['12 MAR 1850', 'APR 1850', DateAgreement::OtherDay, false];
        yield 'one number' => ['12 MAR 1850', '13 MAR 1850', DateAgreement::AlmostDay, false];
        yield 'swapped' => ['3 DEC 1850', '12 MAR 1850', DateAgreement::AlmostDay, false];
        yield 'about' => ['1852', 'ABT 1850', DateAgreement::Possible, true];
        yield 'range' => ['1862', 'BET 1850 AND 1855', DateAgreement::Different, false, 7];
        yield 'before' => ['1849', 'BEF 1850', DateAgreement::Possible, true];
        yield 'different' => ['1853', '1850', DateAgreement::Different, false, 3];
    }

    public function testNoYear(): void
    {
        self::assertNull(EventDate::create(['birth_day' => 1, 'birth_month' => 2, 'birth_year' => 0], 'birth'));
    }

    private function create(string $text): EventDate
    {
        $date = (new DateParser())->parse($text);
        self::assertNotNull($date);
        $event = EventDate::create([
            'x_precision' => $date->precision->value, 'x_day' => $date->day, 'x_month' => $date->month, 'x_year' => $date->year,
            'x_day_two' => $date->dayTwo, 'x_month_two' => $date->monthTwo, 'x_year_two' => $date->yearTwo,
        ], 'x');
        self::assertNotNull($event);

        return $event;
    }
}
