<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

use KBM\Genealogy\Editing\RelatedRecords;
use KBM\GyGedcom\Check\FileChecker;
use KBM\GyGedcom\Gedcom\GedcomException;
use KBM\GyGedcom\Import\ImportFile;
use KBM\GyGedcom\Import\ImportPlan;
use KBM\GyGedcom\Import\ImportRepository;
use KBM\GyGedcom\Import\ImportService;
use KBM\GyGedcom\Import\ImportWriter;
use KBM\GyGedcom\Import\PhotoStorage;
use KBM\GyGedcom\Tree\FamilyTreeLoader;
use KBM\GyGedcom\Tree\TreeKey;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Compares a GEDCOM file with an existing family tree and merges it
 */
final class MergeService
{
    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly CacheManager $cacheManager,
        private readonly ImportService $importService,
        private readonly ImportRepository $importRepository,
        private readonly ImportWriter $importWriter,
        private readonly FamilyTreeLoader $familyTreeLoader,
        private readonly TreeKey $treeKey,
        private readonly ProfileBuilder $profileBuilder,
        private readonly HintFinder $hintFinder,
        private readonly PersonMatcher $personMatcher,
        private readonly Branch $branch,
        private readonly PhotoFinder $photoFinder,
        private readonly RecordComparer $recordComparer,
        private readonly MergePlanner $mergePlanner,
        private readonly MergeWriter $mergeWriter,
        private readonly PhotoStorage $photoStorage,
        private readonly FileChecker $fileChecker,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Compares a file with a family tree. Nothing is changed.
     *
     * @param non-empty-list<int> $folders Folders of the family tree, the main folder first
     * @return MergeDraft|null Null if the file can not be imported
     */
    public function prepare(ImportFile $file, array $folders, Decisions $decisions): ?MergeDraft
    {
        ['document' => $document, 'plan' => $plan, 'result' => $result] = $this->importService->check($file, $folders[0]);
        if (!$result->isImportable()) {
            return null;
        }
        // Hidden people have to be found, too, otherwise they would exist twice after the merge.
        $tree = $this->familyTreeLoader->load($folders, true);
        $treePeople = $this->profileBuilder->buildFromTree($tree);
        $filePeople = $this->profileBuilder->buildFromPlan($plan, $this->findLinks($plan, $folders[0]));
        $this->hintFinder->addHints($filePeople, $treePeople, $this->findLists($plan, $folders[0]));

        $matches = $this->applyDecisions($this->personMatcher->match($filePeople, $treePeople, $decisions->getMatches()), $decisions);
        // Everybody is recognized first, because relatives outside of the branch help to recognize the people in it.
        $isBranchUnknown = $decisions->branchPerson !== '' && !isset($filePeople[$decisions->branchPerson]);
        if ($decisions->branchPerson !== '' && !$isBranchUnknown) {
            $matches = $this->branch->limit($matches, $this->branch->find($filePeople, $decisions->branchPerson, $decisions->branchScope));
        }
        if (!$decisions->withPhotos) {
            $plan->photos = [];
        }
        $files = $this->photoFinder->find($plan, $file, $tree);
        $comparison = $this->recordComparer->compare($plan, $tree, $matches, $files);
        foreach ($comparison->changes as $id => $changes) {
            foreach ($changes as $change) {
                $change->isTaken = $decisions->fields[$id][$change->key] ?? $change->isDefault();
            }
        }

        return new MergeDraft($document, $result, $plan, $tree, $filePeople, $treePeople, $matches, $comparison, $this->mergePlanner->build($plan, $tree, $matches, $comparison, $files), $decisions, $isBranchUnknown);
    }

