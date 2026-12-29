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
     * @param ImportPlan $additions New records. They may refer to the known people. The photos are also those of known people.
     * @param array<int|string, int> $knownPeople Uids of the recognized people by identifier in the file
     * @param array{marriage:array<int|string, int>, furtherrelation:array<int|string, int>} $positions Last position of
     *     the marriages and relations the known people already have
     * @param list<Change> $updates
     * @param list<string> $loop Names of people who would become their own ancestors
     * @param array<string, int> $files Uids of the photos that already exist in the family tree, by key in the additions
     * @param array<int|string, int> $knownSources The same for sources
     */
    public function __construct(
        public readonly ImportPlan $additions,
        public readonly array $knownPeople,
        public readonly array $positions,
        public readonly array $updates,
        public readonly array $loop,
        public readonly array $files = [],
        public readonly array $knownSources = []
    ) {
    }

    /**
     * @return array<string, int> By key of the label "merge.plan.<key>"
     */
    public function getCounts(): array
    {
        $changed = ['person' => [], 'marriage' => [], 'event' => [], 'furthername' => [], 'sourcedetail' => [], 'source' => []];
        foreach ($this->updates as $change) {
            $changed[$change->table][$change->uid] = true;
        }
        foreach (array_keys(array_intersect_key($this->additions->photos, $this->knownPeople)) as $id) {
            $changed['person'][$this->knownPeople[$id]] = true;
        }

        return [
            'newPeople' => count($this->additions->people),
            'changedPeople' => count($changed['person']),
            'values' => count($this->updates),
            'newMarriages' => count($this->additions->marriages),
            'changedMarriages' => count($changed['marriage']),
            'newEvents' => count($this->additions->events),
            'changedEvents' => count($changed['event']),
            'newNames' => count($this->additions->furtherNames),
            'changedNames' => count($changed['furthername']),
            'newSourceDetails' => count($this->additions->sourceDetails),
            'changedSourceDetails' => count($changed['sourcedetail']),
            'changedSources' => count($changed['source']),
            'newRelations' => count($this->additions->relations),
            'photos' => array_sum(array_map(count(...), $this->additions->photos)),
        ];
    }

    /**
     * Returns whether photos have to be saved in the file list.
     */
    public function hasNewFiles(): bool
    {
        return array_diff_key($this->additions->media, $this->files) !== [];
    }

    public function isEmpty(): bool
    {
        return array_sum($this->getCounts()) === 0;
    }
}
