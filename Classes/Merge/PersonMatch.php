<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

/**
 * Two people who may be the same, with the reasons for and against it
 */
final class PersonMatch
{
    /**
     * @param int|string $person Identifier in the file
     * @param int $uid Uid in the family tree
     * @param list<string> $reasons Keys of the labels "match.for.<key>"
     * @param list<string> $conflicts Keys of the labels "match.against.<key>". With a conflict, a match is never certain.
     */
    public function __construct(
        public readonly int|string $person,
        public readonly int $uid,
        public readonly float $score,
        public readonly array $reasons,
        public readonly array $conflicts
    ) {
    }
}
