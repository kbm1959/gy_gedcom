<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Gedcom;

/**
 * Precision of a date with the values the extension genealogy stores
 */
enum DatePrecision: int
{
    case Exactly = 0;
    case Before = 1;
    case After = 2;
    case Between = 3;
    case About = 4;
    case Calculated = 5;
    case Estimated = 6;
    case Timespan = 7;
}
