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
     * @param list<array{table:string, items:non-empty-list<array{uid:int, title:string, info:string, isSkipped:bool}>, uids:string, exported:int, count:int, more:int}> $orphans
     *     Orphaned records by table. "uids" are those of the items, "more" is the number of records without an item, which are always exported.
     */
    public function __construct(
        public readonly string $content,
        public readonly array $counts,
        public readonly array $remarks,
        public readonly array $files = [],
        public readonly int $fileSize = 0,
        public readonly array $orphans = []
    ) {
    }
}
