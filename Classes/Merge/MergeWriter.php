<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

use KBM\Genealogy\Domain\SourceDetails;
use KBM\GyGedcom\Import\PersonLabel;
use KBM\GyGedcom\Import\PhotoReferenceWriter;
use KBM\GyGedcom\Import\RecordDraft;
use KBM\GyGedcom\Tree\FamilyTree;
use KBM\GyGedcom\Tree\FamilyTreeFinder;
use KBM\GyGedcom\Tree\PhotoLoader;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Changes people, marriages, events, further names and sources of the family tree and records the old values for {@see MergeUndo}
 *
 * Call this in a transaction, after the ImportWriter has saved the new records.
 *
 * @phpstan-type Value array{field:string, detail:string, old:array<string, mixed>, new:array<string, mixed>, added:string}
 * @phpstan-type Link array{field:string, table:string, old:list<int>, new:list<int>}
 * @phpstan-type Update array{table:string, uid:int, label:string, newLabel:string, values:list<Value>, links:list<Link>, counters:array<string, int>, photos:array<int, string>}
 */
final class MergeWriter
{
    public const LINK_TABLES = [
        'first_name' => 'tx_genealogy_person_givennames_mm',
        'title' => 'tx_genealogy_person_titles_mm',
        'name_suffix' => 'tx_genealogy_person_namesuffixes_mm',
    ];
    private const EVENTS = ['birth', 'baptism', 'death', 'burial', 'marriage', 'divorce', 'event'];
    private const DATE_PARTS = ['precision', 'day', 'month', 'year', 'day_two', 'month_two', 'year_two'];
    /** Fields with several records */
    private const LISTS = [
        'profession', 'birth_name_source', 'birth_source', 'baptism_source', 'death_source', 'burial_source', 'marriage_source', 'divorce_source', 'event_source',
        'name_source',
    ];
    /** Fields that get the name of the file above the new text */
    private const COMMENTS = ['comment', 'm_comment'];

