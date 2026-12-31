<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

use KBM\Genealogy\Domain\SourceDetails;
use KBM\GyGedcom\Import\ImportPlan;
use KBM\GyGedcom\Import\RecordDraft;
use KBM\GyGedcom\Tree\EventTypes;
use KBM\GyGedcom\Tree\FamilyTree;
use KBM\GyGedcom\Tree\PhotoLoader;

/**
 * Selects what will be saved: the new people with their families and the values the user wants to have
 */
final class MergePlanner
{
    /**
     * @param array<string, int> $files Uids of photos that already exist in the family tree, by key of the import plan
     */
    public function build(ImportPlan $plan, FamilyTree $tree, MatchResult $matches, Comparison $comparison, array $files = []): MergePlan
    {
        $known = $matches->getKnownPeople();
        $included = $known + array_fill_keys($matches->new, 0);
        $isIncluded = static fn (string $id): bool => isset($included[$id]);

        $additions = new ImportPlan();
        $additions->isOwnFile = $plan->isOwnFile;
        foreach ($matches->new as $id) {
            $person = clone $plan->people[$id];
            foreach (['father', 'mother'] as $role) {
                if (!$isIncluded($person->getKey($role))) {
                    unset($person->references[$role]);
                }
            }
            $additions->people[$id] = $person;
            if (isset($plan->photos[$id])) {
                $additions->photos[$id] = $plan->photos[$id];
            }
        }

        $updates = $refused = $newEvents = $newNames = $newSourceDetails = [];
        foreach ($comparison->changes as $id => $changes) {
            foreach ($changes as $change) {
                if ($change->field === 'partner') {
                    if (!$change->isTaken) {
                        $refused[] = $change->draft;
                    }
                } elseif (in_array($change->field, ['newEvent', 'similarEvent'], true)) {
                    if ($change->isTaken) {
                        $newEvents[] = $change;
                    }
                } elseif ($change->field === 'newName') {
                    if ($change->isTaken) {
                        $newNames[] = $change;
                    }
                } elseif ($change->isSourceDetail()) {
                    if ($change->isTaken && $this->hasSource($change, $changes)) {
                        $newSourceDetails[] = $change;
                    }
                } elseif ($change->isTaken && $change->photo !== null) {
                    $additions->photos[$id][] = $change->photo;
                } elseif ($change->isTaken) {
                    $updates[] = $change;
                }
            }
        }
        foreach ($comparison->newMarriages as $index) {
            if (!in_array($plan->marriages[$index], $refused, true)) {
                $additions->marriages[] = $plan->marriages[$index];
            }
        }
        foreach ($comparison->newRelations as $index) {
            $additions->relations[] = $plan->relations[$index];
        }
        $this->addEvents($additions, $tree, $newEvents);
        $this->addFurtherNames($additions, $tree, $newNames);
        $this->addSourceDetails($additions, $tree, $newSourceDetails);
        $this->addUsedRecords($plan, $additions, $updates);
        foreach ($additions->photos as $id => $photos) {
            // A poster makes no sense if its media file is not taken.
            $mediaFiles = array_column(array_filter($photos, static fn (array $photo): bool => $photo['field'] === 'media'), 'media');
            $additions->photos[$id] = $photos = array_values(array_filter($photos, static fn (array $photo): bool => $photo['field'] !== PhotoLoader::POSTER
                || ($photo['owner'] ?? 0) > 0 || in_array($photo['posterOf'] ?? '', $mediaFiles, true)));
            $additions->media += array_intersect_key($plan->media, array_fill_keys(array_column($photos, 'media'), true));
        }
        $additions->photos = array_filter($additions->photos);

        return new MergePlan($additions, $known, $this->findPositions($tree, $known), $updates, $this->findLoop($tree, $known, $additions, $updates), array_intersect_key($files, $additions->media), $comparison->knownSources);
    }

    /**
     * Adds events to people and marriages of the family tree, after the events they already have.
     *
     * @param list<Change> $changes
     */
    private function addEvents(ImportPlan $additions, FamilyTree $tree, array $changes): void
    {
        $sorting = [];
        foreach ($changes as $change) {
            $rows = $tree->events[$change->table === 'person' ? EventTypes::PERSON : EventTypes::COUPLE][$change->uid] ?? [];
            $position = $sorting[$change->table][$change->uid] ?? max([0, ...array_map(intval(...), array_column($rows, 'sorting'))]);
            $sorting[$change->table][$change->uid] = ++$position;
            $additions->events[] = ['table' => $change->table, 'uid' => $change->uid, 'sorting' => $position, 'draft' => $change->draft ?? throw new \LogicException('No event', 1798560004)];
        }
    }

    /**
     * Adds further names to people of the family tree, after the names they already have.
     *
     * @param list<Change> $changes
     */
    private function addFurtherNames(ImportPlan $additions, FamilyTree $tree, array $changes): void
    {
        $sorting = [];
        foreach ($changes as $change) {
            $position = $sorting[$change->uid] ?? max([0, ...array_map(intval(...), array_column($tree->furtherNames[$change->uid] ?? [], 'sorting'))]);
            $sorting[$change->uid] = ++$position;
            $additions->furtherNames[] = ['uid' => $change->uid, 'sorting' => $position, 'draft' => $change->draft ?? throw new \LogicException('No name', 1798560005)];
        }
    }

    /**
     * Returns whether the list of sources of the record will contain the source. The user may have refused it.
     *
     * @param list<Change> $changes All changes for the same person
     */
    private function hasSource(Change $change, array $changes): bool
    {
        $list = SourceDetails::LISTS[$change->table][(string)($change->draft->fields['fact'] ?? '')] ?? '';
        if ($change->source > 0 || $list === '') {
            return true;
        }
        foreach ($changes as $other) {
            if ($other->table === $change->table && $other->uid === $change->uid && $other->field === $list) {
                return $other->isTaken;
            }
        }

        return false;
    }

