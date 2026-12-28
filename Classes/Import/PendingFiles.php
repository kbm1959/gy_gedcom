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
    private const STATE_SUFFIX = '.state-';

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
     * Returns the path of a file that stays available.
     *
     * @return array{name:string, path:string}|null
     */
    public function find(int $userUid, string $token): ?array
    {
        $path = $this->getPath($userUid, $token);
        if (!$this->isToken($token) || !is_file($path)) {
            return null;
        }

        return ['name' => (string)@file_get_contents($path . self::NAME_SUFFIX), 'path' => $path];
    }

    private function isToken(string $token): bool
    {
        return preg_match('/^[0-9a-f]{40}$/', $token) === 1;
    }

    /**
     * Reserves a file, so it can not be imported twice by a double click. The caller has to delete it.
     *
     * @return array{name:string, path:string}|null
     */
    public function claim(int $userUid, string $token): ?array
    {
        if (!$this->isToken($token)) {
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
     * Makes a reserved file available again.
     *
     * @param array{name:string, path:string} $file Result of {@see self::claim()}
     */
    public function release(array $file): void
    {
        $path = substr($file['path'], 0, -strlen(self::CLAIMED_SUFFIX));
        if (@rename($file['path'], $path)) {
            GeneralUtility::writeFile($path . self::NAME_SUFFIX, $file['name']);
        }
    }

    /**
     * Returns data that was saved for a file, for example the decisions of the user.
     */
    public function readState(int $userUid, string $token, string $name): string
    {
        return $this->isToken($token) ? (string)@file_get_contents($this->getPath($userUid, $token) . self::STATE_SUFFIX . $name) : '';
    }

    /**
     * Saves data for a file. The file is kept for another day.
     *
     * @return bool False if the file does not exist any more, for example because the user selected another one
     */
    public function writeState(int $userUid, string $token, string $name, string $data): bool
    {
        $path = $this->getPath($userUid, $token);
        if (!$this->isToken($token) || !is_file($path)) {
            return false;
        }
        if (!GeneralUtility::writeFile($path . self::STATE_SUFFIX . $name, $data)) {
            throw new \RuntimeException('The decisions could not be saved.', 1798560004);
        }
        foreach (glob($path . '*') ?: [] as $file) {
            @touch($file);
        }

        return true;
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
