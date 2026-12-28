<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Keeps uploaded files between the check and the import, outside of the web root and for one day at most
 */
final class PendingFiles
{
    private const MAX_AGE = 86400;

    /**
     * Stores a file and returns its token. A user has only one file, the previous one is removed.
     */
    public function store(int $userUid, string $fileName, string $content): string
    {
        $this->remove($userUid);
        $token = bin2hex(random_bytes(20));
        $path = $this->getFolder() . $userUid . '-' . $token;
        if (file_put_contents($path, json_encode(['name' => $fileName, 'content' => base64_encode($content)], JSON_THROW_ON_ERROR)) === false) {
            throw new \RuntimeException('The uploaded file could not be stored.', 1798400003);
        }
        GeneralUtility::fixPermissions($path);

        return $token;
    }

    /**
     * Returns a file and removes it, so the same file can not be imported twice by a double click.
     *
     * @return array{name:string, content:string}|null
     */
    public function claim(int $userUid, string $token): ?array
    {
        if (preg_match('/^[0-9a-f]{40}$/', $token) !== 1) {
            return null;
        }
        $path = $this->getFolder() . $userUid . '-' . $token;
        $claimedPath = $path . '.claimed';
        if (!@rename($path, $claimedPath)) {
            return null;
        }
        $data = json_decode((string)file_get_contents($claimedPath), true);
        unlink($claimedPath);

        return is_array($data) ? ['name' => (string)$data['name'], 'content' => (string)base64_decode((string)$data['content'])] : null;
    }

    private function remove(int $userUid): void
    {
        foreach (glob($this->getFolder() . '*') ?: [] as $path) {
            if (str_starts_with(basename($path), $userUid . '-') || filemtime($path) < time() - self::MAX_AGE) {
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
