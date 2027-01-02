<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Controller;

use KBM\GyGedcom\Check\FileChecker;
use KBM\GyGedcom\Gedcom\GedcomException;
use KBM\GyGedcom\Import\ImportFile;
use KBM\GyGedcom\Import\ImportRepository;
use KBM\GyGedcom\Import\ImportService;
use KBM\GyGedcom\Import\ImportTargets;
use KBM\GyGedcom\Import\ImportUndo;
use KBM\GyGedcom\Import\PendingFiles;
use KBM\GyGedcom\Import\PhotoStorage;
use KBM\GyGedcom\Tree\FamilyTreeFinder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplate;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Backend module to check and import GEDCOM files, with the history of the imports
 */
#[AsController]
final class ImportController
{
    private const LABELS = 'LLL:EXT:gy_gedcom/Resources/Private/Language/locallang.xlf:';
    /** Large files need more time than PHP usually has for a page */
    private const MAX_SECONDS = 900;

    public function __construct(
        private readonly ModuleTemplateFactory $moduleTemplateFactory,
        private readonly UriBuilder $uriBuilder,
        private readonly FlashMessageService $flashMessageService,
        private readonly LoggerInterface $logger,
        private readonly ImportService $importService,
        private readonly ImportTargets $importTargets,
        private readonly ImportRepository $importRepository,
        private readonly ImportUndo $importUndo,
        private readonly FamilyTreeFinder $familyTreeFinder,
        private readonly PendingFiles $pendingFiles,
        private readonly PhotoStorage $photoStorage
    ) {
    }

    public function indexAction(ServerRequestInterface $request): ResponseInterface
    {
        return $this->renderForm($request);
    }

    /**
     * Shows the content of a file. Nothing is saved except for the file itself, which the import needs afterwards.
     */
    public function checkAction(ServerRequestInterface $request): ResponseInterface
    {
        ['file' => $file, 'media' => $mediaFile] = $request->getUploadedFiles() + ['file' => null, 'media' => null];
        $maxFileSize = GeneralUtility::getMaxUploadFileSize() * 1024;
        if ($file === null && (int)($request->getServerParams()['CONTENT_LENGTH'] ?? 0) > $maxFileSize) {
            // PHP removes everything if the request is larger than post_max_size.
            return $this->renderForm($request, 'error.size', $this->formatSize($maxFileSize));
        }
        if (!$file instanceof UploadedFileInterface || $file->getError() === UPLOAD_ERR_NO_FILE) {
            return $this->renderForm($request, 'error.noFile');
        }
        $mediaFile = $mediaFile instanceof UploadedFileInterface && $mediaFile->getError() !== UPLOAD_ERR_NO_FILE ? $mediaFile : null;
        $errors = array_diff([$file->getError(), $mediaFile?->getError() ?? UPLOAD_ERR_OK], [UPLOAD_ERR_OK]);
        if (array_intersect($errors, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE]) !== []) {
            return $this->renderForm($request, 'error.size', $this->formatSize($maxFileSize));
        }
        if ($errors !== []) {
            return $this->renderForm($request, 'error.upload');
        }

        $user = $this->getBackendUser();
        $userUid = (int)$user->user['uid'];
        $fileName = basename((string)$file->getClientFilename());
        $upload = $this->pendingFiles->store($userUid, $fileName, $file);
        set_time_limit(self::MAX_SECONDS);
        $mediaPath = '';
        try {
            if ($mediaFile !== null) {
                $mediaPath = $this->pendingFiles->createTemporaryPath();
                $mediaFile->moveTo($mediaPath);
                ImportFile::combine($this->pendingFiles->getPath($userUid, $upload), $mediaPath);
            }
            ['document' => $document, 'plan' => $plan, 'result' => $result] = $this->importService->check(ImportFile::open($this->pendingFiles->getPath($userUid, $upload)));
        } catch (GedcomException $exception) {
            $this->pendingFiles->remove($userUid);

            return $this->renderForm($request, $exception->getMessage(), $exception->argument);
        } finally {
            if ($mediaPath !== '') {
                @unlink($mediaPath);
            }
        }

