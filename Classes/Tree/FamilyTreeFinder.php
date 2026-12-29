<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tree;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Finds the family trees the backend user may read
 */
final class FamilyTreeFinder
{
    public const TABLE_PREFIX = 'tx_genealogy_domain_model_';

    /** Tables with data of people. Lists of names are not checked. */
    private const PROTECTED_TABLES = ['person', 'marriage', 'furtherrelation', 'event', 'furthername', 'location', 'source', 'sourcedetail'];

    public function __construct(private readonly ConnectionPool $connectionPool)
    {
    }

    /**
     * Returns the family tree a page belongs to: its folders, the main folder first, or null if there is none.
     *
     * @return array{title:string, folders:non-empty-list<int>}|null
     */
    public function find(int $pageUid, BackendUserAuthentication $user): ?array
    {
        if ($pageUid <= 0 || !$this->mayReadTables($user)) {
            return null;
        }
        $mainFolder = (int)(BackendUtility::getPagesTSconfig($pageUid)['tx_genealogy.']['mainFolder'] ?? 0) ?: $pageUid;
        $page = BackendUtility::readPageAccess($mainFolder, $user->getPagePermsClause(Permission::PAGE_SHOW));
        if ($page === false) {
            return null;
        }
        $folders = $this->addSubfolders($mainFolder, $user);

        return $this->findFoldersWithPeople($folders) === [] ? null : ['title' => (string)$page['title'], 'folders' => $folders];
    }

    /**
     * @return array<int, string> Titles of the family trees by uid of the main folder
     */
    public function findAll(BackendUserAuthentication $user): array
    {
        $trees = [];
        foreach ($this->findFoldersWithPeople() as $folder) {
            $tree = $this->find($folder, $user);
            if ($tree !== null) {
                $trees[$tree['folders'][0]] = $tree['title'];
            }
        }
        asort($trees);

        return $trees;
    }

    /**
     * Returns whether there are people in a folder or in its subfolders, even if the user can not see these folders.
     */
    public function hasPeople(int $folder): bool
    {
        return $this->findFoldersWithPeople($this->addSubfolders($folder)) !== [];
    }

    private function mayReadTables(BackendUserAuthentication $user): bool
    {
        foreach (self::PROTECTED_TABLES as $table) {
            if (!$user->check('tables_select', self::TABLE_PREFIX . $table)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return non-empty-list<int>
     */
    private function addSubfolders(int $folder, ?BackendUserAuthentication $user = null): array
    {
        $folders = $level = [$folder];
        while ($level !== []) {
            $queryBuilder = $this->connectionPool->getQueryBuilderForTable('pages');
            $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
            $level = array_map(intval(...), $queryBuilder
                ->select('uid')
                ->from('pages')
                ->where(
                    $queryBuilder->expr()->in('pid', $queryBuilder->createNamedParameter($level, Connection::PARAM_INT_ARRAY)),
                    $queryBuilder->expr()->eq('sys_language_uid', 0),
                    $user?->getPagePermsClause(Permission::PAGE_SHOW) ?? '1=1'
                )
                ->executeQuery()
                ->fetchFirstColumn());
            $level = array_values(array_diff($level, $folders));
            array_push($folders, ...$level);
        }

        return $folders;
    }

    /**
     * @param list<int>|null $folders All folders by default
     * @return list<int>
     */
    private function findFoldersWithPeople(?array $folders = null): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE_PREFIX . 'person');
        $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $queryBuilder->select('pid')->from(self::TABLE_PREFIX . 'person')->groupBy('pid');
        if ($folders !== null) {
            $queryBuilder->where($queryBuilder->expr()->in('pid', $queryBuilder->createNamedParameter($folders, Connection::PARAM_INT_ARRAY)));
        }

        return array_map(intval(...), $queryBuilder->executeQuery()->fetchFirstColumn());
    }
}
