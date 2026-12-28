<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use Psr\Http\Message\UploadedFileInterface;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Keeps uploaded files between the check and the import, outside of the web root and for one day at most
 */
final class PendingFiles
{
    private const MAX_AGE = 86400;
    private const NAME_SUFFIX = '.name';
    private const CLAIMED_SUFFIX = '.claimed';

    /**
     * Stores a file and returns its token. A user has only one file, the previous one is removed.
     */
    public function store(int $userUid, string $fileName, UploadedFileInterface $file): string
    {
        $this->removeOldFiles();
        $this->remove($userUid);
        $token = bin2hex(random_bytes(20));
        $path = $this->getPath($userUid, $token);
        $file->moveTo($path);
        GeneralUtility::writeFile($path . self::NAME_SUFFIX, $fileName);
        GeneralUtility::fixPermissions($path);

        return $token;
    }

    public function getPath(int $userUid, string $token): string
    {
        return $this->getFolder() . $userUid . '-' . $token;
    }

    /**
     * Reserves a file, so it can not be imported twice by a double click. The caller has to delete it.
     *
     * @return array{name:string, path:string}|null
     */
    public function claim(int $userUid, string $token): ?array
    {
        if (preg_match('/^[0-9a-f]{40}$/', $token) !== 1) {
            return null;
        }
        $path = $this->getPath($userUid, $token);
        if (!@rename($path, $path . self::CLAIMED_SUFFIX)) {
            return null;
        }
        $name = (string)@file_get_contents($path . self::NAME_SUFFIX);
        @unlink($path . self::NAME_SUFFIX);

        return ['name' => $name, 'path' => $path . self::CLAIMED_SUFFIX];
    }

    /**
     * Removes the file of a user, unless it is being imported right now.
     */
    public function remove(int $userUid): void
    {
        foreach (glob($this->getFolder() . $userUid . '-*') ?: [] as $path) {
            if (!str_ends_with($path, self::CLAIMED_SUFFIX)) {
                @unlink($path);
            }
        }
    }

    public function createTemporaryPath(string $suffix = ''): string
    {
        $this->removeOldFiles();

        return $this->getFolder() . 'temp-' . bin2hex(random_bytes(20)) . $suffix;
    }

    private function removeOldFiles(): void
    {
        foreach (glob($this->getFolder() . '*') ?: [] as $path) {
            if ((int)@filemtime($path) < time() - self::MAX_AGE) {
                @unlink($path);
            }
        }
    }

    private function getFolder(): string
    {
        $folder = Environment::getVarPath() . '/gy_gedcom/';
        if (!is_dir($folder)) {
            GeneralUtility::mkdir_deep($folder);
        }

        return $folder;
    }
}