    private Connection $connection;
    /** @var array<string, array<int|string, int>> Uids by table and key */
    private array $uids = [];
    /** @var \Closure(RecordDraft): string Returns the zip code the address of a person of the file needs */
    private \Closure $getAddressZip;

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly PhotoReferenceWriter $photoReferenceWriter
    ) {
    }

    /**
     * @param array<string, array<int|string, int>> $uids Result of ImportWriter::getUids()
     * @param array<string, int> $files Uids of the photos by key of the plan
     * @param string $remark Heading of the text added to comments
     * @param string $unknown Text for unknown parts of the label of a person
     * @param \Closure(RecordDraft): string $getAddressZip Returns the zip code the address of a person of the file needs
     * @return list<Update>
     */
    public function write(MergePlan $plan, FamilyTree $tree, array $uids, array $files, string $remark, string $unknown, \Closure $getAddressZip): array
    {
        $this->connection = $this->connectionPool->getConnectionForTable(FamilyTreeFinder::TABLE_PREFIX . 'person');
        $this->uids = $uids;
        $this->getAddressZip = $getAddressZip;
        $counters = $this->countNewRecords($plan);
        $photos = [];
        foreach (array_intersect_key($plan->additions->photos, $plan->knownPeople) as $id => $photosOfPerson) {
            // Damaged files were not saved.
            $photos[$plan->knownPeople[$id]] = array_values(array_filter($photosOfPerson, static fn (array $photo): bool => isset($files[$photo['media']])));
        }
        $photos = array_filter($photos);
        $rows = ['person' => $tree->people, 'marriage' => $tree->marriages, 'event' => [], 'furthername' => [], 'sourcedetail' => [], 'source' => $tree->sources];
        foreach ($tree->events as $eventsByOwner) {
            foreach ($eventsByOwner as $events) {
                $rows['event'] += array_column($events, null, 'uid');
            }
        }
        foreach ($tree->furtherNames as $names) {
            $rows['furthername'] += array_column($names, null, 'uid');
        }
        foreach ($tree->sourceDetails as $detailsByOwner) {
            foreach ($detailsByOwner as $details) {
                $rows['sourcedetail'] += array_column($details, null, 'uid');
            }
        }
        $changes = [
            'person' => array_fill_keys(array_keys(($counters['person'] ?? []) + $photos), []),
            'marriage' => array_fill_keys(array_keys($counters['marriage'] ?? []), []),
            'event' => [],
            'furthername' => [],
            'sourcedetail' => [],
            'source' => [],
        ];
        foreach ($plan->updates as $change) {
            $changes[$change->table][$change->uid][] = $change;
        }

        $updates = [];
        foreach ($changes as $table => $changesByUid) {
            foreach ($changesByUid as $uid => $changesOfRecord) {
                $row = $rows[$table][$uid];
                if (in_array($table, ['event', 'furthername', 'sourcedetail'], true)) {
                    $row['label_name'] = $this->getOwnerName($tree, $row);
                }
                $isPerson = $table === 'person';
                $photosOfRecord = $isPerson ? $photos[$uid] ?? [] : [];
                $update = $this->update($table, $row, $changesOfRecord, $counters[$table][$uid] ?? [], $photosOfRecord, $tree, $remark, $unknown);
                $references = $photosOfRecord === [] ? [] : $this->photoReferenceWriter->write(
                    $this->connection,
                    $uid,
                    (int)$row['pid'],
                    $photosOfRecord,
                    $files,
                    $this->findPhotoPositions($uid)
                );
                $updates[] = [...$update, 'photos' => $references];
            }
        }

        return $updates;
    }

    /**
     * @return array<string, int> Last position of the photos by field
     */
    private function findPhotoPositions(int $person): array
    {
        $rows = $this->connection->select(
            ['fieldname', 'sorting_foreign'],
            'sys_file_reference',
            ['uid_foreign' => $person, 'tablenames' => FamilyTreeFinder::TABLE_PREFIX . 'person', 'deleted' => 0],
            [],
            ['sorting_foreign' => 'ASC']
        );

        return array_map(intval(...), $rows->fetchAllKeyValue());
    }

    /**
     * @return array<string, array<int, array<string, int>>> Number of new marriages, relations, events, further names and source details by table, uid and field
     */
    private function countNewRecords(MergePlan $plan): array
    {
        $counters = [];
        foreach (['partners' => [$plan->additions->marriages, 'self', 'spouse'], 'relation' => [$plan->additions->relations, 'rself', 'relation']] as $field => [$drafts, $self, $other]) {
            foreach ($drafts as $draft) {
                foreach ([$draft->getKey($self), $draft->getKey($other)] as $id) {
                    if (isset($plan->knownPeople[$id])) {
                        $uid = $plan->knownPeople[$id];
                        $counters['person'][$uid][$field] = ($counters['person'][$uid][$field] ?? 0) + 1;
                    }
                }
            }
        }
        foreach ($plan->additions->events as ['table' => $table, 'uid' => $uid]) {
            $counters[$table][$uid]['events'] = ($counters[$table][$uid]['events'] ?? 0) + 1;
        }

        foreach ($plan->additions->furtherNames as ['uid' => $uid]) {
            $counters['person'][$uid]['further_names'] = ($counters['person'][$uid]['further_names'] ?? 0) + 1;
        }
        $owners = [
            ...array_column($plan->additions->sourceDetails, 'owner'),
            ...array_merge(...array_map(static fn (array $event): array => array_fill(0, count($event['draft']->sourceDetails), [$event['table'], $event['uid']]), $plan->additions->events)),
            ...array_merge(...array_map(static fn (array $name): array => array_fill(0, count($name['draft']->sourceDetails), ['person', $name['uid']]), $plan->additions->furtherNames)),
        ];
        foreach ($owners as [$table, $uid]) {
            $counters[$table][$uid][SourceDetails::FIELD] = ($counters[$table][$uid][SourceDetails::FIELD] ?? 0) + 1;
        }

        return $counters;
    }

    /**
     * Returns the person an event, a further name or source details belong to, for messages.
     *
     * @param array<string, mixed> $record
     */
    private function getOwnerName(FamilyTree $tree, array $record): string
    {
        $person = (int)$record['person'] ?: FamilyTree::getUid($tree->marriages[(int)($record['marriage'] ?? 0)]['self'] ?? 0);

        return (string)($tree->people[$person]['label_name'] ?? '');
    }

    /**
     * @param array<string, mixed> $row
     * @param list<Change> $changes
     * @param array<string, int> $counters
     * @param list<array{field:string, ...}> $photos
     * @return array{table:string, uid:int, label:string, newLabel:string, values:list<Value>, links:list<Link>, counters:array<string, int>}
     */
    private function update(string $table, array $row, array $changes, array $counters, array $photos, FamilyTree $tree, string $remark, string $unknown): array
    {
        $uid = (int)$row['uid'];
        $values = $links = $columns = [];
        $givenNames = $table === 'person' ? $tree->getLinkedNames('first_name', 'givennames', $uid) : '';
        $surname = $table === 'person' ? $tree->getName('surnames', $row['birth_name']) : '';
        $hasNewLabel = false;
        foreach ($changes as $change) {
            if (isset(self::LINK_TABLES[$change->field])) {
                $links[] = $link = $this->buildLink($change, $tree->links[$change->field][$uid] ?? []);
                $columns[$change->field] = count($link['new']);
                $givenNames = $change->field === 'first_name' ? implode(' ', $change->draft?->references['first_name']['keys'] ?? []) : $givenNames;
            } else {
                $values[] = $value = $this->buildValue($change, $row, $remark);
                $columns = [...$columns, ...$value['new']];
                $surname = $change->field === 'birth_name' ? (string)$change->draft?->getKey('birth_name') : $surname;
            }
            $hasNewLabel = $hasNewLabel || in_array($change->field, ['first_name', 'birth_name', 'birth'], true);
        }
        foreach ($counters as $field => $count) {
            $columns[$field] = (int)$row[$field] + $count;
        }
        foreach (array_diff_key(array_count_values(array_column($photos, 'field')), [PhotoLoader::POSTER => 0]) as $field => $count) {
            $columns[$field] = (int)$row[$field] + $count;
        }
        $label = (string)($row['label_name'] ?? '');
        $newLabel = $hasNewLabel ? PersonLabel::build($surname, $givenNames, [...$row, ...$columns], $unknown) : $label;
        if ($newLabel !== $label) {
            $columns['label_name'] = $newLabel;
        }

        // Nothing is overwritten if somebody saved the record after it was compared.
        $count = $this->connection->update(
            FamilyTreeFinder::TABLE_PREFIX . $table,
            [...$columns, 'tstamp' => $GLOBALS['EXEC_TIME']],
            ['uid' => $uid, 'tstamp' => (int)$row['tstamp'], 'deleted' => 0]
        );
        if ($count !== 1) {
            throw new \RuntimeException('A record was changed by somebody else in the meantime: ' . ($label ?: $table . ' ' . $uid), 1798560001);
        }
        foreach ($links as $link) {
            self::replaceLinks($this->connection, $link['table'], $uid, $link['new']);
        }

        return ['table' => $table, 'uid' => $uid, 'label' => $label, 'newLabel' => $newLabel, 'values' => $values, 'links' => $links, 'counters' => $counters];
    }

    /**
     * @param list<int> $old
     * @return Link
     */
    private function buildLink(Change $change, array $old): array
    {
        $new = $this->resolve($change);

        return [
            'field' => $change->field,
            'table' => self::LINK_TABLES[$change->field],
            'old' => $old,
            // Given names are one text, so all of them are replaced. Titles are added.
            'new' => array_values(array_unique($change->field === 'first_name' ? $new : [...$old, ...$new])),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return Value
     */
    private function buildValue(Change $change, array $row, string $remark): array
    {
        $field = $change->field;
        $fields = $change->draft->fields ?? [];
        $added = '';
        if (in_array($field, self::EVENTS, true)) {
            $new = [];
            foreach (self::DATE_PARTS as $part) {
                $new[$field . '_' . $part] = (int)($fields[$field . '_' . $part] ?? 0);
            }
        } elseif ($change->text !== '') {
            $current = rtrim((string)$row[$field]);
            $added = in_array($field, self::COMMENTS, true) ? $remark . "\n" . $change->text : $change->text;
            $added = match (true) {
                $current === '' => $added,
                in_array($field, self::COMMENTS, true) => "\n\n" . $added,
                default => "\n" . $added,
            };
            $new = [$field => $current . $added];
        } elseif (in_array($field, self::LISTS, true)) {
            $new = [$field => implode(',', array_unique([...FamilyTree::getUids($row[$field]), ...$this->resolve($change)]))];
        } elseif (isset($change->draft?->references[$field])) {
            $new = [$field => (string)($this->resolve($change)[0] ?? '')];
            if ($field === 'city') {
                $new += ['address_zip' => ($this->getAddressZip)($change->draft)] + $this->getCoordinates($fields);
            }
        } elseif ($field === 'address_zip') {
            // The value of the file may come from its place, so it is no field of the draft.
            $new = [$field => $change->fileValue];
        } elseif ($field === 'address_latitude') {
            $new = $this->getCoordinates($fields);
        } else {
            $new = [$field => $fields[$field]];
            if ($field === 'address') {
                // The old coordinates do not belong to the new address.
                $new += $this->getCoordinates($fields);
                if (($fields['address_in_use'] ?? 0) === 1) {
                    $new['address_in_use'] = 1;
                }
            }
        }

        return ['field' => $field, 'detail' => $change->detail, 'old' => array_intersect_key($row, $new), 'new' => $new, 'added' => $added];
    }

    /**
     * @param array<string, int|string> $fields
     * @return array<string, string>
     */
    private function getCoordinates(array $fields): array
    {
        return ['address_latitude' => (string)($fields['address_latitude'] ?? ''), 'address_longitude' => (string)($fields['address_longitude'] ?? '')];
    }

    /**
     * @return list<int>
     */
    private function resolve(Change $change): array
    {
        $reference = $change->draft->references[$change->field] ?? throw new \LogicException('No reference for ' . $change->field, 1798560002);

        return array_map(fn (string $key): int => $this->uids[$reference['table']][$key], $change->items ?: $reference['keys']);
    }

    /**
     * @param list<int> $foreignUids
     */
    public static function replaceLinks(Connection $connection, string $table, int $uid, array $foreignUids): void
    {
        $connection->delete($table, ['uid_local' => $uid]);
        foreach ($foreignUids as $index => $foreignUid) {
            $connection->insert($table, ['uid_local' => $uid, 'uid_foreign' => $foreignUid, 'sorting' => $index + 1]);
        }
    }
}