    /**
     * Adds source details to records of the family tree.
     *
     * @param list<Change> $changes
     */
    private function addSourceDetails(ImportPlan $additions, FamilyTree $tree, array $changes): void
    {
        foreach ($changes as $change) {
            $additions->sourceDetails[] = [
                'table' => $change->table,
                'uid' => $change->uid,
                'owner' => $tree->findOwner($change->table, $change->uid),
                'draft' => $change->draft ?? throw new \LogicException('No source details', 1798560006),
                'source' => $change->source,
            ];
        }
    }

    /**
     * Adds names, places and sources, but only those that will be used.
     *
     * @param list<Change> $updates
     */
    private function addUsedRecords(ImportPlan $plan, ImportPlan $additions, array $updates): void
    {
        $references = [];
        foreach ([...$additions->people, ...$additions->marriages, ...array_column($additions->events, 'draft'), ...array_column($additions->furtherNames, 'draft')] as $draft) {
            foreach ([$draft, ...$draft->events, ...$draft->furtherNames] as $record) {
                foreach ([$record, ...$record->sourceDetails] as $recordOrDetail) {
                    array_push($references, ...array_values($recordOrDetail->references));
                }
            }
        }
        foreach ($additions->sourceDetails as ['draft' => $draft, 'source' => $source]) {
            array_push($references, ...($source > 0 ? [] : array_values($draft->references)));
        }
        foreach ($updates as $change) {
            $reference = $change->draft?->references[$change->field] ?? null;
            if ($reference !== null) {
                $references[] = ['table' => $reference['table'], 'keys' => $change->items ?: $reference['keys']];
            }
        }
        foreach ($references as ['table' => $table, 'keys' => $keys]) {
            foreach ($keys as $key) {
                match ($table) {
                    'person' => null,
                    'location' => $additions->places[$key] = $plan->places[$key],
                    'source' => $additions->sources[$key] = $plan->sources[$key],
                    default => $additions->names[$table][$key] = true,
                };
                // Names and places can have a source, too.
                $source = $table === 'location' ? $plan->places[$key]->getKey('lo_source') : $plan->nameDetails[$table][$key]['source'] ?? '';
                if ($source !== '') {
                    $additions->sources[$source] = $plan->sources[$source];
                }
                if (isset($plan->nameDetails[$table][$key])) {
                    $additions->nameDetails[$table][$key] = $plan->nameDetails[$table][$key];
                }
            }
        }
    }

    /**
     * @param array<int|string, int> $known
     * @return array{marriage:array<int|string, int>, furtherrelation:array<int|string, int>}
     */
    private function findPositions(FamilyTree $tree, array $known): array
    {
        $ids = array_flip($known);
        $positions = ['marriage' => [], 'furtherrelation' => []];
        foreach (['marriage' => [$tree->marriages, 'self', 'spouse'], 'furtherrelation' => [$tree->relations, 'rself', 'relation']] as $table => [$rows, $self, $other]) {
            foreach ($rows as $row) {
                foreach ([$self, $other] as $field) {
                    $id = $ids[FamilyTree::getUid($row[$field])] ?? null;
                    if ($id !== null) {
                        $positions[$table][$id] = max($positions[$table][$id] ?? 0, (int)$row['sorting_' . $field]);
                    }
                }
            }
        }

        return $positions;
    }

    /**
     * New parents can make somebody their own ancestor. Lists of ancestors would never end then.
     *
     * @param array<int|string, int> $known
     * @param list<Change> $updates
     * @return list<string>
     */
    private function findLoop(FamilyTree $tree, array $known, ImportPlan $additions, array $updates): array
    {
        // People of the family tree have their uid as key here, new people "@" and their identifier.
        $getKey = static fn (string $id): int|string => $known[$id] ?? '@' . $id;
        $parents = [];
        foreach ($tree->people as $uid => $person) {
            $parents[$uid] = ['father' => FamilyTree::getUid($person['father']), 'mother' => FamilyTree::getUid($person['mother'])];
        }
        $starts = [];
        foreach ($updates as $change) {
            if (in_array($change->field, ['father', 'mother'], true) && $change->draft !== null) {
                $parents[$change->uid][$change->field] = $getKey($change->draft->getKey($change->field));
                $starts[] = $change->uid;
            }
        }
        foreach ($additions->people as $id => $person) {
            $parents['@' . $id] = array_map($getKey, array_filter([$person->getKey('father'), $person->getKey('mother')], static fn (string $key): bool => $key !== ''));
        }

        // A new loop contains at least one person of the family tree with a new parent.
        foreach ($starts as $start) {
            $children = [$start => null];
            $next = [$start];
            while ($next !== []) {
                $current = array_pop($next);
                foreach ($parents[$current] ?? [] as $parent) {
                    if ($parent === $start) {
                        $loop = [];
                        for ($person = $current; $person !== null; $person = $children[$person]) {
                            $loop[] = is_int($person) ? (string)$tree->people[$person]['label_name'] : $this->getName($additions->people[substr($person, 1)]);
                        }

                        return $loop;
                    }
                    if ($parent !== 0 && !array_key_exists($parent, $children)) {
                        $children[$parent] = $current;
                        $next[] = $parent;
                    }
                }
            }
        }

        return [];
    }

    private function getName(RecordDraft $person): string
    {
        return trim($person->getKey('birth_name') . ', ' . implode(' ', $person->references['first_name']['keys'] ?? []), ', ');
    }
}
