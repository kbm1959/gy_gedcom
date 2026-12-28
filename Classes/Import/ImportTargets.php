<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use KBM\Genealogy\Editing\RelatedRecords;
use KBM\Genealogy\EventListener\DataFolderTsConfigListener;
use KBM\GyGedcom\Tree\FamilyTreeFinder;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Finds empty folders for an import and creates folders for a new family tree
 */
final class ImportTargets
{
    private const DATA_FOLDER_TITLE = 'Data';

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly FamilyTreeFinder $familyTreeFinder
    ) {
    }

    /**
     * @return array<int, string> Paths of the empty folders by uid
     */
    public function findAll(BackendUserAuthentication $user): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('pages');
        $uids = $queryBuilder
            ->select('uid')
            ->from('pages')
            ->where(
                $queryBuilder->expr()->eq('doktype', $queryBuilder->createNamedParameter(PageRepository::DOKTYPE_SYSFOLDER, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('sys_language_uid', 0)
            )
            ->executeQuery()
            ->fetchFirstColumn();
        $targets = [];
        foreach ($uids as $uid) {
            $target = $this->find((int)$uid, $user);
            if ($target !== null) {
                $targets[(int)$uid] = $target['path'];
            }
        }
        asort($targets);

        return $targets;
    }

    /**
     * Returns a folder if the user may import people there and it does not contain any yet.
     *
     * @return array{uid:int, title:string, path:string, dataFolder:int}|null
     */
    public function find(int $uid, BackendUserAuthentication $user): ?array
    {
        if ($user->workspace !== 0) {
            return null;
        }
        $page = $this->findEditableFolder($uid, $user);
        $mainFolder = (int)(BackendUtility::getPagesTSconfig($uid)['tx_genealogy.']['mainFolder'] ?? 0);
        if (
            $page === null
            || ($mainFolder !== 0 && $mainFolder !== $uid)
            || $this->isDataFolder($uid)
            || $this->familyTreeFinder->hasPeople($uid)
        ) {
            return null;
        }
        $dataFolder = RelatedRecords::getDataFolder($uid);

        return $dataFolder !== $uid && $this->findEditableFolder($dataFolder, $user) === null
            ? null
            : ['uid' => $uid, 'title' => (string)$page['title'], 'path' => rtrim((string)$page['_thePath'], '/'), 'dataFolder' => $dataFolder];
    }

    /**
     * Creates a folder for the people and below it a folder for all other records.
     *
     * @return array{uid:int, title:string, path:string, dataFolder:int}
     */
    public function create(string $title, BackendUserAuthentication $user): array
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $folder = ['doktype' => PageRepository::DOKTYPE_SYSFOLDER, 'hidden' => 0];
        $dataHandler->start(['pages' => [
            'NEW1' => ['pid' => 0, 'title' => $title] + $folder,
            'NEW2' => ['pid' => 'NEW1', 'title' => self::DATA_FOLDER_TITLE] + $folder,
        ]], [], $user);
        $getUid = static fn (string $key): int => (int)($dataHandler->substNEWwithIDs[$key] ?? 0);
        try {
            $dataHandler->process_datamap();
            [$uid, $dataFolder] = [$getUid('NEW1'), $getUid('NEW2')];
            $errors = $dataHandler->errorLog;
            if ($uid > 0 && $dataFolder > 0) {
                $secondDataHandler = GeneralUtility::makeInstance(DataHandler::class);
                $secondDataHandler->start(['pages' => [$uid => [DataFolderTsConfigListener::FIELD => $dataFolder]]], [], $user);
                $secondDataHandler->process_datamap();
                array_push($errors, ...$secondDataHandler->errorLog);
            }
            if ($errors !== [] || $uid === 0 || $dataFolder === 0) {
                throw new \RuntimeException('The folders could not be created. ' . implode(' ', $errors), 1798400004);
            }
        } catch (\Throwable $exception) {
            $this->deleteEmpty(array_values(array_filter([$getUid('NEW1'), $getUid('NEW2')])), $user);
            throw $exception;
        }

        return ['uid' => $uid, 'title' => $title, 'path' => '/' . $title, 'dataFolder' => $dataFolder];
    }

    /**
     * Deletes folders created by an import, unless they contain something. Do not call this in a transaction.
     *
     * @param list<int> $folders Parents first
     */
    public function deleteEmpty(array $folders, BackendUserAuthentication $user): void
    {
        foreach (array_reverse($folders) as $folder) {
            foreach ($GLOBALS['TCA'] as $table => $configuration) {
                $deleteField = $configuration['ctrl']['delete'] ?? null;
                if (
                    ($configuration['ctrl']['rootLevel'] ?? 0) === 0
                    && $this->connectionPool->getConnectionForTable($table)->count('uid', $table, ['pid' => $folder] + ($deleteField === null ? [] : [$deleteField => 0])) > 0
                ) {
                    return;
                }
            }
            $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
            $dataHandler->start([], ['pages' => [$folder => ['delete' => 1]]], $user);
            $dataHandler->process_cmdmap();
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findEditableFolder(int $uid, BackendUserAuthentication $user): ?array
    {
        $page = BackendUtility::readPageAccess($uid, $user->getPagePermsClause(Permission::CONTENT_EDIT));

        return $uid > 0 && $page !== false && (int)$page['doktype'] === PageRepository::DOKTYPE_SYSFOLDER ? $page : null;
    }

    private function isDataFolder(int $uid): bool
    {
        return $this->connectionPool->getConnectionForTable('pages')->count('uid', 'pages', [DataFolderTsConfigListener::FIELD => $uid, 'deleted' => 0]) > 0;
    }
}
