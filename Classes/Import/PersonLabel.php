<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use KBM\Genealogy\UserFuncs\PostProcessLabel;

/**
 * Builds the same label as the extension genealogy, for example "Muster, Anna Maria (01.02.1803)"
 */
final class PersonLabel
{
    /**
     * @param array<string, mixed> $fields Contains the date of birth
     */
    public static function build(string $surname, string $givenNames, array $fields): string
    {
        $day = (int)($fields['birth_day'] ?? 0);
        $month = (int)($fields['birth_month'] ?? 0);
        $year = (int)($fields['birth_year'] ?? 0);
        $date = $day + $month + $year === 0 ? PostProcessLabel::UNKNOWN : sprintf(
            '%s.%s.%s',
            $day === 0 ? 'xx' : sprintf('%02d', $day),
            $month === 0 ? 'xx' : sprintf('%02d', $month),
            $year === 0 ? 'xxxx' : ($day > 0 && $month > 0 ? sprintf('%04d', $year) : $year)
        );

        return mb_substr(sprintf('%s, %s (%s)', $surname ?: PostProcessLabel::UNKNOWN, $givenNames ?: PostProcessLabel::UNKNOWN, $date), 0, 255);
    }
}
