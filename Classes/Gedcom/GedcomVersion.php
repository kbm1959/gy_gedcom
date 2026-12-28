<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Gedcom;

/**
 * Versions the export can write
 */
enum GedcomVersion: string
{
    /** Read by nearly all programs */
    case V551 = '5.5.1';
    case V555 = '5.5.5';
}
