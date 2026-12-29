<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Gedcom;

/**
 * Reads the dates of GEDCOM files, for example "3 MAR 1850", "BET 1850 AND 1855" or "ABT 1850"
 *
 * Besides the standard, months may be written in full or in German, and dates like "03.03.1850" are understood.
 */
final class DateParser
{
    private const MONTHS = [
        'JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6,
        'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12,
        'JANUARY' => 1, 'FEBRUARY' => 2, 'MARCH' => 3, 'APRIL' => 4, 'JUNE' => 6, 'JULY' => 7, 'AUGUST' => 8,
        'SEPT' => 9, 'SEPTEMBER' => 9, 'OCTOBER' => 10, 'NOVEMBER' => 11, 'DECEMBER' => 12,
        'JANUAR' => 1, 'FEBRUAR' => 2, 'MÄR' => 3, 'MRZ' => 3, 'MÄRZ' => 3, 'MAI' => 5, 'JUNI' => 6, 'JULI' => 7,
        'OKT' => 10, 'OKTOBER' => 10, 'DEZ' => 12, 'DEZEMBER' => 12,
    ];

    private const PRECISIONS = [
        'BEF' => DatePrecision::Before,
        'AFT' => DatePrecision::After,
        'ABT' => DatePrecision::About,
        'CAL' => DatePrecision::Calculated,
        'EST' => DatePrecision::Estimated,
        // An open timespan has no equivalent in genealogy.
        'FROM' => DatePrecision::After,
        'TO' => DatePrecision::Before,
        // The date was interpreted from a text, which follows in brackets.
        'INT' => DatePrecision::About,
    ];

    /**
     * Returns null if the date can not be stored as numbers. It should be kept as text then.
     */
    public function parse(string $value): ?GedcomDate
    {
        $text = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $value) ?? ''));
        $isJulian = str_contains($text, '@#DJULIAN@');
        $text = trim(preg_replace('/ ?@#D(?:GREGORIAN|JULIAN)@ ?/', ' ', $text) ?? '');

        if (
            preg_match('/^BET\.? (.+) AND (.+)$/', $text, $matches) === 1
            || preg_match('/^(FROM) (.+) TO (.+)$/', $text, $matches) === 1
        ) {
            $isTimespan = $matches[1] === 'FROM';
            $first = $this->parseDay($matches[$isTimespan ? 2 : 1]);
            $second = $this->parseDay($matches[$isTimespan ? 3 : 2]);

            return $first === null || $second === null
                ? null
                : new GedcomDate($isTimespan ? DatePrecision::Timespan : DatePrecision::Between, ...$first, ...$second, isJulian: $isJulian);
        }

        if (preg_match('/^(?:(?:ABT|CAL|EST)\.? )?(.* )?(\d{3,4})\/(\d{3,4})$/', $text, $matches) === 1) {
            return $this->parseTwoYears($matches[1], (int)$matches[2], (int)$matches[3], $isJulian);
        }

        $precision = DatePrecision::Exactly;
        if (preg_match('/^(BEF|AFT|ABT|CAL|EST|FROM|TO|INT)\.? (.+)$/', $text, $matches) === 1) {
            $precision = self::PRECISIONS[$matches[1]];
            $text = $matches[1] === 'INT' ? trim(preg_replace('/\(.*\)$/s', '', $matches[2]) ?? '') : $matches[2];
        }
        $date = $this->parseDay($text);

        return $date === null ? null : new GedcomDate($precision, ...$date, isJulian: $isJulian);
    }

    /**
     * Reads "1951/1952" or "8 MAR 1137/1138".
     *
     * @param string $dayAndMonth May be empty
     */
    private function parseTwoYears(string $dayAndMonth, int $year, int $yearTwo, bool $isJulian): ?GedcomDate
    {
        $first = $this->parseDay($dayAndMonth . $year);
        $second = $this->parseDay($dayAndMonth . $yearTwo);
        if ($first === null || $second === null || $yearTwo <= $year) {
            return null;
        }
        if ($first[1] >= 1 && $first[1] <= 3 && $yearTwo === $year + 1) {
            // In former times, the year often began in March. As for "1731/32", the first way to count is used.
            return new GedcomDate(DatePrecision::Exactly, ...$first, isJulian: $isJulian);
        }

        return new GedcomDate(DatePrecision::Between, ...$first, ...$second, isJulian: $isJulian);
    }

    /**
     * @return array{int, int, int}|null Day, month and year
     */
    private function parseDay(string $text): ?array
    {
        $day = $month = 0;
        $text = trim($text);
        if (preg_match('/^(?:(\d{1,2})\. ?)?(\d{1,2})\. ?(\d{3,4})$/', $text, $matches) === 1) {
            [$day, $month, $year] = [(int)$matches[1], (int)$matches[2], (int)$matches[3]];
            if ($month === 0) {
                return null;
            }
        } elseif (preg_match('/^(?:(?:(\d{1,2})\.? )?(\p{Lu}{3,9})\.? ?)?(\d{3,4})?(?:\/\d{2})?$/u', $text, $matches) === 1 && $text !== '') {
            // "1699/00" is a year with two ways to count its beginning, the first one is used.
            $day = (int)($matches[1] ?? 0);
            $year = (int)($matches[3] ?? 0);
            $monthName = $matches[2] ?? '';
            $month = self::MONTHS[$monthName] ?? 0;
            if (($monthName !== '' && $month === 0) || ($month === 0 && $year === 0)) {
                return null;
            }
        } else {
            return null;
        }
        // 29 February is possible if the year is unknown.
        if ($month > 12 || ($day > 0 && !checkdate($month, $day, $year ?: 2000))) {
            return null;
        }

        return [$day, $month, $year];
    }
}