        $page = $this->getPageUid($request);
        $targets = $result->isImportable() ? $this->importTargets->findAll($user) : [];
        $mayCreate = $result->isImportable() && $user->isAdmin() && $user->workspace === 0;
        // Only administrators may merge, because this can change many people at once.
        $trees = $mayCreate ? $this->familyTreeFinder->findAll($user) : [];
        if ($targets === [] && !$mayCreate) {
            $this->pendingFiles->remove($userUid);
        }

        return $this->createModuleTemplate($request)
            ->assignMultiple([
                'fileName' => $fileName,
                'version' => $document->getVersion(),
                'encoding' => $document->encoding,
                'program' => $document->getSourceProgram(),
                'lineCount' => $document->lineCount,
                'result' => $result,
                'isImportable' => $result->isImportable(),
                'maxPeople' => FileChecker::MAX_PEOPLE,
                'targets' => $targets,
                'mayCreate' => $mayCreate,
                'trees' => $trees,
                'selectedTree' => $trees === [] ? 0 : $this->familyTreeFinder->find($page, $user)['folders'][0] ?? 0,
                'title' => pathinfo($fileName, PATHINFO_FILENAME),
                // Not "token": TYPO3 uses this name for its own protection of forms.
                'upload' => $upload,
                'hasPhotos' => $plan->photos !== [],
                'photoFolder' => $plan->photos === [] ? '' : $this->photoStorage->getDefaultFolder(isset($targets[$page]) ? $page : 0),
                'photoFolders' => $plan->photos === [] ? [] : $this->photoStorage->findFolders(),
            ])
            ->renderResponse('Import/Check');
    }

    public function importAction(ServerRequestInterface $request): ResponseInterface
    {
        $data = (array)$request->getParsedBody();
        $text = static fn (string $key): string => is_string($data[$key] ?? null) ? trim($data[$key]) : '';
        $user = $this->getBackendUser();
        $file = $this->pendingFiles->claim((int)$user->user['uid'], $text('upload'));
        if ($file === null) {
            return $this->renderForm($request, 'error.expired');
        }

        set_time_limit(self::MAX_SECONDS);
        // The import must not stop halfway if the user closes the page.
        ignore_user_abort(true);
        try {
            $result = $this->importService->import(
                ImportFile::open($file['path']),
                $file['name'],
                (int)$text('folder'),
                mb_substr($text('title'), 0, 255),
                $text('withPhotos') === '1' ? $text('photoFolder') : null,
                $user
            );
        } catch (\Throwable $exception) {
            $this->logger->error('GEDCOM import failed', ['exception' => $exception]);

            return $this->renderForm($request, 'error.import', $exception->getMessage());
        } finally {
            @unlink($file['path']);
        }
        if ($result['error'] !== '') {
            return $this->renderForm($request, $result['error'], $result['argument']);
        }
        BackendUtility::setUpdateSignal('updatePageTree');

        return $this->redirectToImport($request, $result['uid'], 'import.done');
    }

    public function historyAction(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->getBackendUser();
        $imports = array_filter(
            $this->importRepository->findAll(),
            static fn (array $import): bool => $user->isAdmin() || $import['be_user'] === (int)$user->user['uid']
        );

        return $this->createModuleTemplate($request)->assign('imports', $imports)->renderResponse('Import/History');
    }

    public function showAction(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->getBackendUser();
        $import = $this->importRepository->findByUid((int)($request->getQueryParams()['import'] ?? 0));
        if ($import === null || (!$user->isAdmin() && $import['be_user'] !== (int)$user->user['uid'])) {
            return $this->redirectToHistory($request, 'error.access', ContextualFeedbackSeverity::ERROR);
        }
        $mayUndo = $import['undone_at'] === 0 && $this->importUndo->isAllowed($import, $user);

        return $this->createModuleTemplate($request)
            ->assignMultiple([
                'import' => $import,
                'counts' => array_diff_key($import['report']['counts'] ?? [], ['pages' => true]),
                'mayUndo' => $mayUndo,
                'changes' => $mayUndo ? $this->importUndo->findChanges($import) : [],
            ])
            ->renderResponse('Import/Show');
    }

    public function undoAction(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->getBackendUser();
        $data = (array)$request->getParsedBody();
        $import = $this->importRepository->findByUid((int)($data['import'] ?? 0));
        if ($import === null || !$this->importUndo->isAllowed($import, $user)) {
            return $this->redirectToHistory($request, 'error.access', ContextualFeedbackSeverity::ERROR);
        }
        if (($data['confirm'] ?? '') !== '1') {
            return $this->redirectToImport($request, $import['uid'], 'error.confirm', ContextualFeedbackSeverity::WARNING);
        }
        set_time_limit(self::MAX_SECONDS);
        ignore_user_abort(true);
        try {
            $isUndone = $this->importUndo->undo($import, $user);
        } catch (\Throwable $exception) {
            $this->logger->error('Undo of a GEDCOM import failed', ['exception' => $exception]);

            return $this->redirectToImport($request, $import['uid'], 'error.undo', ContextualFeedbackSeverity::ERROR);
        }
        BackendUtility::setUpdateSignal('updatePageTree');

        return $isUndone
            ? $this->redirectToImport($request, $import['uid'], 'undo.done')
            : $this->redirectToImport($request, $import['uid'], 'error.undone', ContextualFeedbackSeverity::WARNING);
    }

    private function renderForm(ServerRequestInterface $request, string $error = '', string $argument = ''): ResponseInterface
    {
        $user = $this->getBackendUser();
        $merges = [];
        foreach ($user->isAdmin() && $user->workspace === 0 ? $this->pendingFiles->findKept((int)$user->user['uid']) : [] as $merge) {
            $merges[] = [...$merge, 'tree' => $this->familyTreeFinder->find($merge['folder'], $user)['title'] ?? ''];
        }

        return $this->createModuleTemplate($request)
            ->assignMultiple([
                'merges' => $merges,
                'keptDays' => PendingFiles::MAX_DAYS_KEPT,
                'error' => $error,
                'argument' => $argument,
                'maxFileSize' => $this->formatSize(ImportFile::MAX_GEDCOM_SIZE),
                'maxZipSize' => $this->formatSize(GeneralUtility::getMaxUploadFileSize() * 1024),
            ])
            ->renderResponse('Import/Index')
            ->withStatus($error === '' ? 200 : 422);
    }

    private function formatSize(int $bytes): string
    {
        return (string)round($bytes / 1024 / 1024, 1);
    }

    private function redirectToImport(ServerRequestInterface $request, int $uid, string $message, ContextualFeedbackSeverity $severity = ContextualFeedbackSeverity::OK): ResponseInterface
    {
        return $this->redirect('gy_gedcom.show', ['id' => $this->getPageUid($request), 'import' => $uid], $message, $severity);
    }

    private function redirectToHistory(ServerRequestInterface $request, string $message, ContextualFeedbackSeverity $severity): ResponseInterface
    {
        return $this->redirect('gy_gedcom.history', ['id' => $this->getPageUid($request)], $message, $severity);
    }

    /**
     * @param array<string, int> $parameters
     */
    private function redirect(string $route, array $parameters, string $message, ContextualFeedbackSeverity $severity): ResponseInterface
    {
        $this->flashMessageService->getMessageQueueByIdentifier()->enqueue(
            new FlashMessage($GLOBALS['LANG']->sL(self::LABELS . $message), '', $severity, true)
        );

        return new RedirectResponse((string)$this->uriBuilder->buildUriFromRoute($route, $parameters), 303);
    }

    private function createModuleTemplate(ServerRequestInterface $request): ModuleTemplate
    {
        $moduleTemplate = $this->moduleTemplateFactory->create($request);
        $moduleTemplate->setTitle($GLOBALS['LANG']->sL(self::LABELS . 'title'));
        // The import does not depend on the page tree, but the export needs the selected family tree again.
        $moduleTemplate->assign('id', $this->getPageUid($request));

        return $moduleTemplate;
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
