<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tree;

use KBM\Genealogy\Domain\SourceDetails;
use Doctrine\DBAL\Exception\TableNotFoundException;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Reads a whole family tree with a few queries. Deleted records are left out.
 */
final class FamilyTreeLoader
{
    private const PREFIX = FamilyTreeFinder::TABLE_PREFIX;

    /** Column with the text, the other form of it and the comment, by table */
    private const NAME_COLUMNS = [
        'surnames' => ['sn_name', null, 'sn_comment', 'sn_source'],
        'givennames' => ['gn_name', null, 'gn_comment', 'gn_source'],
        'titles' => ['title_short', 'title_long', 'title_comment'],
        'namesuffixes' => ['name_suffix_short', 'name_suffix_long', 'name_suffix_comment'],
        'denomination' => ['long_title', 'short_title', 'd_comment'],
        'profession' => ['profession', null, 'p_comment'],
    ];

    /** Tables that connect people with the names above, by field */
    private const LINK_TABLES = [
        'first_name' => 'tx_genealogy_person_givennames_mm',
        'title' => 'tx_genealogy_person_titles_mm',
        'name_suffix' => 'tx_genealogy_person_namesuffixes_mm',
    ];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly PhotoLoader $photoLoader,
        private readonly EventTypeLoader $eventTypeLoader,
        private readonly NameTypeLoader $nameTypeLoader
    ) {
    }

    /**
     * @param non-empty-list<int> $folders
     * @param bool $withHidden Whether hidden people, marriages, relations, events, further names, source details and photos are included
     */
    public function load(array $folders, bool $withHidden = false): FamilyTree
    {
        $people = $this->loadPeople($folders, $withHidden);
        $marriages = $this->loadBetweenPeople('marriage', 'self', 'spouse', $people, $withHidden);
        $names = array_map(fn (string $table): array => $this->loadNames($table, $folders), array_combine(array_keys(self::NAME_COLUMNS), array_keys(self::NAME_COLUMNS)));
        ['photos' => $photos, 'files' => $files] = $this->photoLoader->load($folders, $withHidden);

        $events = $this->loadEvents($people, $marriages, $withHidden);
        $furtherNames = $this->loadFurtherNames($people, $withHidden);

        return new FamilyTree(
            $people,
            $marriages,
            $this->loadBetweenPeople('furtherrelation', 'rself', 'relation', $people, $withHidden),
            $this->loadLocations(),
            $this->loadSources(),
            array_map(static fn (array $details): array => array_column($details, 'text', 'uid'), $names),
            array_map($this->loadLinks(...), self::LINK_TABLES),
            $this->countAll($folders) - count($people),
            $photos,
            $files,
            $names,
            $events,
            $this->eventTypeLoader->load($folders[0]),
            $furtherNames,
            $this->nameTypeLoader->load($folders[0]),
            $this->loadSourceDetails([
                'person' => $people,
                'marriage' => $marriages,
                'event' => array_column(array_merge(...array_map(static fn (array $eventsByOwner): array => array_merge(...$eventsByOwner), array_values($events))), null, 'uid'),
                'furthername' => array_column(array_merge(...$furtherNames), null, 'uid'),
            ], $withHidden)
        );
    }

    /**
     * @param list<int> $folders
     * @return array<int, array<string, mixed>>
     */
    private function loadPeople(array $folders, bool $withHidden): array
    {
        $queryBuilder = $this->createQueryBuilder('person', $withHidden);
        $queryBuilder
            ->select('*')
            ->from(self::PREFIX . 'person')
            ->where(
                $queryBuilder->expr()->in('pid', $queryBuilder->createNamedParameter($folders, Connection::PARAM_INT_ARRAY)),
                $queryBuilder->expr()->in('sys_language_uid', [0, -1])
            )
            ->orderBy('uid');

        return $this->fetch($queryBuilder);
    }

    /**
     * @param list<int> $folders
     */
    private function countAll(array $folders): int
    {
        $queryBuilder = $this->createQueryBuilder('person');

        return (int)$queryBuilder
            ->count('uid')
            ->from(self::PREFIX . 'person')
            ->where(
                $queryBuilder->expr()->in('pid', $queryBuilder->createNamedParameter($folders, Connection::PARAM_INT_ARRAY)),
                $queryBuilder->expr()->in('sys_language_uid', [0, -1])
            )
            ->executeQuery()
            ->fetchOne();
    }

    /**
     * Loads records that connect two people of the family tree. They may be stored in any folder.
     *
     * @param array<int, array<string, mixed>> $people
     * @return array<int, array<string, mixed>>
     */
    private function loadBetweenPeople(string $table, string $fieldOne, string $fieldTwo, array $people, bool $withHidden): array
    {
        $queryBuilder = $this->createQueryBuilder($table, $withHidden);
        $queryBuilder->select('*')->from(self::PREFIX . $table)->where($queryBuilder->expr()->in('sys_language_uid', [0, -1]))->orderBy('uid');

        return array_filter(
            $this->fetch($queryBuilder),
            static fn (array $row): bool => isset($people[FamilyTree::getUid($row[$fieldOne])], $people[FamilyTree::getUid($row[$fieldTwo])])
        );
    }

    /**
     * @param array<int, array<string, mixed>> $people
     * @param array<int, array<string, mixed>> $marriages
     * @return array<string, array<int, list<array<string, mixed>>>>
     */
    private function loadEvents(array $people, array $marriages, bool $withHidden): array
    {
        $events = [];
        foreach ($this->loadSorted('event', $withHidden) as $row) {
            foreach ([EventTypes::PERSON => [(int)$row['person'], $people], EventTypes::COUPLE => [(int)$row['marriage'], $marriages]] as $kind => [$owner, $owners]) {
                if (isset($owners[$owner])) {
                    $events[$kind][$owner][] = $row;
                }
            }
        }

        return $events;
    }

    /**
     * @param array<int, array<string, mixed>> $people
     * @return array<int, list<array<string, mixed>>>
     */
    private function loadFurtherNames(array $people, bool $withHidden): array
    {
        $names = [];
        foreach ($this->loadSorted('furthername', $withHidden) as $row) {
            if (isset($people[(int)$row['person']])) {
                $names[(int)$row['person']][] = $row;
            }
        }

        return $names;
    }

    /**
     * @param array<string, array<int, mixed>> $owners Records that can have source details, by table and uid
     * @return array<string, array<int, list<array<string, mixed>>>>
     */
    private function loadSourceDetails(array $owners, bool $withHidden): array
    {
        $details = [];
        foreach ($this->loadSorted('sourcedetail', $withHidden) as $row) {
            [$table, $uid] = SourceDetails::findRecord($row);
            if (isset($owners[$table][$uid])) {
                $details[$table][$uid][] = $row;
            }
        }

        return $details;
    }

    /**
     * Loads records that belong to a person or marriage in the order of the backend form.
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadSorted(string $table, bool $withHidden): array
    {
        $queryBuilder = $this->createQueryBuilder($table, $withHidden);
        $queryBuilder
            ->select('*')
            ->from(self::PREFIX . $table)
            ->where($queryBuilder->expr()->in('sys_language_uid', [0, -1]))
            ->orderBy('sorting')
            ->addOrderBy('uid');
        try {
            return $this->fetch($queryBuilder);
        } catch (TableNotFoundException) {
            // The database was not updated yet, so there are no such records.
            return [];
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadLocations(): array
    {
        $queryBuilder = $this->createQueryBuilder('location');
        $queryBuilder
            ->select('l.*', 'c.cn_short_local AS country_name', 'z.zn_name_local AS region_name')
            ->from(self::PREFIX . 'location', 'l')
            ->leftJoin('l', 'static_countries', 'c', 'c.uid = l.country')
            ->leftJoin('l', 'static_country_zones', 'z', 'z.uid = l.region');

        return $this->fetch($queryBuilder);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadSources(): array
    {
        return $this->fetch($this->createQueryBuilder('source')->select('*')->from(self::PREFIX . 'source'));
    }

    /**
     * Loads the names of all folders, because people may use those of another family tree.
     *
     * @param list<int> $folders
     * @return array<int, array{uid:int, text:string, long:string, short:string, comment:string, isNobility:bool, source:int, isOwn:bool}>
     */
    private function loadNames(string $table, array $folders): array
    {
        [$column, $otherColumn, $commentColumn, $sourceColumn] = self::NAME_COLUMNS[$table] + [3 => null];
        $names = [];
        $rows = $this->createQueryBuilder($table)->select('*')->from(self::PREFIX . $table)->executeQuery();
        while ($row = $rows->fetchAssociative()) {
            $text = trim((string)$row[$column]);
            $other = $otherColumn === null ? '' : trim((string)$row[$otherColumn]);
            $isShort = str_contains($column, 'short');
            $names[(int)$row['uid']] = [
                'uid' => (int)$row['uid'],
                // Some records have only the other form.
                'text' => $text !== '' ? $text : $other,
                'long' => $isShort ? $other : $text,
                'short' => $isShort ? $text : $other,
                'comment' => trim((string)$row[$commentColumn]),
                'isNobility' => (bool)($row['is_nobility'] ?? false),
                // The column is missing until the database is updated.
                'source' => $sourceColumn === null ? 0 : FamilyTree::getUid($row[$sourceColumn] ?? ''),
                'isOwn' => in_array((int)$row['pid'], $folders, true) && (int)$row['hidden'] === 0 && (int)$row['sys_language_uid'] <= 0 && (int)($row['t3ver_wsid'] ?? 0) === 0,
            ];
        }

        return $names;
    }

    /**
     * @return array<int, list<int>>
     */
    private function loadLinks(string $table): array
    {
        $links = [];
        $rows = $this->connectionPool->getConnectionForTable($table)
            ->select(['uid_local', 'uid_foreign'], $table, [], [], ['uid_local' => 'ASC', 'sorting' => 'ASC']);
        while ($row = $rows->fetchAssociative()) {
            $links[(int)$row['uid_local']][] = (int)$row['uid_foreign'];
        }

        return $links;
    }

    private function createQueryBuilder(string $table, bool $withHidden = true): QueryBuilder
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::PREFIX . $table);
        // The default restrictions leave out hidden records.
        if ($withHidden) {
            $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        }

        return $queryBuilder;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetch(QueryBuilder $queryBuilder): array
    {
        return array_column($queryBuilder->executeQuery()->fetchAllAssociative(), null, 'uid');
    }
}
