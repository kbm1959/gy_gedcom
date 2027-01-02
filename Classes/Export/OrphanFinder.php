<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Export;

use KBM\GyGedcom\Tree\FamilyTree;

/**
 * Finds people without a connection to the family tree, and denominations, professions and titles that nobody uses
 */
final class OrphanFinder
{
    public const TABLES = ['person', 'denomination', 'profession', 'titles'];

    /** Larger groups of people are branches of their own. */
    private const MAX_GROUP_SIZE = 10;

    /**
     * @return array<string, array<int, list<int>>> By table and uid. The list contains the other people of a small group, which are connected only with each other.
     */
    public function find(FamilyTree $tree): array
    {
        $used = ['denomination' => [], 'profession' => [], 'titles' => []];
        foreach ($tree->people as $uid => $person) {
            $used['denomination'] += array_fill_keys(FamilyTree::getUids($person['denomination']), true);
            $used['profession'] += array_fill_keys(FamilyTree::getUids($person['profession']), true);
            $used['titles'] += array_fill_keys($tree->links['title'][$uid] ?? [], true);
        }

        $orphans = ['person' => $this->findPeople($tree)];
        foreach ($used as $table => $uids) {
            $own = array_filter(
                $tree->nameDetails[$table] ?? [],
                static fn (array $details, int $uid): bool => ($details['isOwn'] ?? false) && !isset($uids[$uid]) && trim($tree->names[$table][$uid] ?? '') !== '',
                ARRAY_FILTER_USE_BOTH
            );
            $orphans[$table] = array_map(static fn (): array => [], $own);
        }

        return $orphans;
    }

    /**
     * @return array<int, list<int>>
     */
    private function findPeople(FamilyTree $tree): array
    {
        $neighbours = [];
        $connect = static function (int $one, int $two) use (&$neighbours, $tree): void {
            if (isset($tree->people[$one], $tree->people[$two])) {
                $neighbours[$one][] = $two;
                $neighbours[$two][] = $one;
            }
        };
        foreach ($tree->people as $uid => $person) {
            $connect($uid, FamilyTree::getUid($person['mother']));
            $connect($uid, FamilyTree::getUid($person['father']));
        }
        foreach ($tree->marriages as $marriage) {
            $connect(FamilyTree::getUid($marriage['self']), FamilyTree::getUid($marriage['spouse']));
        }
        foreach ($tree->relations as $relation) {
            $connect(FamilyTree::getUid($relation['rself']), FamilyTree::getUid($relation['relation']));
        }

        $groups = $isVisited = [];
        foreach (array_keys($tree->people) as $start) {
            if (isset($isVisited[$start])) {
                continue;
            }
            $group = [$start];
            $isVisited[$start] = true;
            // The group grows during the loop.
            for ($index = 0; $index < count($group); $index++) {
                foreach ($neighbours[$group[$index]] ?? [] as $neighbour) {
                    if (!isset($isVisited[$neighbour])) {
                        $isVisited[$neighbour] = true;
                        $group[] = $neighbour;
                    }
                }
            }
            $groups[] = $group;
        }
        usort($groups, static fn (array $left, array $right): int => count($right) <=> count($left));
        // The largest group is the family tree itself.
        if (count($groups[0] ?? []) > 1) {
            array_shift($groups);
        }

        $people = [];
        foreach ($groups as $group) {
            if (count($group) <= self::MAX_GROUP_SIZE) {
                foreach ($group as $uid) {
                    $people[$uid] = array_values(array_diff($group, [$uid]));
                }
            }
        }

        return $people;
    }
}
