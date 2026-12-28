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
     * @param array<int|string, PersonMatch|null> $outside People who do not belong to the selected branch, null if they are not
     *     recognized. They are not merged, but the branch can be connected with the recognized ones.
     */
    public function __construct(
        public readonly array $certain,
        public readonly array $uncertain,
        public readonly array $new,
        public readonly array $empty,
        public readonly array $skipped = [],
        public readonly array $outside = []
    ) {
    }

    /**
     * @return array<int|string, int> Uids of all recognized people
     */
    public function getKnownPeople(): array
    {
        return array_map(static fn (PersonMatch $match): int => $match->uid, $this->certain + array_filter($this->outside));
    }
}
