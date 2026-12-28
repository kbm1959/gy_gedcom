<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

/**
 * How well two dates of the same event fit together
 */
enum DateAgreement
{
    /** Same day */
    case Day;
    /** Same year, and nothing more is known on at least one side */
    case Year;
    /** Same year, but the day or the month differs */
    case AlmostDay;
    /** Same year, but the day and the month differ */
    case OtherDay;
    /** Both may be the same, for example "about 1850" and "1852" */
    case Possible;
    /** Different, see {@see EventDate::getGap()} */
    case Different;
}
