<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use KBM\Genealogy\Editing\RelatedRecords;
use KBM\GyGedcom\Merge\MergeUndo;
use KBM\GyGedcom\Tree\FamilyTree;
use KBM\GyGedcom\Tree\FamilyTreeFinder;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Type\Bitmask\Permission;

/**
 * Deletes the records of an import
 *
 * The records are only marked as deleted, like everything that is deleted in the backend. Names, places and sources stay
 * if other people need them.
 *
 * @phpstan-import-type Import from ImportRepository
 */
final class ImportUndo
{
    private const PREFIX = FamilyTreeFinder::TABLE_PREFIX;
    private const MAX_EXAMPLES = 20;
    /** The undo can delete records of these tables, even if the import has none: they may have been added to the people later */
    private const PERSON_TABLES = ['person', 'marriage', 'furtherrelation', 'event', 'furthername', 'sourcedetail'];

    /** Tables whose records may also be used by people who were not imported, with the fields that refer to them */
    private const SHARED_TABLES = [
        'surnames' => ['person' => ['birth_name'], 'marriage' => ['m_marriage_name', 'f_marriage_name']],
        'location' => [
            'person' => ['birth_location', 'baptism_location', 'death_location', 'burial_location', 'city'],
            'marriage' => ['marriage_location', 'divorce_location'],
            'event' => ['event_location'],
        ],
        'source' => [
            'person' => ['birth_name_source', 'birth_source', 'baptism_source', 'death_source', 'burial_source'],
            'marriage' => ['marriage_source', 'divorce_source'],
            'event' => ['event_source'],
            'furthername' => ['name_source'],
            'sourcedetail' => ['source'],
            'surnames' => ['sn_source'],
            'givennames' => ['gn_source'],
            'location' => ['lo_source'],
        ],
        'denomination' => ['person' => ['denomination']],
        'profession' => ['person' => ['profession']],
    ];
    private const LINK_TABLES = [
        'givennames' => 'tx_genealogy_person_givennames_mm',
        'titles' => 'tx_genealogy_person_titles_mm',
        'namesuffixes' => 'tx_genealogy_person_namesuffixes_mm',
    ];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly CacheManager $cacheManager,
        private readonly ImportRepository $importRepository,
        private readonly ImportTargets $importTargets,
        private readonly PhotoStorage $photoStorage,
        private readonly MergeUndo $mergeUndo,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param Import $import
     */
    public function isAllowed(array $import, BackendUserAuthentication $user): bool
    {
        if ($user->isAdmin()) {
            return $user->workspace === 0;
        }

        if ($user->workspace !== 0 || $import['be_user'] !== (int)$user->user['uid']) {
            return false;
        }
        $sharedTables = array_keys(array_intersect_key(self::SHARED_TABLES + self::LINK_TABLES, array_filter($import['records'])));
        $tables = ['sys_file_reference', ...array_map(static fn (string $table): string => self::PREFIX . $table, [...self::PERSON_TABLES, ...$sharedTables])];
        foreach ($tables as $table) {
            if (!$user->check('tables_modify', $table)) {
                return false;
            }
        }
        foreach (array_unique([$import['pid'], RelatedRecords::getDataFolder($import['pid'])]) as $folder) {
            if (BackendUtility::readPageAccess($folder, $user->getPagePermsClause(Permission::CONTENT_EDIT)) === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * Finds changes since the import that would get lost or lose their connection.
     *
     * @param Import $import
     * @return array{changed:list<string>, changedCount:int, connectedCount:int, kept:list<array{label:string, field:string}>} Labels of
     *     changed people, their number, the number of other people whose parents were imported and the fields changed by a
     *     merge that can not be restored
     */
    public function findChanges(array $import): array
    {
        $imported = array_flip($import['records']['person'] ?? []);
        $updates = $import['records']['updates'] ?? [];
        $kept = $this->mergeUndo->findKept($updates, array_values($import['records']['sourcedetail'] ?? []));
        // These people get their old parents back.
        $restored = [];
        foreach ($updates as $update) {
            if ($update['table'] === 'person' && array_intersect(['father', 'mother'], array_column($update['values'], 'field')) !== []) {
                $restored[$update['uid']] = true;
            }
        }
        $changed = [];
        $connected = 0;
        $changedRecords = $this->findPeopleWithChangedEvents($import['crdate'], $imported, array_flip($import['records']['event'] ?? []))
            + $this->findPeopleWithChangedNames($import['crdate'], $imported, array_flip($import['records']['furthername'] ?? []))
            + $this->findPeopleWithChangedSourceDetails($import['crdate'], $imported, array_flip($import['records']['sourcedetail'] ?? []));
        $rows = $this->connectionPool->getConnectionForTable(self::PREFIX . 'person')
            ->select(['uid', 'label_name', 'tstamp', 'mother', 'father'], self::PREFIX . 'person', ['deleted' => 0]);
        while ($row = $rows->fetchAssociative()) {
            $isImported = isset($imported[(int)$row['uid']]);
            if (isset($changedRecords[(int)$row['uid']]) || ($isImported && (int)$row['tstamp'] > $import['crdate'])) {
                $changed[] = (string)$row['label_name'];
            }
            if (!$isImported && !isset($restored[(int)$row['uid']]) && (isset($imported[FamilyTree::getUid($row['mother'])]) || isset($imported[FamilyTree::getUid($row['father'])]))) {
                $connected++;
            }
        }

        return ['changed' => array_slice($changed, 0, self::MAX_EXAMPLES), 'changedCount' => count($changed), 'connectedCount' => $connected, 'kept' => $kept];
    }

    /**
     * Finds people whose events were changed after the import and will be deleted by the undo.
     *
     * @param array<int, mixed> $people Uids of the imported people as keys
     * @param array<int, mixed> $events The same for the imported events, which may belong to other people after a merge
     * @return array<int, true> By uid of the person, for couples of the first partner
     */
    private function findPeopleWithChangedEvents(int $time, array $people, array $events): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::PREFIX . 'event');
        $queryBuilder->getRestrictions()->removeAll();
        $rows = $queryBuilder
            ->select('event.uid', 'event.person', 'event.deleted', 'marriage.self')
            ->from(self::PREFIX . 'event', 'event')
            ->leftJoin('event', self::PREFIX . 'marriage', 'marriage', 'marriage.uid = event.marriage')
            ->where($queryBuilder->expr()->gt('event.tstamp', $queryBuilder->createNamedParameter($time, ParameterType::INTEGER)))
            ->executeQuery();
        $changed = [];
        while ($row = $rows->fetchAssociative()) {
            $person = (int)$row['person'] ?: FamilyTree::getUid($row['self']);
            if (isset($people[$person]) || (isset($events[(int)$row['uid']]) && (int)$row['deleted'] === 0)) {
                $changed[$person] = true;
            }
        }

        return $changed;
    }

    /**
     * Finds people whose further names were changed after the import and will be deleted by the undo.
     *
     * @param array<int, mixed> $people Uids of the imported people as keys
     * @param array<int, mixed> $names The same for the imported further names, which may belong to other people after a merge
     * @return array<int, true> By uid of the person
     */
    private function findPeopleWithChangedNames(int $time, array $people, array $names): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::PREFIX . 'furthername');
        $queryBuilder->getRestrictions()->removeAll();
        $rows = $queryBuilder
            ->select('uid', 'person', 'deleted')
            ->from(self::PREFIX . 'furthername')
            ->where($queryBuilder->expr()->gt('tstamp', $queryBuilder->createNamedParameter($time, ParameterType::INTEGER)))
            ->executeQuery();
        $changed = [];
        while ($row = $rows->fetchAssociative()) {
            if (isset($people[(int)$row['person']]) || (isset($names[(int)$row['uid']]) && (int)$row['deleted'] === 0)) {
                $changed[(int)$row['person']] = true;
            }
        }