    /**
     * Saves everything or nothing.
     *
     * @param array{title:string, folders:non-empty-list<int>} $target
     * @param string $photoFolder Folder in the file list, for example "1:/genealogy/images/". It is only used for new files.
     * @return int Uid in the history of the imports
     * @throws GedcomException If the folder for the photos is not possible
     */
    public function merge(MergeDraft $draft, ImportFile $file, string $photoFolder, array $target, string $fileName, BackendUserAuthentication $user): int
    {
        if (!$draft->isReady() || !$user->isAdmin() || $user->workspace !== 0) {
            throw new \LogicException('This merge is not possible.', 1798560003);
        }
        $folder = $target['folders'][0];
        $plan = $draft->plan;
        $unknown = (string)$GLOBALS['LANG']->sL(ImportService::LABEL_UNKNOWN);
        $photoTarget = $plan->hasNewFiles() ? $this->photoStorage->openFolder($photoFolder) : null;
        if ($plan->hasNewFiles() && $photoTarget === null) {
            throw new GedcomException('error.photoFolder', $photoFolder);
        }
        $newPhotoFolders = $photoTarget['newFolders'] ?? [];
        $newFiles = [];
        $connection = $this->connectionPool->getConnectionForTable(ImportRepository::TABLE);
        try {
            $messages = $photoTarget === null ? [] : $this->photoStorage->store($plan->additions, $file, $photoTarget['folder'], $newFiles, $plan->files);
            $files = $newFiles + $plan->files;
            $connection->beginTransaction();
            $records = $this->importWriter->write($plan->additions, $folder, RelatedRecords::getDataFolder($folder), $unknown, $files, $plan->knownPeople, $plan->positions, $plan->knownSources, true);
            $remark = $fileName . ', ' . date('d.m.Y', $GLOBALS['EXEC_TIME']) . ':';
            $updates = $this->mergeWriter->write($plan, $draft->tree, $this->importWriter->getUids(), $files, $remark, $unknown, $this->importWriter->getAddressZip(...));
            $records += array_filter(['sys_file' => $newFiles]);
            $uid = $this->importRepository->add(
                $folder,
                $target['title'],
                (int)$user->user['uid'],
                (string)$user->user['username'],
                $fileName,
                trim($draft->document->getSourceProgram() . ', GEDCOM ' . $draft->document->getVersion(), ', '),
                [
                    'isMerge' => true,
                    'counts' => array_map(count(...), $records) + ['person' => 0, 'changedPeople' => $plan->getCounts()['changedPeople']],
                    'messages' => [...$this->fileChecker->summarize([...$messages, ...$draft->comparison->messages]), ...$draft->check->messages],
                    'withoutField' => $draft->check->withoutField,
                    'photoFolder' => $newFiles === [] ? '' : $photoTarget['folder']->getCombinedIdentifier(),
                    'newPhotoFolders' => $newPhotoFolders,
                ],
                $records + ['known' => $plan->knownPeople, 'updates' => $updates]
            );
            $connection->commit();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->photoStorage->delete(array_values($newFiles), $newPhotoFolders);
            throw $exception;
        }
        try {
            $this->cacheManager->flushCachesInGroup('pages');
        } catch (\Exception $exception) {
            // Everything is saved, so this must not look like a failure.
            $this->logger->error('Caches not cleared after a merge', ['exception' => $exception]);
        }

        return $uid;
    }

    private function applyDecisions(MatchResult $matches, Decisions $decisions): MatchResult
    {
        $new = $empty = $skipped = [];
        foreach ([...$matches->new, ...$matches->empty] as $id) {
            $decision = $decisions->people[$id] ?? '';
            if ($decision === Decisions::NEW) {
                $new[] = $id;
            } elseif ($decision === Decisions::SKIP) {
                $skipped[] = $id;
            } elseif (in_array($id, $matches->empty, true)) {
                $empty[] = $id;
            } elseif ($decisions->withNewPeople) {
                $new[] = $id;
            } else {
                $skipped[] = $id;
            }
        }

        return new MatchResult(
            $matches->certain,
            $decisions->skipUncertain ? [] : $matches->uncertain,
            $new,
            $empty,
            $decisions->skipUncertain ? [...array_keys($matches->uncertain), ...$skipped] : $skipped
        );
    }

    /**
     * Returns the people with a reference number from an export of this family tree.
     *
     * @return array<int|string, int>
     */
    private function findLinks(ImportPlan $plan, int $folder): array
    {
        $key = $this->treeKey->get($folder);
        $links = [];
        foreach ($plan->references as $id => $references) {
            foreach ($references as $reference) {
                if ($reference['tree'] === $key) {
                    $links[$id] = $reference['uid'];
                }
            }
        }

        // A number that several people have proves nothing.
        $counts = array_count_values($links);

        return array_filter($links, static fn (int $uid): bool => $counts[$uid] === 1);
    }

    /**
     * Returns the identifiers of earlier imports. Exports without reference numbers contain the uid in the identifier.
     *
     * @return list<array<int|string, int>>
     */
    private function findLists(ImportPlan $plan, int $folder): array
    {
        $lists = $this->importRepository->findPeople($folder);
        if ($plan->isOwnFile) {
            $uids = [];
            foreach (array_keys($plan->people) as $id) {
                if (preg_match('/^I(\d+)$/', (string)$id, $matches) === 1) {
                    $uids[$id] = (int)$matches[1];
                }
            }
            $lists[] = $uids;
        }

        return $lists;
    }
}
