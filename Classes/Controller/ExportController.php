<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Controller;

use KBM\GyGedcom\Export\ExportOptions;
use KBM\GyGedcom\Export\ExportResult;
use KBM\GyGedcom\Export\GedcomExporter;
use KBM\GyGedcom\Export\LivingAgeSetting;
use KBM\GyGedcom\Export\ZipWriter;
use KBM\GyGedcom\Tree\FamilyTreeFinder;
use KBM\GyGedcom\Tree\FamilyTreeLoader;
use KBM\GyGedcom\Tree\TreeKey;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\SelfEmittableLazyOpenStream;
use TYPO3\CMS\Core\Http\StreamFactory;

/**
 * Backend module to export the family tree selected in the page tree
 */
#[AsController]
final class ExportController
{
    private const LABELS = 'LLL:EXT:gy_gedcom/Resources/Private/Language/locallang.xlf:';
    /** Many photos need more time than PHP usually has for a page */
    private const MAX_SECONDS = 900;

    public function __construct(
        private readonly ModuleTemplateFactory $moduleTemplateFactory,
        private readonly StreamFactory $streamFactory,
        private readonly LivingAgeSetting $livingAgeSetting,
        private readonly FamilyTreeFinder $familyTreeFinder,
        private readonly FamilyTreeLoader $familyTreeLoader,
        private readonly TreeKey $treeKey,
        private readonly GedcomExporter $gedcomExporter,
        private readonly ZipWriter $zipWriter
    ) {
    }

    /**
     * Shows the options and what the file would contain.
     */
    public function indexAction(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->getBackendUser();
        $id = $this->getPageUid($request);
        $moduleTemplate = $this->moduleTemplateFactory->create($request);
        $moduleTemplate->setTitle($GLOBALS['LANG']->sL(self::LABELS . 'title'));

        $tree = $this->familyTreeFinder->find($id, $user);
        if ($tree === null) {
            return $moduleTemplate
                ->assignMultiple(['id' => $id, 'trees' => $this->familyTreeFinder->findAll($user)])
                ->renderResponse('Export/Select');
        }

        $options = $request->getMethod() === 'POST'
            ? ExportOptions::fromForm((array)$request->getParsedBody(), $this->livingAgeSetting->get($tree['folders'][0]), $this->treeKey->get($tree['folders'][0]))
            : $this->getDefaultOptions($tree['folders'][0]);
        $result = $this->export($tree, $options);

        return $moduleTemplate
            ->assignMultiple([
                'id' => $id,
                'tree' => $tree['title'],
                'options' => $options,
                'result' => $result,
                'fileSize' => strlen($result->content) + $result->fileSize,
            ])
            ->renderResponse('Export/Index');
    }

    public function downloadAction(ServerRequestInterface $request): ResponseInterface
    {
        $tree = $this->familyTreeFinder->find($this->getPageUid($request), $this->getBackendUser());
        if ($tree === null) {
            return new Response(null, 403);
        }
        $options = ExportOptions::fromForm((array)$request->getParsedBody(), $this->livingAgeSetting->get($tree['folders'][0]), $this->treeKey->get($tree['folders'][0]));
        $result = $this->export($tree, $options);
        $fileName = $this->getFileName($tree['title']);
        $stream = $this->streamFactory->createStream($result->content);
        if ($options->withPhotos) {
            set_time_limit(self::MAX_SECONDS);
            $stream = new SelfEmittableLazyOpenStream($this->zipWriter->write($fileName, $result->content, $result->files));
            $fileName = pathinfo($fileName, PATHINFO_FILENAME) . '.zip';
        }

        return new Response($stream, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="' . $fileName . '"',
            'Content-Length' => (string)$stream->getSize(),
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @param array{title:string, folders:non-empty-list<int>} $tree
     */
    private function export(array $tree, ExportOptions $options): ExportResult
    {
        return $this->gedcomExporter->export(
            $this->familyTreeLoader->load($tree['folders']),
            $options,
            new \DateTimeImmutable('now', new \DateTimeZone(date_default_timezone_get())),
            $this->getFileName($tree['title'])
        );
    }

    private function getDefaultOptions(int $folder): ExportOptions
    {
        $user = $this->getBackendUser()->user;

        return new ExportOptions(
            livingAge: $this->livingAgeSetting->get($folder),
            submitter: trim((string)$user['realName']) ?: (string)$user['username'],
            treeKey: $this->treeKey->get($folder)
        );
    }

    private function getFileName(string $title): string
    {
        $title = transliterator_transliterate('de-ASCII; Any-Latin; Latin-ASCII', $title) ?: 'family-tree';
        $title = trim(preg_replace('/[^A-Za-z0-9]+/', '-', $title) ?? '', '-') ?: 'family-tree';

        return $title . '-' . date('Y-m-d') . '.ged';
    }

    private function getPageUid(ServerRequestInterface $request): int
    {
        $id = $request->getParsedBody()['id'] ?? $request->getQueryParams()['id'] ?? 0;

        return is_scalar($id) ? (int)$id : 0;
    }

    private function getBackendUser(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }
}
