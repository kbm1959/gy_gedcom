<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

use KBM\GyGedcom\Import\PersonLabel;
use KBM\GyGedcom\Tree\FamilyTree;
use KBM\GyGedcom\Tree\FamilyTreeFinder;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Changes people and marriages of the family tree and records the old values for {@see MergeUndo}
 *
 * Call this in a transaction, after the ImportWriter has saved the new records.
 *
 * @phpstan-type Value array{field:string, detail:string, old:array<string, mixed>, new:array<string, mixed>, added:string}
 * @phpstan-type Link array{field:string, table:string, old:list<int>, new:list<int>}
 * @phpstan-type Update array{table:string, uid:int, label:string, newLabel:string, values:list<Value>, links:list<Link>, counters:array<string, int>}
 */
final class MergeWriter
{
    public const LINK_TABLES = [
        'first_name' => 'tx_genealogy_person_givennames_mm',
        'title' => 'tx_genealogy_person_titles_mm',
        'name_suffix' => 'tx_genealogy_person_namesuffixes_mm',
    ];
    private const EVENTS = ['birth', 'baptism', 'death', 'burial', 'marriage', 'divorce'];
    private const DATE_PARTS = ['precision', 'day', 'month', 'year', 'day_two', 'month_two', 'year_two'];
    /** Fields with several records */
    private const LISTS = [
        'life_location', 'profession', 'birth_source', 'baptism_source', 'death_source', 'burial_source', 'marriage_source', 'divorce_source',
    ];
    /** Fields that get the name of the file above the new text */
    private const COMMENTS = ['comment', 'm_comment'];

    private Connection $connection;
    /** @var array<string, array<int|string, int>> Uids by table and key */
    private array $uids = [];

    public function __construct(private readonly ConnectionPool $connectionPool)
    {
    }

    /**
     * @param array<string, array<int|string, int>> $uids Result of ImportWriter::getUids()
     * @param string $remark Heading of the text added to comments
     * @param string $unknown Text for unknown parts of the label of a person
     * @return list<Update>
     */
    public function write(MergePlan $plan, FamilyTree $tree, array $uids, string $remark, string $unknown): array
    {
        $this->connection = $this->connectionPool->getConnectionForTable(FamilyTreeFinder::TABLE_PREFIX . 'person');
        $this->uids = $uids;
        $counters = $this->countNewRecords($plan);
        $changes = ['person' => array_fill_keys(array_keys($counters), []), 'marriage' => []];
        foreach ($plan->updates as $change) {
            $changes[$change->table][$change->uid][] = $change;
        }

        $updates = [];
        foreach ($changes as $table => $changesByUid) {
            foreach ($changesByUid as $uid => $changesOfRecord) {
                $row = ($table === 'person' ? $tree->people : $tree->marriages)[$uid];
                $updates[] = $this->update($table, $row, $changesOfRecord, $table === 'person' ? $counters[$uid] ?? [] : [], $tree, $remark, $unknown);
            }
        }

        return $updates;
    }

    /**
     * @return array<int, array<string, int>> Number of new marriages and relations by uid of the person and field
     */
    private function countNewRecords(MergePlan $plan): array
    {
        $counters = [];
        foreach (['partners' => [$plan->additions->marriages, 'self', 'spouse'], 'relation' => [$plan->additions->relations, 'rself', 'relation']] as $field => [$drafts, $self, $other]) {
            foreach ($drafts as $draft) {
                foreach ([$draft->getKey($self), $draft->getKey($other)] as $id) {
                    if (isset($plan->knownPeople[$id])) {
                        $uid = $plan->knownPeople[$id];
                        $counters[$uid][$field] = ($counters[$uid][$field] ?? 0) + 1;
                    }
                }
            }
        }

        return $counters;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<Change> $changes
     * @param array<string, int> $counters
     * @return Update
     */
    private function update(string $table, array $row, array $changes, array $counters, FamilyTree $tree, string $remark, string $unknown): array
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
        } else {
            $new = [$field => $fields[$field]];
            if ($field === 'address' && ($fields['address_in_use'] ?? 0) === 1) {
                $new['address_in_use'] = 1;
            }
        }

        return ['field' => $field, 'detail' => $change->detail, 'old' => array_intersect_key($row, $new), 'new' => $new, 'added' => $added];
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
