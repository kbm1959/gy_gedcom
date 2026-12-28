<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Gedcom;

/**
 * Writes dates the way GEDCOM files need them, the opposite of the DateParser
 */
final class DateFormatter
{
    private const MONTHS = ['JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'];

    /**
     * Returns an empty text if nothing is known. A date without a year is written as text in brackets.
     */
    public function format(GedcomDate $date): string
    {
        $first = $this->formatDay($date->day, $date->month, $date->year);
        $second = $this->formatDay($date->dayTwo, $date->monthTwo, $date->yearTwo);
        if ($date->year === 0) {
            return $first === '' ? '' : '(' . $first . ')';
        }

        return match ($date->precision) {
            DatePrecision::Exactly => $first,
            DatePrecision::Before => 'BEF ' . $first,
            DatePrecision::After => 'AFT ' . $first,
            DatePrecision::About => 'ABT ' . $first,
            DatePrecision::Calculated => 'CAL ' . $first,
            DatePrecision::Estimated => 'EST ' . $first,
            // Without the second date it is still known that the first one is not exact.
            DatePrecision::Between => $date->yearTwo === 0 ? 'ABT ' . $first : 'BET ' . $first . ' AND ' . $second,
            DatePrecision::Timespan => 'FROM ' . $first . ($date->yearTwo === 0 ? '' : ' TO ' . $second),
        };
    }

    private function formatDay(int $day, int $month, int $year): string
    {
        $monthName = self::MONTHS[$month - 1] ?? '';
        $isValidDay = $monthName !== '' && $day > 0 && checkdate($month, $day, $year ?: 2000);

        return implode(' ', array_filter(
            [$isValidDay ? (string)$day : '', $monthName, $year > 0 ? sprintf('%03d', $year) : ''],
            static fn (string $part): bool => $part !== ''
        ));
    }
}
