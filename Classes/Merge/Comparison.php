<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

use KBM\GyGedcom\Gedcom\Message;

/**
 * Result of the RecordComparer
 */
final class Comparison
{
    /**
     * @param array<int|string, list<Change>> $changes By identifier of the recognized person in the file
     * @param list<int> $newMarriages Numbers of the marriages in the import plan that are not in the family tree
     * @param list<int> $newRelations The same for further relations
     * @param list<Message> $messages Photos for which there is no space
     * @param array<int|string, int> $knownSources Uids of sources that are already in the family tree, by key in the import plan
     */
    public function __construct(
        public readonly array $changes,
        public readonly array $newMarriages,
        public readonly array $newRelations,
        public readonly array $messages = [],
        public readonly array $knownSources = []
    ) {
    }
}
