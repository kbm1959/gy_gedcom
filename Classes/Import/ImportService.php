<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use KBM\GyGedcom\Check\CheckResult;
use KBM\GyGedcom\Check\FileChecker;
use KBM\GyGedcom\Gedcom\GedcomDocument;
use KBM\GyGedcom\Gedcom\GedcomParser;
use KBM\GyGedcom\Tree\EventTypeLoader;
use KBM\GyGedcom\Tree\FamilyTreeFinder;
use KBM\GyGedcom\Tree\NameTypeLoader;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Checks and imports GEDCOM files
 */
final class ImportService
{

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly CacheManager $cacheManager,
        private readonly GedcomParser $gedcomParser,
        private readonly CountryListLoader $countryListLoader,
        private readonly EventTypeLoader $eventTypeLoader,
        private readonly NameTypeLoader $nameTypeLoader,
        private readonly ImportPlanBuilder $importPlanBuilder,
        private readonly MediaLinks $mediaLinks,
        private readonly PhotoMatcher $photoMatcher,
        private readonly PhotoStorage $photoStorage,
        private readonly FileChecker $fileChecker,
        private readonly ImportWriter $importWriter,
        private readonly ImportTargets $importTargets,
        private readonly ImportRepository $importRepository,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param int $folder Main folder of the family tree the file is for, 0 if this is a new one or not known yet
     * @return array{document:GedcomDocument, plan:ImportPlan, result:CheckResult}
     */
    public function check(ImportFile $file, int $folder = 0): array
    {
        $document = $this->gedcomParser->parse($file->gedcom);
        $messages = [];
        if ($file->mediaLinks !== '') {
            ['document' => $document, 'messages' => $messages] = $this->mediaLinks->add($document, $this->gedcomParser->parse($file->mediaLinks, true));
        }
        $plan = $this->importPlanBuilder->build(
            $document,
            $this->countryListLoader->load(),
            static fn (string $tag): string => (string)$GLOBALS['LANG']->sL(EventTypeLoader::TAG_LABELS . $tag),
            $this->eventTypeLoader->load($folder),
            $this->nameTypeLoader->load($folder)
        );
        array_push($plan->messages, ...$messages);
        $getTypes = static fn (string $list): array => GeneralUtility::trimExplode(',', strtolower($list), true);
        $this->photoMatcher->match($plan, $file, $getTypes($GLOBALS['TYPO3_CONF_VARS']['GFX']['imagefile_ext']), $getTypes($GLOBALS['TYPO3_CONF_VARS']['SYS']['mediafile_ext']));

        return ['document' => $document, 'plan' => $plan, 'result' => $this->fileChecker->check($document, $plan)];
    }

    /**
     * Imports a file completely or not at all.
     *
     * @param int $folder Empty folder, 0 to create a new family tree
     * @param string $title Title of the new family tree
     * @param string|null $photoFolder Folder in the file list, for example "1:/genealogy/images/", or null to import no photos
     * @return array{uid:int, error:string, argument:string} Uid of the import, or the key of an error message
     */
    public function import(ImportFile $file, string $fileName, int $folder, string $title, ?string $photoFolder, BackendUserAuthentication $user): array
    {
        $failure = static fn (string $error, string $argument = ''): array => ['uid' => 0, 'error' => $error, 'argument' => $argument];
        ['document' => $document, 'plan' => $plan, 'result' => $result] = $this->check($file, $folder);
        if (!$result->isImportable()) {
            return $failure('error.notImportable');
        }
        if ($photoFolder === null) {
            $plan->photos = [];
        }
        if ($folder === 0 && (!$user->isAdmin() || $user->workspace !== 0 || $title === '')) {
            return $failure('error.target');
        }
        $missing = $this->importWriter->findMissingPermissions($plan, $user);
        if ($missing !== []) {
            return $failure('error.permissions', implode(', ', array_map(static fn (string $field): string => str_replace(FamilyTreeFinder::TABLE_PREFIX, '', $field), $missing)));
        }
        $target = $folder === 0 ? null : $this->importTargets->find($folder, $user);
        if ($folder !== 0 && $target === null) {
            return $failure('error.target');
        }
        $photoTarget = $plan->photos === [] ? null : $this->photoStorage->openFolder((string)$photoFolder);
        if ($plan->photos !== [] && $photoTarget === null) {
            return $failure('error.photoFolder', (string)$photoFolder);
        }
        $newPhotoFolders = $photoTarget['newFolders'] ?? [];

        $files = $newFolders = [];
        $connection = $this->connectionPool->getConnectionForTable(ImportRepository::TABLE);
        try {
            $messages = $photoTarget === null ? [] : $this->photoStorage->store($plan, $file, $photoTarget['folder'], $files);
            // The folders must exist before the transaction starts: TYPO3 empties its caches when a page is saved, and the
            // database ends a transaction without notice when a table is emptied.
            if ($target === null) {
                $target = $this->importTargets->create($title, $user);
                $newFolders = [$target['uid'], $target['dataFolder']];
            } elseif ($target['dataFolder'] === $target['uid']) {
                ['dataFolder' => $target['dataFolder'], 'newFolders' => $newFolders, 'message' => $message] = $this->importTargets->addDataFolder($target['uid'], $user);
                if ($message !== null) {
                    $messages[] = $message;
                }
            }
            $connection->beginTransaction();
            $records = $this->importWriter->write($plan, $target['uid'], $target['dataFolder'], $files);
            $records += array_filter(['sys_file' => $files, 'pages' => $newFolders]);
            $uid = $this->importRepository->add(
                $target['uid'],
                $target['title'],
                (int)$user->user['uid'],
                (string)$user->user['username'],
                $fileName,
                trim($document->getSourceProgram() . ', GEDCOM ' . $document->getVersion(), ', '),
                [
                    'counts' => array_map(count(...), $records),
                    'messages' => [...$this->fileChecker->summarize($messages), ...$result->messages],
                    'withoutField' => $result->withoutField,
                    'photoFolder' => $files === [] ? '' : $photoTarget['folder']->getCombinedIdentifier(),
                    'newPhotoFolders' => $newPhotoFolders,
                ],
                $records
            );
            $connection->commit();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->photoStorage->delete(array_values($files), $newPhotoFolders);
            $this->importTargets->deleteEmpty($newFolders, $user);
            throw $exception;
        }
        try {
            $this->cacheManager->flushCachesInGroup('pages');
        } catch (\Exception $exception) {
            // Everything is saved, so this must not look like a failure.
            $this->logger->error('Caches not cleared after a GEDCOM import or undo', ['exception' => $exception]);
        }

        return ['uid' => $uid, 'error' => '', 'argument' => ''];
    }
}
