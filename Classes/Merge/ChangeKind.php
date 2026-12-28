<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

/**
 * What a merge would do with a value of the file
 */
enum ChangeKind: string
{
    /** The family tree has no value yet */
    case Addition = 'addition';
    /** The file is more exact, for example "12 MAR 1850" instead of "1850" */
    case MoreExact = 'moreExact';
    /** Both have a different value */
    case Difference = 'difference';
}
