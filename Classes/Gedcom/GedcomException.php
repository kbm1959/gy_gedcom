<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Gedcom;

/**
 * The file can not be read at all. The message is the key of a label in locallang.xlf.
 */
final class GedcomException extends \RuntimeException
{
    public function __construct(string $messageKey, public readonly string $argument = '')
    {
        parent::__construct($messageKey, 1798400001);
    }
}
