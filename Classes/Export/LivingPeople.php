<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Export;

/**
 * What the export contains about living people
 */
enum LivingPeople: string
{
    case Complete = 'complete';
    case NamesOnly = 'names';
    case LeaveOut = 'none';
}
