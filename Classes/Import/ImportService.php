<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use KBM\GyGedcom\Check\CheckResult;
use KBM\GyGedcom\Check\FileChecker;
use KBM\GyGedcom\Gedcom\GedcomDocument;
use KBM\GyGedcom\Gedcom\GedcomParser;
use KBM\GyGedcom\Tree\FamilyTreeFinder;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Checks and imports GEDCOM files
 */
final class ImportService
{
    private const TAG_LABELS = 'LLL:EXT:gy_gedcom/Resources/Private/Language/locallang_tags.xlf:';
    private const LABEL_UNKNOWN = 'LLL:EXT:genealogy/Resources/Private/Language/locallang.xlf:tx_genealogy_domain_model.unknown';

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly CacheManager $cacheManager,
        private readonly GedcomParser $gedcomParser,
        private readonly CountryListLoader $countryListLoader,
        private readonly ImportPlanBuilder $importPlanBuilder,
        private readonly FileChecker $fileChecker,
        private readonly ImportWriter $importWriter,
        private readonly ImportTargets $importTargets,
        private readonly ImportRepository $importRepository
    ) {
    }

    /**
     * @return array{document:GedcomDocument, plan:ImportPlan, result:CheckResult}
     */
    public function check(string $content): array
    {
        $document = $this->gedcomParser->parse($content);
        $plan = $this->importPlanBuilder->build($document, $this->countryListLoader->load(), static fn (string $tag): string => (string)$GLOBALS['LANG']->sL(self::TAG_LABELS . $tag));

        return ['document' => $document, 'plan' => $plan, 'result' => $this->fileChecker->check($document, $plan)];
    }

    /**
     * Imports a file completely or not at all.
     *
     * @param int $folder Empty folder, 0 to create a new family tree
     * @param string $title Title of the new family tree
     * @return array{uid:int, error:string, argument:string} Uid of the import, or the key of an error message
     */
    public function import(string $content, string $fileName, int $folder, string $title, BackendUserAuthentication $user): array
    {
        $failure = static fn (string $error, string $argument = ''): array => ['uid' => 0, 'error' => $error, 'argument' => $argument];
        ['document' => $document, 'plan' => $plan, 'result' => $result] = $this->check($content);
        if (!$result->isImportable()) {
            return $failure('error.notImportable');
        }
        if ($folder === 0 && (!$user->isAdmin() || $user->workspace !== 0 || $title === '')) {
            return $failure('error.target');
        }
        $missing = $this->importWriter->findMissingPermissions($plan, $user);
        if ($missing !== []) {
            return $failure('error.permissions', implode(', ', array_map(static fn (string $field): string => str_replace(FamilyTreeFinder::TABLE_PREFIX, '', $field), $missing)));
        }

        // The folders must exist before the transaction starts: TYPO3 empties its caches when a page is saved, and the
        // database ends a transaction without notice when a table is emptied.
        $target = $folder === 0 ? $this->importTargets->create($title, $user) : $this->importTargets->find($folder, $user);
        if ($target === null) {
            return $failure('error.target');
        }
        $newFolders = $folder === 0 ? [$target['uid'], $target['dataFolder']] : [];
        $connection = $this->connectionPool->getConnectionForTable(ImportRepository::TABLE);
        $connection->beginTransaction();
        try {
            $records = $this->importWriter->write($plan, $target['uid'], $target['dataFolder'], (string)$GLOBALS['LANG']->sL(self::LABEL_UNKNOWN));
            if ($newFolders !== []) {
                $records['pages'] = $newFolders;
            }
            $uid = $this->importRepository->add(
                $target['uid'],
                $target['title'],
                (int)$user->user['uid'],
                (string)$user->user['username'],
                $fileName,
                trim($document->getSourceProgram() . ', GEDCOM ' . $document->getVersion(), ', '),
                ['counts' => array_map(count(...), $records), 'messages' => $result->messages, 'withoutField' => $result->withoutField],
                $records
            );
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            $this->importTargets->deleteEmpty($newFolders, $user);
            throw $exception;
        }
        $this->cacheManager->flushCachesInGroup('pages');

        return ['uid' => $uid, 'error' => '', 'argument' => ''];
    }
}
