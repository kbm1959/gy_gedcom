<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

use KBM\GyGedcom\Import\PersonLabel;
use KBM\GyGedcom\Tree\FamilyTree;
use KBM\GyGedcom\Tree\FamilyTreeFinder;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Restores the values that were changed by a merge. A field that somebody changed after the merge stays as it is.
 *
 * @phpstan-import-type Update from MergeWriter
 * @phpstan-import-type Value from MergeWriter
 */
final class MergeUndo
{
    private const PREFIX = FamilyTreeFinder::TABLE_PREFIX;
    /** Check boxes that belong to an event: they stay if somebody changed the event */
    private const FLAGS = ['married' => 'marriage', 'divorced' => 'divorce'];

    public function __construct(private readonly ConnectionPool $connectionPool)
    {
    }

    /**
     * Returns the fields that can not be restored.
     *
     * @param list<Update> $updates
     * @return list<array{label:string, field:string}>
     */
    public function findKept(array $updates): array
    {
        $kept = [];
        foreach ($updates as $update) {
            $row = $this->fetch($update['table'], $update['uid']);
            foreach ($row === null ? [] : $this->findOldValues($row, $update['values']) as $index => $old) {
                if ($old === null) {
                    $value = $update['values'][$index];
                    $kept[] = ['label' => $update['label'] ?: $value['detail'], 'field' => $value['field']];
                }
            }
            foreach ($row === null ? [] : $update['links'] as $link) {
                if ($this->fetchLinks($link['table'], $update['uid']) !== $link['new']) {
                    $kept[] = ['label' => $update['label'], 'field' => $link['field']];
                }
            }
        }

        return $kept;
    }

    /**
     * Call this in a transaction, after the records created by the merge were deleted.
     *
     * @param list<Update> $updates
     * @param string $unknown Text for unknown parts of the label of a person
     */
    public function restore(array $updates, string $unknown): void
    {
        foreach ($updates as $update) {
            $row = $this->fetch($update['table'], $update['uid']);
            if ($row === null) {
                continue;
            }
            $connection = $this->getConnection();
            $columns = [];
            $isComplete = true;
            foreach ($this->findOldValues($row, $update['values']) as $old) {
                $columns = [...$columns, ...$old ?? []];
                $isComplete = $isComplete && $old !== null;
            }
            foreach ($update['links'] as $link) {
                if ($this->fetchLinks($link['table'], $update['uid']) === $link['new']) {
                    MergeWriter::replaceLinks($connection, $link['table'], $update['uid'], $link['old']);
                    $columns[$link['field']] = count($link['old']);
                } else {
                    $isComplete = false;
                }
            }
            foreach ($update['counters'] as $field => $count) {
                // Events and further names may have been deleted since the merge.
                $columns[$field] = match ($field) {
                    'events' => $this->count('event', $update['table'], $update['uid']),
                    'further_names' => $this->count('furthername', $update['table'], $update['uid']),
                    default => max(0, (int)$row[$field] - $count),
                };
            }
            // Merges of older versions have no photos.
            foreach (array_count_values($this->deletePhotos($update['photos'] ?? [])) as $field => $count) {
                $columns[$field] = max(0, (int)$row[$field] - $count);
            }
            if ($update['newLabel'] !== $update['label']) {
                $columns['label_name'] = $isComplete && $row['label_name'] === $update['newLabel']
                    ? $update['label']
                    : $this->buildLabel([...$row, ...$columns], $unknown);
            }
            if ($columns !== []) {
                $connection->update(self::PREFIX . $update['table'], [...$columns, 'tstamp' => $GLOBALS['EXEC_TIME']], ['uid' => $update['uid']]);
            }
        }
    }

    /**
     * @param string $owner "person" or "marriage"
     */
    private function count(string $table, string $owner, int $uid): int
    {
        return $this->getConnection()->count('uid', self::PREFIX . $table, [$owner => $uid, 'deleted' => 0]);
    }

    /**
     * @param array<int, string> $photos Fields by uid of the reference
     * @return list<string> Fields of the photos that still existed
     */
    private function deletePhotos(array $photos): array
    {
        $fields = [];
        foreach ($photos as $uid => $field) {
            if ($this->getConnection()->update('sys_file_reference', ['deleted' => 1, 'tstamp' => $GLOBALS['EXEC_TIME']], ['uid' => $uid, 'deleted' => 0]) === 1) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<Value> $values
     * @return list<array<string, mixed>|null> The old content for each value, null if the field was changed since then
     */
    private function findOldValues(array $row, array $values): array
    {
        $oldValues = array_map(fn (array $value): ?array => $this->findOldValue($row, $value), $values);
        $kept = array_column(array_intersect_key($values, array_filter($oldValues, is_null(...))), 'field');
        foreach ($values as $index => $value) {
            $event = self::FLAGS[$value['field']] ?? '';
            if ($event !== '' && array_intersect([$event, $event . '_location', $event . '_source'], $kept) !== []) {
                $oldValues[$index] = null;
            }
        }

        return $oldValues;
    }

    /**
     * @param array<string, mixed> $row
     * @param Value $value
     * @return array<string, mixed>|null Null if the field was changed since then
     */
    private function findOldValue(array $row, array $value): ?array
    {
        $isUnchanged = true;
        foreach ($value['new'] as $column => $new) {
            $isUnchanged = $isUnchanged && (string)$row[$column] === (string)$new;
        }
        if ($isUnchanged) {
            return $value['old'];
        }
        // Texts were only extended, so the added part can still be removed. The backend may have changed the line breaks.
        if ($value['added'] !== '') {
            $current = str_replace("\r\n", "\n", (string)$row[$value['field']]);
            if (substr_count($current, $value['added']) === 1) {
                return [$value['field'] => str_replace($value['added'], '', $current)];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function buildLabel(array $row, string $unknown): string
    {
        $connection = $this->getConnection();
        $getName = static fn (string $table, string $column, int $uid): string => trim((string)$connection
            ->select([$column], self::PREFIX . $table, ['uid' => $uid])->fetchOne());
        $givenNames = array_map(
            static fn (int $uid): string => $getName('givennames', 'gn_name', $uid),
            $this->fetchLinks(MergeWriter::LINK_TABLES['first_name'], (int)$row['uid'])
        );

        return PersonLabel::build($getName('surnames', 'sn_name', FamilyTree::getUid($row['birth_name'])), trim(implode(' ', $givenNames)), $row, $unknown);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetch(string $table, int $uid): ?array
    {
        return $this->getConnection()->select(['*'], self::PREFIX . $table, ['uid' => $uid, 'deleted' => 0])->fetchAssociative() ?: null;
    }

    /**
     * @return list<int>
     */
    private function fetchLinks(string $table, int $uid): array
    {
        return array_map(intval(...), $this->getConnection()
            ->select(['uid_foreign'], $table, ['uid_local' => $uid], [], ['sorting' => 'ASC'])->fetchFirstColumn());
    }

    private function getConnection(): Connection
    {
        return $this->connectionPool->getConnectionForTable(self::PREFIX . 'person');
    }
}
