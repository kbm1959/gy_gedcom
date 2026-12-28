<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Gedcom;

/**
 * Something the user should know about the file
 */
final class Message
{
    /**
     * @param string $key Key of the label "message.<key>" in locallang.xlf
     * @param int $line Line of the file, 0 if the message belongs to the whole file
     */
    public function __construct(
        public readonly string $key,
        public readonly int $line = 0,
        public readonly string $detail = ''
    ) {
    }
}
