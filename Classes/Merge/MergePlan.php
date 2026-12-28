<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

use KBM\GyGedcom\Import\ImportPlan;

/**
 * Everything a merge will save
 */
final class MergePlan
{
    /**
     * @param ImportPlan $additions New records. They may refer to the known people.
     * @param array<int|string, int> $knownPeople Uids of the recognized people by identifier in the file
     * @param array{marriage:array<int|string, int>, furtherrelation:array<int|string, int>} $positions Last position of
     *     the marriages and relations the known people already have
     * @param list<Change> $updates
     * @param list<string> $loop Names of people who would become their own ancestors
     */
    public function __construct(
        public readonly ImportPlan $additions,
        public readonly array $knownPeople,
        public readonly array $positions,
        public readonly array $updates,
        public readonly array $loop
    ) {
    }

    /**
     * @return array<string, int> By key of the label "merge.plan.<key>"
     */
    public function getCounts(): array
    {
        $changed = ['person' => [], 'marriage' => []];
        foreach ($this->updates as $change) {
            $changed[$change->table][$change->uid] = true;
        }

        return [
            'newPeople' => count($this->additions->people),
            'changedPeople' => count($changed['person']),
            'values' => count($this->updates),
            'newMarriages' => count($this->additions->marriages),
            'changedMarriages' => count($changed['marriage']),
            'newRelations' => count($this->additions->relations),
        ];
    }

    public function isEmpty(): bool
    {
        return array_sum($this->getCounts()) === 0;
    }
}
