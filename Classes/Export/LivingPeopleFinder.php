<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Export;

use KBM\GyGedcom\Gedcom\DatePrecision;
use KBM\GyGedcom\Tree\FamilyTree;

/**
 * Finds people who may still be alive
 *
 * Many people have no dates at all. For them the latest possible year of birth is derived from their relatives: parents
 * are older than their children, and children are born during the life of their mother. Who is still unknown after that
 * counts as living, so nobody is published by mistake. Like in genealogy, somebody whose address is in use is alive. The own year of birth always takes precedence: a wrong date of a
 * relative must not make somebody older.
 */
final class LivingPeopleFinder
{
    private const MIN_PARENT_AGE = 12;
    private const MAX_MOTHER_AGE = 60;
    private const MAX_FATHER_AGE = 85;
    /** Enough for all generations, but wrong data like a person who is their own ancestor must not run forever */
    private const MAX_ROUNDS = 100;

    private const SIGNS_OF_DEATH = [
        'death_day', 'death_month', 'death_year', 'death_location', 'burial_day', 'burial_month', 'burial_year', 'burial_location',
    ];

    /**
     * @return array<int, bool> Living people by uid. The value tells whether the decision is based on a year.
     */
    public function find(FamilyTree $tree, int $livingAge, int $currentYear): array
    {
        $latestBirth = $this->findLatestBirthYears($tree);
        $living = [];
        foreach ($tree->people as $uid => $person) {
            if (!$this->isDead($person) && ($latestBirth[$uid] >= $currentYear - $livingAge || (int)$person['address_in_use'] === 1)) {
                $living[$uid] = $latestBirth[$uid] !== PHP_INT_MAX;
            }
        }

        return $living;
    }

    /**
     * @param array<string, mixed> $person
     */
    private function isDead(array $person): bool
    {
        foreach (self::SIGNS_OF_DEATH as $field) {
            if (FamilyTree::getUid($person[$field]) > 0) {
                return true;
            }
        }

        return (int)($person['deceased'] ?? 0) === 1 || trim((string)$person['death_reason']) !== '';
    }

    /**
     * @return array<int, int> PHP_INT_MAX if nothing is known
     */
    private function findLatestBirthYears(FamilyTree $tree): array
    {
        $latest = $latestDeath = $minimum = [];
        foreach ($tree->people as $uid => $person) {
            $minimum[$uid] = max((int)$person['birth_year'], (int)$person['birth_year_two']);
            $latest[$uid] = max($minimum[$uid], min($this->getLatestYear($person, 'birth'), $this->getLatestYear($person, 'baptism')));
            $latestDeath[$uid] = min($this->getLatestYear($person, 'death'), $this->getLatestYear($person, 'burial'));
        }
        foreach ($tree->marriages as $marriage) {
            $couple = [FamilyTree::getUid($marriage['self']), FamilyTree::getUid($marriage['spouse'])];
            $year = min($this->getLatestYear($marriage, 'marriage'), $latestDeath[$couple[0]], $latestDeath[$couple[1]]);
            foreach ($couple as $uid) {
                $latest[$uid] = max($minimum[$uid], min($latest[$uid], $this->add($year, -self::MIN_PARENT_AGE)));
            }
        }

        for ($round = 0, $isChanged = true; $isChanged && $round < self::MAX_ROUNDS; $round++) {
            $isChanged = false;
            foreach ($tree->people as $uid => $person) {
                foreach (['mother' => self::MAX_MOTHER_AGE, 'father' => self::MAX_FATHER_AGE] as $role => $maxAge) {
                    $parent = FamilyTree::getUid($person[$role]);
                    if (!isset($latest[$parent])) {
                        continue;
                    }
                    // A child may be born after the death of the father.
                    $ofChild = max($minimum[$uid], min(
                        $latest[$uid],
                        $this->add($latest[$parent], $maxAge),
                        $this->add($latestDeath[$parent], $role === 'father' ? 1 : 0)
                    ));
                    $ofParent = max($minimum[$parent], min($latest[$parent], $this->add($ofChild, -self::MIN_PARENT_AGE)));
                    $isChanged = $isChanged || $ofChild !== $latest[$uid] || $ofParent !== $latest[$parent];
                    $latest[$uid] = $ofChild;
                    $latest[$parent] = $ofParent;
                }
            }
        }

        return $latest;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function getLatestYear(array $row, string $event): int
    {
        $year = (int)$row[$event . '_year'];
        $hasLatestYear = $year > 0 && (int)$row[$event . '_precision'] !== DatePrecision::After->value;

        return $hasLatestYear ? max($year, (int)$row[$event . '_year_two']) : PHP_INT_MAX;
    }

    private function add(int $year, int $difference): int
    {
        return $year === PHP_INT_MAX ? PHP_INT_MAX : $year + $difference;
    }
}
