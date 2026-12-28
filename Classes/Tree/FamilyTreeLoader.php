<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tree;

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

    /** Column with the text, by table */
    private const NAME_COLUMNS = [
        'surnames' => 'sn_name',
        'givennames' => 'gn_name',
        'titles' => 'title_short',
        'titlesuffixes' => 'title_suffix_short',
        'namesuffixes' => 'name_suffix_short',
        'denomination' => 'long_title',
        'profession' => 'profession',
    ];

    /** Tables that connect people with the names above, by field */
    private const LINK_TABLES = [
        'first_name' => 'tx_genealogy_person_givennames_mm',
        'title' => 'tx_genealogy_person_titles_mm',
        'title_suffix' => 'tx_genealogy_person_titlesuffixes_mm',
        'name_suffix' => 'tx_genealogy_person_namesuffixes_mm',
    ];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly PhotoLoader $photoLoader
    ) {
    }

    /**
     * @param non-empty-list<int> $folders
     * @param bool $withHidden Whether hidden people, marriages, relations and photos are included
     */
    public function load(array $folders, bool $withHidden = false): FamilyTree
    {
        $people = $this->loadPeople($folders, $withHidden);

        return new FamilyTree(
            $people,
            $this->loadBetweenPeople('marriage', 'self', 'spouse', $people, $withHidden),
            $this->loadBetweenPeople('furtherrelation', 'rself', 'relation', $people, $withHidden),
            $this->loadLocations(),
            $this->loadSources(),
            array_map($this->loadNames(...), array_combine(array_keys(self::NAME_COLUMNS), array_keys(self::NAME_COLUMNS))),
            array_map($this->loadLinks(...), self::LINK_TABLES),
            $this->countAll($folders) - count($people),
            ...$this->photoLoader->load($folders, $withHidden)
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
     * @return array<int, string>
     */
    private function loadNames(string $table): array
    {
        $names = [];
        $rows = $this->createQueryBuilder($table)->select('*')->from(self::PREFIX . $table)->executeQuery();
        while ($row = $rows->fetchAssociative()) {
            $short = (string)$row[self::NAME_COLUMNS[$table]];
            // Titles may exist only in their long form.
            $names[(int)$row['uid']] = $short !== '' ? $short : (string)($row[str_replace('_short', '_long', self::NAME_COLUMNS[$table])] ?? '');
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
