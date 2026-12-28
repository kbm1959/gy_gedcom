<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Export;

/**
 * GEDCOM file and what the user should know about it
 */
final class ExportResult
{
    /**
     * @param array<string, int> $counts Number of records, key of the label "count.<key>" as key
     * @param array<string, array{count:int, examples:list<string>}> $remarks Data that is missing or changed in the
     *     file, key of the label "remark.<key>" as key
     * @param array<string, int> $files Uids of the photos and other files by the path used in the GEDCOM file
     * @param int $fileSize Size of all these files
     */
    public function __construct(
        public readonly string $content,
        public readonly array $counts,
        public readonly array $remarks,
        public readonly array $files = [],
        public readonly int $fileSize = 0
    ) {
    }
}