        return $changed;
    }

    /**
     * Finds people whose source details were changed after the import and will be deleted by the undo.
     *
     * @param array<int, mixed> $people Uids of the imported people as keys
     * @param array<int, mixed> $details The same for the imported source details, which may belong to other people after a merge
     * @return array<int, true> By uid of the person, for couples of the first partner
     */
    private function findPeopleWithChangedSourceDetails(int $time, array $people, array $details): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::PREFIX . 'sourcedetail');
        $queryBuilder->getRestrictions()->removeAll();
        $rows = $queryBuilder
            ->select('detail.uid', 'detail.deleted', 'detail.person', 'marriage.self')
            ->from(self::PREFIX . 'sourcedetail', 'detail')
            ->leftJoin('detail', self::PREFIX . 'marriage', 'marriage', 'marriage.uid = detail.marriage')
            ->where($queryBuilder->expr()->gt('detail.tstamp', $queryBuilder->createNamedParameter($time, ParameterType::INTEGER)))
            ->executeQuery();
        $changed = [];
        while ($row = $rows->fetchAssociative()) {
            $person = (int)$row['person'] ?: FamilyTree::getUid($row['self']);
            if (isset($people[$person]) || (isset($details[(int)$row['uid']]) && (int)$row['deleted'] === 0)) {
                $changed[$person] = true;
            }
        }

        return $changed;
    }

    /**
     * @param Import $import
     * @return bool False if the import was already undone
     */
    public function undo(array $import, BackendUserAuthentication $user): bool
    {
        $connection = $this->connectionPool->getConnectionForTable(ImportRepository::TABLE);
        $connection->beginTransaction();
        try {
            if (!$this->importRepository->markAsUndone($import['uid'], (string)$user->user['username'])) {
                $connection->rollBack();
                return false;
            }
            $records = $import['records'];
            $people = array_values($records['person'] ?? []);
            $this->delete(self::PREFIX . 'person', 'uid', $people);
            $marriages = array_values($records['marriage'] ?? []);
            $this->delete(self::PREFIX . 'marriage', 'uid', $marriages);
            $this->delete(self::PREFIX . 'furtherrelation', 'uid', array_values($records['furtherrelation'] ?? []));
            // Marriages and relations added after the import make no sense without the person.
            array_push($marriages, ...$this->deleteConnected('marriage', ['self', 'spouse'], $people));
            $this->deleteConnected('furtherrelation', ['rself', 'relation'], $people);
            $events = array_values($records['event'] ?? []);
            $this->delete(self::PREFIX . 'event', 'uid', $events);
            $names = array_values($records['furthername'] ?? []);
            $this->delete(self::PREFIX . 'furthername', 'uid', $names);
            array_push($events, ...$this->deleteConnected('event', ['person'], $people), ...$this->deleteConnected('event', ['marriage'], $marriages));
            array_push($names, ...$this->deleteConnected('furthername', ['person'], $people));
            $this->delete(self::PREFIX . 'sourcedetail', 'uid', array_values($records['sourcedetail'] ?? []));
            foreach (['person' => $people, 'marriage' => $marriages, 'event' => $events, 'furthername' => $names] as $field => $owners) {
                $this->deleteConnected('sourcedetail', [$field], $owners);
            }
            $this->deletePhotos($people);
            $this->mergeUndo->restore($records['updates'] ?? []);

            $sharedTables = array_intersect_key($records, self::SHARED_TABLES + self::LINK_TABLES);
            // Names and places refer to sources, so these are the last ones.
            uksort($sharedTables, static fn (string $first, string $second): int => ($first === 'source') <=> ($second === 'source'));
            foreach ($sharedTables as $table => $uids) {
                $this->delete(self::PREFIX . $table, 'uid', array_values(array_diff($uids, $this->findUsed($table))));
            }
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
        // Not in the transaction: the database would end it when TYPO3 empties its caches.
        $this->photoStorage->delete(array_values($records['sys_file'] ?? []), $import['report']['newPhotoFolders'] ?? []);
        $this->importTargets->deleteEmpty(array_values($records['pages'] ?? []), $user);
        try {
            $this->cacheManager->flushCachesInGroup('pages');
        } catch (\Exception $exception) {
            // Everything is saved, so this must not look like a failure.
            $this->logger->error('Caches not cleared after a GEDCOM import or undo', ['exception' => $exception]);
        }

        return true;
    }

    /**
     * @param list<int> $uids
     */
    private function delete(string $table, string $field, array $uids): void
    {
        foreach (array_chunk($uids, 1000) as $chunk) {
            $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
            $queryBuilder
                ->update($table)
                ->set('deleted', 1)
                ->set('tstamp', $GLOBALS['EXEC_TIME'])
                ->where($queryBuilder->expr()->in($field, $queryBuilder->createNamedParameter($chunk, ArrayParameterType::INTEGER)))
                ->executeStatement();
        }
    }

    /**
     * Deletes the records that refer to one of the deleted people or marriages.
     *
     * @param list<string> $fields
     * @param list<int> $deleted
     * @return list<int> Uids of these records
     */
    private function deleteConnected(string $table, array $fields, array $deleted): array
    {
        $uids = [];
        $deleted = array_flip($deleted);
        $rows = $this->connectionPool->getConnectionForTable(self::PREFIX . $table)->select(['uid', ...$fields], self::PREFIX . $table, ['deleted' => 0]);
        while ($row = $rows->fetchAssociative()) {
            foreach ($fields as $field) {
                if (isset($deleted[FamilyTree::getUid($row[$field])])) {
                    $uids[] = (int)$row['uid'];
                }
            }
        }
        $uids = array_values(array_unique($uids));
        $this->delete(self::PREFIX . $table, 'uid', $uids);

        return $uids;
    }

    /**
     * Removes photos and media files with their posters from the deleted people. The files are deleted afterwards.
     *
     * @param list<int> $people
     */
    private function deletePhotos(array $people): void
    {
        $uids = [];
        $rows = $this->connectionPool->getConnectionForTable('sys_file_reference')
            ->select(['uid', 'uid_foreign'], 'sys_file_reference', ['tablenames' => self::PREFIX . 'person', 'deleted' => 0]);
        $people = array_flip($people);
        while ($row = $rows->fetchAssociative()) {
            if (isset($people[(int)$row['uid_foreign']])) {
                $uids[] = (int)$row['uid'];
            }
        }
        $this->delete('sys_file_reference', 'uid', $uids);
        foreach (array_chunk($uids, 1000) as $chunk) {
            $this->connectionPool->getConnectionForTable('sys_file_reference')->executeStatement(
                'UPDATE sys_file_reference SET deleted = 1, tstamp = ? WHERE tablenames = ? AND deleted = 0 AND uid_foreign IN (?)',
                [$GLOBALS['EXEC_TIME'], 'sys_file_reference', $chunk],
                [ParameterType::INTEGER, ParameterType::STRING, ArrayParameterType::INTEGER]
            );
        }
    }

    /**
     * Returns the records of a table that are still used by people, marriages, events, further names, source details, names or places in any folder.
     *
     * @return list<int>
     */
    private function findUsed(string $table): array
    {
        $used = [];
        if (isset(self::LINK_TABLES[$table])) {
            $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::PREFIX . 'person');
            $queryBuilder->getRestrictions()->removeAll();

            return array_map(intval(...), $queryBuilder
                ->selectLiteral('DISTINCT link.uid_foreign')
                ->from(self::LINK_TABLES[$table], 'link')
                ->join('link', self::PREFIX . 'person', 'person', 'person.uid = link.uid_local AND person.deleted = 0')
                ->executeQuery()
                ->fetchFirstColumn());
        }
        foreach (self::SHARED_TABLES[$table] as $userTable => $fields) {
            $rows = $this->connectionPool->getConnectionForTable(self::PREFIX . $userTable)->select($fields, self::PREFIX . $userTable, ['deleted' => 0]);
            while ($row = $rows->fetchNumeric()) {
                foreach ($row as $value) {
                    foreach (FamilyTree::getUids($value) as $uid) {
                        $used[$uid] = true;
                    }
                }
            }
        }

        return array_keys($used);
    }
}
