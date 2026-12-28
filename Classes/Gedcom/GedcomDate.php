<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Gedcom;

/**
 * Date of an event in the form the extension genealogy stores it. Unknown parts are 0.
 */
final class GedcomDate
{
    public function __construct(
        public readonly DatePrecision $precision,
        public readonly int $day,
        public readonly int $month,
        public readonly int $year,
        public readonly int $dayTwo = 0,
        public readonly int $monthTwo = 0,
        public readonly int $yearTwo = 0,
        public readonly bool $isJulian = false
    ) {
    }
}
