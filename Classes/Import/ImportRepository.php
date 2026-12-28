<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * History of the imports
 *
 * @phpstan-type Import array{uid:int, pid:int, crdate:int, be_user:int, username:string, tree:string, file_name:string,
 *     program:string, report:array<string, mixed>, records:array<string, array<int|string, int>>, undone_at:int, undone_by:string}
 */
final class ImportRepository
{
    public const TABLE = 'tx_gygedcom_import';

    public function __construct(private readonly ConnectionPool $connectionPool)
    {
    }

    /**
     * @param array<string, mixed> $report
     * @param array<string, array<int|string, int>> $records Uids by table and key
     */
    public function add(int $folder, string $tree, int $userUid, string $userName, string $fileName, string $program, array $report, array $records): int
    {
        $connection = $this->connectionPool->getConnectionForTable(self::TABLE);
        $connection->insert(self::TABLE, [
            'pid' => $folder,
            'crdate' => $GLOBALS['EXEC_TIME'],
            'be_user' => $userUid,
            'username' => $userName,
            'tree' => mb_substr($tree, 0, 255),
            'file_name' => mb_substr($fileName, 0, 255),
            'program' => mb_substr($program, 0, 255),
            'report' => json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'records' => json_encode($records, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);

        return (int)$connection->lastInsertId();
    }

    /**
     * @return Import|null
     */
    public function findByUid(int $uid): ?array
    {
        $row = $this->connectionPool->getConnectionForTable(self::TABLE)->select(['*'], self::TABLE, ['uid' => $uid])->fetchAssociative();

        return $row === false ? null : $this->convert($row);
    }

    /**
     * @return list<Import> The latest import first
     */
    public function findAll(): array
    {
        $rows = $this->connectionPool->getConnectionForTable(self::TABLE)
            ->select(['uid', 'pid', 'crdate', 'be_user', 'username', 'tree', 'file_name', 'program', 'report', 'undone_at', 'undone_by'], self::TABLE, [], [], ['uid' => 'DESC'], 200)
            ->fetchAllAssociative();

        return array_map($this->convert(...), $rows);
    }

    /**
     * Returns the people of all imports into a family tree that were not undone, the latest import first.
     *
     * @return list<array<int|string, int>> Uids by identifier in the file
     */
    public function findPeople(int $folder): array
    {
        $rows = $this->connectionPool->getConnectionForTable(self::TABLE)
            ->select(['records'], self::TABLE, ['pid' => $folder, 'undone_at' => 0], [], ['uid' => 'DESC'], 20)
            ->fetchFirstColumn();

        return array_values(array_filter(array_map(
            static function (?string $json): array {
                $records = json_decode((string)$json, true) ?: [];

                // A merge also knows people who were in the family tree before.
                return ($records['person'] ?? []) + ($records['known'] ?? []);
            },
            $rows
        )));
    }

    /**
     * Returns false if the import was already undone.
     */
    public function markAsUndone(int $uid, string $userName): bool
    {
        return $this->connectionPool->getConnectionForTable(self::TABLE)
            ->update(self::TABLE, ['undone_at' => $GLOBALS['EXEC_TIME'], 'undone_by' => $userName], ['uid' => $uid, 'undone_at' => 0]) === 1;
    }

    /**
     * @param array<string, mixed> $row
     * @return Import
     */
    private function convert(array $row): array
    {
        foreach (['uid', 'pid', 'crdate', 'be_user', 'undone_at'] as $field) {
            $row[$field] = (int)$row[$field];
        }
        foreach (['report', 'records'] as $field) {
            $row[$field] = json_decode((string)($row[$field] ?? ''), true) ?: [];
        }

        return $row;
    }
}
