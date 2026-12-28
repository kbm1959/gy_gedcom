<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

/**
 * Limits a merge to a part of the file: one person with ancestors or descendants
 */
final class Branch
{
    public const ANCESTORS = 'ancestors';
    public const DESCENDANTS = 'descendants';
    public const BOTH = 'both';
    public const SCOPES = [self::ANCESTORS, self::DESCENDANTS, self::BOTH];

    /**
     * Returns the people of a branch. The partners of the person and of all descendants belong to it.
     *
     * @param array<int|string, PersonProfile> $people
     * @return array<int|string, true> By identifier in the file
     */
    public function find(array $people, int|string $start, string $scope): array
    {
        $branch = [$start => true];
        if ($scope !== self::DESCENDANTS) {
            $branch += $this->collect($people, $start, static fn (PersonProfile $person): array => [$person->father, $person->mother]);
        }
        if ($scope !== self::ANCESTORS) {
            $descendants = $this->collect($people, $start, static fn (PersonProfile $person): array => $person->children);
            foreach (array_keys($descendants) as $id) {
                $descendants += array_fill_keys($people[$id]->partners, true);
            }
            $branch += $descendants;
        }

        return array_intersect_key($branch, $people);
    }

    /**
     * Leaves out everybody else. Recognized people stay known, so the branch can be connected with them.
     *
     * @param array<int|string, true> $branch
     */
    public function limit(MatchResult $matches, array $branch): MatchResult
    {
        $isInside = static fn (int|string $id): bool => isset($branch[$id]);
        $select = static fn (array $ids): array => array_values(array_filter($ids, $isInside));
        $outside = array_diff_key($matches->certain, $branch);
        foreach ([array_keys($matches->uncertain), $matches->new, $matches->empty, $matches->skipped] as $ids) {
            $outside += array_fill_keys(array_filter($ids, static fn (int|string $id): bool => !$isInside($id)), null);
        }

        return new MatchResult(
            array_intersect_key($matches->certain, $branch),
            array_intersect_key($matches->uncertain, $branch),
            $select($matches->new),
            $select($matches->empty),
            $select($matches->skipped),
            $outside
        );
    }

    /**
     * @param array<int|string, PersonProfile> $people
     * @param \Closure(PersonProfile): array<int|string|null> $getNext
     * @return array<int|string, true>
     */
    private function collect(array $people, int|string $start, \Closure $getNext): array
    {
        $found = [$start => true];
        $open = [$start];
        while ($open !== []) {
            foreach ($getNext($people[array_pop($open)]) as $id) {
                if ($id !== null && isset($people[$id]) && !isset($found[$id])) {
                    $found[$id] = true;
                    $open[] = $id;
                }
            }
        }

        return $found;
    }
}
