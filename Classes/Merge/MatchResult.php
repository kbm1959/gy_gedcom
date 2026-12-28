<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

/**
 * Result of the comparison of all people of a file with a family tree
 */
final class MatchResult
{
    /**
     * @param array<int|string, PersonMatch> $certain By identifier in the file
     * @param array<int|string, non-empty-list<PersonMatch>> $uncertain The most likely one first
     * @param list<int|string> $new Identifiers of people who are not in the family tree
     * @param list<int|string> $empty Identifiers of people without name and relatives, whom nobody can recognize. They are left out.
     * @param list<int|string> $skipped Identifiers of people the user leaves out
     */
    public function __construct(
        public readonly array $certain,
        public readonly array $uncertain,
        public readonly array $new,
        public readonly array $empty,
        public readonly array $skipped = []
    ) {
    }
}
