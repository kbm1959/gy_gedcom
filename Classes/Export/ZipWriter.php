<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Export;

use KBM\GyGedcom\Import\PendingFiles;
use TYPO3\CMS\Core\Resource\ResourceFactory;

/**
 * Packs a GEDCOM file together with its photos, like GEDZIP of the GEDCOM project
 */
final class ZipWriter
{
    /** These files are already compressed */
    private const COMPRESSED = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'pdf', 'mp3', 'mp4', 'ogg', 'opus', 'webm', 'flac'];

    public function __construct(
        private readonly ResourceFactory $resourceFactory,
        private readonly PendingFiles $pendingFiles
    ) {
    }

    /**
     * @param array<string, int> $files Uids of the files by their path in the archive
     * @return string Path of a temporary file, which is deleted after the request
     */
    public function write(string $fileName, string $content, array $files): string
    {
        $path = $this->pendingFiles->createTemporaryPath('.zip');
        register_shutdown_function(static function () use ($path): void {
            @unlink($path);
        });
        $archive = new \ZipArchive();
        if ($archive->open($path, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            throw new \RuntimeException('The ZIP file could not be created.', 1798400005);
        }
        $archive->addFromString($fileName, $content);
        foreach ($files as $name => $uid) {
            $source = $this->resourceFactory->getFileObject($uid)->getForLocalProcessing(false);
            if (!$archive->addFile($source, $name)) {
                throw new \RuntimeException(sprintf('The file "%s" could not be added.', $name), 1798400006);
            }
            if (in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::COMPRESSED, true)) {
                $archive->setCompressionName($name, \ZipArchive::CM_STORE);
            }
        }
        if (!$archive->close()) {
            throw new \RuntimeException('The ZIP file could not be saved.', 1798400007);
        }

        return $path;
    }
}
