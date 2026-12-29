<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tests\Unit\Gedcom;

use KBM\GyGedcom\Gedcom\DateParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DateParserTest extends TestCase
{
    /**
     * @param list<int>|null $expected Precision, first and second date
     */
    #[DataProvider('dates')]
    public function testDate(string $text, ?array $expected): void
    {
        $date = (new DateParser())->parse($text);
        self::assertSame($expected, $date === null ? null : [
            $date->precision->value, $date->day, $date->month, $date->year, $date->dayTwo, $date->monthTwo, $date->yearTwo,
        ]);
    }

    /**
     * @return iterable<string, array{string, list<int>|null}>
     */
    public static function dates(): iterable
    {
        $dates = [
            '3 MAR 1850' => [0, 3, 3, 1850, 0, 0, 0],
            '02 Oct 1822' => [0, 2, 10, 1822, 0, 0, 0],
            'MAR 1850' => [0, 0, 3, 1850, 0, 0, 0],
            '1850' => [0, 0, 0, 1850, 0, 0, 0],
            '29 FEB' => [0, 29, 2, 0, 0, 0, 0],
            'BEF 1850' => [1, 0, 0, 1850, 0, 0, 0],
            'AFT DEC 1850' => [2, 0, 12, 1850, 0, 0, 0],
            'BET 1 JAN 1850 AND 1855' => [3, 1, 1, 1850, 0, 0, 1855],
            'ABT 1850' => [4, 0, 0, 1850, 0, 0, 0],
            'CAL 1850' => [5, 0, 0, 1850, 0, 0, 0],
            'EST 1850' => [6, 0, 0, 1850, 0, 0, 0],
            'FROM 1900 TO MAY 1905' => [7, 0, 0, 1900, 0, 5, 1905],
            'FROM 1900' => [2, 0, 0, 1900, 0, 0, 0],
            'TO 1905' => [1, 0, 0, 1905, 0, 0, 0],
            'INT 31 DEC 1900 (Silvester)' => [4, 31, 12, 1900, 0, 0, 0],
            '@#DGREGORIAN@ 1 JAN 1900' => [0, 1, 1, 1900, 0, 0, 0],
            '@#DJULIAN@ 1 JAN 1700' => [0, 1, 1, 1700, 0, 0, 0],
            '11 FEB 1731/32' => [0, 11, 2, 1731, 0, 0, 0],
            '1951/1952' => [3, 0, 0, 1951, 0, 0, 1952],
            'ABT 1103/1105' => [3, 0, 0, 1103, 0, 0, 1105],
            '15 SEP 1396/1397' => [3, 15, 9, 1396, 15, 9, 1397],
            '8 MAR 1137/1138' => [0, 8, 3, 1137, 0, 0, 0],
            '1952/1951' => null,
            'BEF 1951/1952' => null,
            '3 März 1850' => [0, 3, 3, 1850, 0, 0, 0],
            '24. Dez. 1850' => [0, 24, 12, 1850, 0, 0, 0],
            '24.12.1850' => [0, 24, 12, 1850, 0, 0, 0],
            '12.1850' => [0, 0, 12, 1850, 0, 0, 0],
            '' => null,
            '31 FEB 1850' => null,
            '32.12.1850' => null,
            '12/24/1850' => null,
            '44 B.C.' => null,
            'BET 1850 AND' => null,
            '(unbekannt)' => null,
            'unbekannt' => null,
            '@#DFRENCH R@ 12 VEND 2' => null,
            '@#DHEBREW@ 1 TSH 5700' => null,
        ];
        foreach ($dates as $text => $expected) {
            yield 'date "' . $text . '"' => [(string)$text, $expected];
        }
    }

    public function testJulianDateIsMarked(): void
    {
        self::assertTrue((new DateParser())->parse('@#DJULIAN@ 1 JAN 1700')?->isJulian);
    }
}
