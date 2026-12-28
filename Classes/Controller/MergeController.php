<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Controller;

use KBM\GyGedcom\Gedcom\GedcomException;
use KBM\GyGedcom\Import\ImportFile;
use KBM\GyGedcom\Import\PendingFiles;
use KBM\GyGedcom\Merge\Decisions;
use KBM\GyGedcom\Merge\MergeDraft;
use KBM\GyGedcom\Merge\MergeService;
use KBM\GyGedcom\Merge\MergeViewBuilder;
use KBM\GyGedcom\Tree\FamilyTreeFinder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;

/**
 * Backend module to merge an uploaded GEDCOM file into an existing family tree, only for administrators
 *
 * The decisions of the user are stored together with the uploaded file. Until the merge starts, the family tree is not
 * changed.
 */
#[AsController]
final class MergeController
{
    private const LABELS = 'LLL:EXT:gy_gedcom/Resources/Private/Language/locallang.xlf:';
    private const MAX_SECONDS = 900;
    private const MAX_NAMES = 20;

    public function __construct(
        private readonly ModuleTemplateFactory $moduleTemplateFactory,
        private readonly UriBuilder $uriBuilder,
        private readonly FlashMessageService $flashMessageService,
        private readonly PendingFiles $pendingFiles,
        private readonly FamilyTreeFinder $familyTreeFinder,
        private readonly MergeService $mergeService,
        private readonly MergeViewBuilder $mergeViewBuilder,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Shows who is recognized and what a merge would change.
     */
    public function compareAction(ServerRequestInterface $request): ResponseInterface
    {
        $target = $this->findTarget($request);
        if ($target instanceof ResponseInterface) {
            return $target;
        }
        set_time_limit(self::MAX_SECONDS);
        try {
            $draft = $this->mergeService->prepare(ImportFile::open($target['path']), $target['folders'], $this->readDecisions($target));
        } catch (GedcomException $exception) {
            return $this->redirectToForm($request, $exception->getMessage(), $exception->argument);
        }

        return $draft === null
            ? $this->redirectToForm($request, 'error.notImportable')
            : $this->render($request, $target, $draft);
    }

    /**
     * Saves the decisions of one page.
     */
    public function decideAction(ServerRequestInterface $request): ResponseInterface
    {
        $target = $this->findTarget($request);
        if ($target instanceof ResponseInterface) {
            return $target;
        }
        $data = (array)$request->getParsedBody();
        if (($data['isComplete'] ?? '') !== '1') {
            // PHP removes fields if there are more than max_input_vars.
            $this->addMessage('error.tooManyFields', ContextualFeedbackSeverity::ERROR);

            return $this->redirectToCompare($request, $target);
        }
        $decisions = $this->readDecisions($target);
        if (isset($data['options'])) {
            $decisions->withNewPeople = ($data['withNewPeople'] ?? '') === '1';
            $decisions->skipUncertain = ($data['skipUncertain'] ?? '') === '1';
        }
        $decisions->addRows(is_array($data['rows'] ?? null) ? $data['rows'] : []);
        if (!$this->pendingFiles->writeState($target['user'], $target['upload'], 'decisions-' . $target['folders'][0], $decisions->toJson())) {
            return $this->redirectToForm($request, 'error.expired');
        }
        $this->addMessage('merge.saved', ContextualFeedbackSeverity::OK);

        return $this->redirectToCompare($request, $target, isset($data['next']) ? 1 : 0);
    }

    /**
     * Merges the file if nothing changed since the user saw the last page.
     */
    public function mergeAction(ServerRequestInterface $request): ResponseInterface
    {
        $target = $this->findTarget($request);
        if ($target instanceof ResponseInterface) {
            return $target;
        }
        $data = (array)$request->getParsedBody();
        if (($data['confirm'] ?? '') !== '1') {
            $this->addMessage('error.confirmMerge', ContextualFeedbackSeverity::WARNING);

            return $this->redirectToCompare($request, $target);
        }
        $decisions = $this->readDecisions($target);
        $before = json_decode($this->pendingFiles->readState($target['user'], $target['upload'], 'seen-' . $target['folders'][0]), true) ?: [];
        // From now on, a second click finds no file.
        $file = $this->pendingFiles->claim($target['user'], $target['upload']);
        if ($file === null) {
            return $this->redirectToForm($request, 'error.expired');
        }

        set_time_limit(self::MAX_SECONDS);
        // The merge must not stop halfway if the user closes the page.
        ignore_user_abort(true);
        try {
            $draft = $this->mergeService->prepare(ImportFile::open($file['path']), $target['folders'], $decisions);
            if ($draft === null || !$draft->isReady() || $this->getFingerprint($draft->getHashes()) !== ($data['fingerprint'] ?? '')) {
                $this->pendingFiles->release($file);

                return $draft === null
                    ? $this->redirectToForm($request, 'error.notImportable')
                    : $this->render($request, $target, $draft, $this->mergeViewBuilder->findChanged($draft, $before));
            }
            $uid = $this->mergeService->merge($draft, $target, $file['name'], $this->getBackendUser());
        } catch (\Throwable $exception) {
            $this->logger->error('Merge of a GEDCOM file failed', ['exception' => $exception]);
            $this->pendingFiles->release($file);
            $this->addMessage('error.merge', ContextualFeedbackSeverity::ERROR, $exception->getMessage());

            return $this->redirectToCompare($request, $target);
        }
        @unlink($file['path']);
        $this->pendingFiles->remove($target['user']);
        $this->addMessage('merge.done', ContextualFeedbackSeverity::OK);

        return new RedirectResponse((string)$this->uriBuilder->buildUriFromRoute('gy_gedcom.show', ['id' => $this->getPageUid($request), 'import' => $uid]), 303);
    }

    /**
     * @param array{title:string, folders:non-empty-list<int>, user:int, upload:string, name:string, path:string} $target
     * @param list<string>|null $changed Names of people who changed since the last page, null if this was not checked
     */
    private function render(ServerRequestInterface $request, array $target, MergeDraft $draft, ?array $changed = null): ResponseInterface
    {
        $query = $request->getQueryParams();
        $view = $this->mergeViewBuilder->build($draft, is_string($query['view'] ?? null) ? $query['view'] : '', (int)($query['page'] ?? 1));
        $hashes = $draft->getHashes();
        $seen = json_encode($hashes, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!$this->pendingFiles->writeState($target['user'], $target['upload'], 'seen-' . $target['folders'][0], $seen)) {
            return $this->redirectToForm($request, 'error.expired');
        }

        $moduleTemplate = $this->moduleTemplateFactory->create($request);
        $moduleTemplate->setTitle($this->getLabel('title'));

        return $moduleTemplate
            ->assignMultiple([
                'id' => $this->getPageUid($request),
                'upload' => $target['upload'],
                'fileName' => $target['name'],
                'tree' => $target['title'],
                'folder' => $target['folders'][0],
                'parameters' => ['id' => $this->getPageUid($request), 'upload' => $target['upload'], 'tree' => $target['folders'][0]],
                'view' => $view,
                'plan' => $draft->plan,
                'counts' => $draft->plan->getCounts(),
                'decisions' => $draft->decisions,
                'isReady' => $draft->isReady(),
                'hasPhotos' => $draft->file->media !== [],
                'suggestions' => $view->rows === [] ? [] : $this->mergeViewBuilder->buildSuggestions($draft),
                'fingerprint' => $this->getFingerprint($hashes),
                'isChanged' => $changed !== null,
                'changed' => array_slice($changed ?? [], 0, self::MAX_NAMES),
                'changedCount' => count($changed ?? []),
            ])
            ->renderResponse('Merge/Compare');
    }

    /**
     * Returns the uploaded file and the family tree, or a redirect with an error message.
     *
     * @return array{title:string, folders:non-empty-list<int>, user:int, upload:string, name:string, path:string}|ResponseInterface
     */
    private function findTarget(ServerRequestInterface $request): array|ResponseInterface
    {
        $user = $this->getBackendUser();
        $data = (array)$request->getParsedBody() + $request->getQueryParams();
        if (!$user->isAdmin() || $user->workspace !== 0) {
            return $this->redirectToForm($request, 'error.access');
        }
        $upload = is_string($data['upload'] ?? null) ? $data['upload'] : '';
        $file = $this->pendingFiles->find((int)$user->user['uid'], $upload);
        if ($file === null) {
            return $this->redirectToForm($request, 'error.expired');
        }
        $tree = $this->familyTreeFinder->find(is_scalar($data['tree'] ?? null) ? (int)$data['tree'] : 0, $user);
        if ($tree === null) {
            return $this->redirectToForm($request, 'error.tree');
        }

        return [...$tree, 'user' => (int)$user->user['uid'], 'upload' => $upload, ...$file];
    }

    /**
     * @param array{folders:non-empty-list<int>, user:int, upload:string} $target
     */
    private function readDecisions(array $target): Decisions
    {
        return Decisions::fromJson($this->pendingFiles->readState($target['user'], $target['upload'], 'decisions-' . $target['folders'][0]));
    }

    /**
     * @param array<int|string, string> $hashes
     */
    private function getFingerprint(array $hashes): string
    {
        return md5(json_encode($hashes, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * @param array{folders:non-empty-list<int>, upload:string} $target
     */
    private function redirectToCompare(ServerRequestInterface $request, array $target, int $nextPages = 0): ResponseInterface
    {
        $query = $request->getQueryParams();

        return new RedirectResponse((string)$this->uriBuilder->buildUriFromRoute('gy_gedcom.compare', [
            'id' => $this->getPageUid($request),
            'upload' => $target['upload'],
            'tree' => $target['folders'][0],
            'view' => is_string($query['view'] ?? null) ? $query['view'] : '',
            'page' => max(1, (int)($query['page'] ?? 1)) + $nextPages,
        ]), 303);
    }

    private function redirectToForm(ServerRequestInterface $request, string $message, string $argument = ''): ResponseInterface
    {
        $this->addMessage($message, ContextualFeedbackSeverity::ERROR, $argument);

        return new RedirectResponse((string)$this->uriBuilder->buildUriFromRoute('gy_gedcom.import', ['id' => $this->getPageUid($request)]), 303);
    }

    private function addMessage(string $key, ContextualFeedbackSeverity $severity, string $argument = ''): void
    {
        $this->flashMessageService->getMessageQueueByIdentifier()->enqueue(new FlashMessage(sprintf($this->getLabel($key), $argument), '', $severity, true));
    }

    private function getLabel(string $key): string
    {
        return $GLOBALS['LANG']->sL(self::LABELS . $key);
    }

    private function getPageUid(ServerRequestInterface $request): int
    {
        return (int)($request->getQueryParams()['id'] ?? 0);
    }

    private function getBackendUser(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }
}
