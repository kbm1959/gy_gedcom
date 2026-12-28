<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use Psr\Http\Message\UploadedFileInterface;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Keeps uploaded files between the check and the import, outside of the web root and for one day at most. A merge can be
 * paused, so its file is kept for a month.
 */
final class PendingFiles
{
    private const MAX_AGE = 86400;
    public const MAX_DAYS_KEPT = 30;
    private const NAME_SUFFIX = '.name';
    private const CLAIMED_SUFFIX = '.claimed';
    private const STATE_SUFFIX = '.state-';
    /** This file marks a merge the user may continue later, and contains the folder of the family tree */
    private const KEPT_SUFFIX = self::STATE_SUFFIX . 'kept';

    /**
     * Stores a file and returns its token. The previous file of the user is removed, unless it belongs to a paused merge.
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
     * Removes the files of a user, except for paused merges and a file that is being imported right now.
     */
    public function remove(int $userUid): void
    {
        foreach (glob($this->getFolder() . $userUid . '-*') ?: [] as $path) {
            if (!str_ends_with($path, self::CLAIMED_SUFFIX) && !$this->isKept($path)) {
                @unlink($path);
            }
        }
    }

    /**
     * Removes one file with everything that was saved for it.
     */
    public function removeFile(int $userUid, string $token): void
    {
        foreach ($this->isToken($token) ? glob($this->getPath($userUid, $token) . '*') ?: [] : [] as $path) {
            @unlink($path);
        }
    }

    /**
     * Marks the file of a merge, so it is not removed with the next upload.
     *
     * @param int $folder Main folder of the family tree
     */
    public function keep(int $userUid, string $token, int $folder): bool
    {
        return $this->writeState($userUid, $token, 'kept', (string)$folder);
    }

    /**
     * @return list<array{upload:string, name:string, folder:int, changed:int}> Paused merges, the last one first
     */
    public function findKept(int $userUid): array
    {
        $files = [];
        foreach (glob($this->getFolder() . $userUid . '-*' . self::KEPT_SUFFIX) ?: [] as $marker) {
            $path = substr($marker, 0, -strlen(self::KEPT_SUFFIX));
            $token = substr(basename($path), strlen($userUid . '-'));
            $file = $this->find($userUid, $token);
            $changed = (int)@filemtime($marker);
            if ($file !== null && $changed >= time() - self::MAX_DAYS_KEPT * 86400) {
                $files[] = ['upload' => $token, 'name' => $file['name'], 'folder' => (int)@file_get_contents($marker), 'changed' => $changed];
            }
        }
        usort($files, static fn (array $a, array $b): int => $b['changed'] <=> $a['changed']);

        return $files;
    }

    /**
     * @param string $path File of the user or one of the files that belong to it
     */
    private function isKept(string $path): bool
    {
        return preg_match('/^\d+-[0-9a-f]{40}/', basename($path), $matches) === 1 && is_file(dirname($path) . '/' . $matches[0] . self::KEPT_SUFFIX);
    }

    public function createTemporaryPath(string $suffix = ''): string
    {
        $this->removeOldFiles();

        return $this->getFolder() . 'temp-' . bin2hex(random_bytes(20)) . $suffix;
    }

    private function removeOldFiles(): void
    {
        foreach (glob($this->getFolder() . '*') ?: [] as $path) {
            if ((int)@filemtime($path) < time() - ($this->isKept($path) ? self::MAX_DAYS_KEPT * 86400 : self::MAX_AGE)) {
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
