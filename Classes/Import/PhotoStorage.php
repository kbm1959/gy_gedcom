<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use KBM\Genealogy\Editing\PhotoDate;
use KBM\GyGedcom\Gedcom\Message;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\Enum\DuplicationBehavior;
use TYPO3\CMS\Core\Resource\Exception as ResourceException;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Validation\ResultException;

/**
 * Saves imported photos in a folder of the file list, and deletes them again
 *
 * TYPO3 checks the file permissions and file mounts of the backend user in all these steps.
 */
final class PhotoStorage
{
    private const DEFAULT_FOLDER = '1:/genealogy/images/';
    private const MAX_SUGGESTIONS = 200;
    /** Size of the database field for the title */
    private const MAX_TITLE_BYTES = 255;

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly StorageRepository $storageRepository,
        private readonly ResourceFactory $resourceFactory,
        private readonly PendingFiles $pendingFiles,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Returns the folder genealogy uses for uploaded photos and media files.
     *
     * @param int $page Folder of a family tree, 0 for the general configuration
     */
    public function getDefaultFolder(int $page): string
    {
        $folder = trim((string)(BackendUtility::getPagesTSconfig($page)['tx_genealogy.']['mediaFolder'] ?? ''));

        return $folder === '' ? self::DEFAULT_FOLDER : $folder;
    }

    /**
     * @return list<string> Existing folders the user can select, for example "1:/genealogy/images/"
     */
    public function findFolders(): array
    {
        $folders = [];
        foreach ($this->storageRepository->findAll() as $storage) {
            if (!$storage->isOnline() || !$storage->isWritable()) {
                continue;
            }
            try {
                $roots = $storage->getEvaluatePermissions() ? array_column($storage->getFileMounts(), 'folder') : [$storage->getRootLevelFolder()];
                foreach ($roots as $root) {
                    $folders[] = $root->getCombinedIdentifier();
                    foreach ($storage->getFoldersInFolder($root, 0, self::MAX_SUGGESTIONS, true, true) as $folder) {
                        $folders[] = $folder->getCombinedIdentifier();
                    }
                }
            } catch (ResourceException) {
                continue;
            }
        }

        return array_slice(array_values(array_unique($folders)), 0, self::MAX_SUGGESTIONS);
    }

    /**
     * Returns the folder and creates it if necessary.
     *
     * @return array{folder:Folder, newFolders:list<string>}|null With the created folders, the deepest first. Null if the folder is not possible or the user may not write there
     */
    public function openFolder(string $identifier): ?array
    {
        if (preg_match('#^(\d+):(/.*)$#', trim($identifier), $matches) !== 1 || preg_match('#(^|/)\.\.?(/|$)#', $matches[2]) === 1) {
            return null;
        }
        $storage = $this->storageRepository->findByUid((int)$matches[1]);
        if ($storage === null || !$storage->isOnline() || !$storage->isWritable()) {
            return null;
        }
        $path = rtrim($matches[2], '/') . '/';
        try {
            $newFolders = [];
            $folder = $this->createFolder($storage, $path, $newFolders);
            if ($storage->isWithinProcessingFolder($folder->getIdentifier()) || !$folder->checkActionPermission('add')) {
                $this->delete([], $newFolders);

                return null;
            }

            return ['folder' => $folder, 'newFolders' => $newFolders];
        } catch (ResourceException | \InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Copies all photos of the plan to the folder. Existing files are never replaced.
     *
     * @param array<string, int> $files Filled with the uids of the new files by key of the plan, also if an error occurs
     * @param array<string, int> $existing Files that are not copied, because they are already in the file list
     * @return list<Message> Files that could not be saved
     */
    public function store(ImportPlan $plan, ImportFile $importFile, Folder $folder, array &$files, array $existing = []): array
    {
        $keys = [];
        foreach ($plan->photos as $photos) {
            $keys += array_fill_keys(array_column($photos, 'media'), true);
        }
        $messages = [];
        foreach (array_map(strval(...), array_keys(array_diff_key($keys, $existing))) as $key) {
            $media = $plan->media[$key];
            $extension = strtolower(pathinfo($media['entry'], PATHINFO_EXTENSION));
            $path = $this->pendingFiles->createTemporaryPath('.' . $extension);
            try {
                if (!$importFile->extract($media['entry'], $path) || !$this->isValid($path, $extension)) {
                    $messages[] = new Message('damagedFile', $media['line'], $media['path']);
                    continue;
                }
                GeneralUtility::fixPermissions($path);
                $name = basename(str_replace('\\', '/', $media['path']));
                if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== $extension) {
                    $name = basename($media['entry']);
                }
                $file = $folder->getStorage()->addFile($path, $folder, $name, DuplicationBehavior::RENAME);
                if (!$file instanceof File) {
                    throw new \RuntimeException('The file was not saved.', 1798400009);
                }
                $files[$key] = $file->getUid();
                $this->saveDescription($file, $media, $plan->isOwnFile);
            } catch (ResourceException | ResultException $exception) {
                // For example, TYPO3 does not accept files whose content does not belong to their extension.
                $this->logger->warning('Photo of a GEDCOM import not saved', ['file' => $media['path'], 'exception' => $exception]);
                $messages[] = new Message('damagedFile', $media['line'], $media['path']);
            } finally {
                @unlink($path);
            }
        }

        return $messages;
    }

    /**
     * Deletes files that are not used anywhere.
     *
     * @param list<int> $uids
     * @param list<string> $folders Folders to delete, too, if they are empty then. The deepest comes first.
     */
    public function delete(array $uids, array $folders = []): void
    {
        foreach ($uids as $uid) {
            try {
                if ($this->isUsed($uid)) {
                    continue;
                }
                $file = $this->resourceFactory->getFileObject($uid);
                $file->getStorage()->deleteFile($file);
            } catch (\Exception $exception) {
                $this->logger->warning('Photo of a GEDCOM import not deleted', ['file' => $uid, 'exception' => $exception]);
            }
        }
        foreach ($folders as $folder) {
            try {
                $object = $this->resourceFactory->getFolderObjectFromCombinedIdentifier($folder);
                if ($object->getFileCount() === 0 && $object->getSubfolders() === []) {
                    $object->delete(false);
                }
            } catch (\Exception $exception) {
                $this->logger->warning('Folder of a GEDCOM import not deleted', ['folder' => $folder, 'exception' => $exception]);
            }
        }
    }

    /**
     * Creates missing folders one by one, because users may have rights only for a folder further down.
     *
     * @param list<string> $newFolders
     */
    private function createFolder(ResourceStorage $storage, string $path, array &$newFolders): Folder
    {
        if ($storage->hasFolder($path)) {
            return $storage->getFolder($path);
        }
        $parent = $this->createFolder($storage, rtrim(dirname($path), '/') . '/', $newFolders);
        // TYPO3 replaces characters like spaces, so the folder may exist already.
        $name = $storage->sanitizeFileName(basename($path), $parent);
        if ($parent->hasFolder($name)) {
            return $parent->getSubfolder($name);
        }
        $folder = $storage->createFolder($name, $parent);
        array_unshift($newFolders, $folder->getCombinedIdentifier());

        return $folder;
    }

    private function isUsed(int $uid): bool
    {
        if ($this->connectionPool->getConnectionForTable('sys_file_reference')->count('uid', 'sys_file_reference', ['uid_local' => $uid, 'deleted' => 0]) > 0) {
            return true;
        }
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_refindex');

        // Links in texts are only in this index.
        return (int)$queryBuilder
            ->count('*')
            ->from('sys_refindex')
            ->where(
                $queryBuilder->expr()->eq('ref_table', $queryBuilder->createNamedParameter('sys_file')),
                $queryBuilder->expr()->eq('ref_uid', $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT)),
                $queryBuilder->expr()->notIn('tablename', $queryBuilder->createNamedParameter(['sys_file_reference', 'sys_file_metadata'], Connection::PARAM_STR_ARRAY))
            )
            ->executeQuery()
            ->fetchOne() > 0;
    }

    /**
     * Checks the content of the usual types, the extension alone says nothing.
     */
    public function isValid(string $path, string $extension): bool
    {
        return match ($extension) {
            'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tif', 'tiff' => @getimagesize($path) !== false,
            'pdf' => str_contains((string)file_get_contents($path, false, null, 0, 1024), '%PDF-'),
            default => (int)filesize($path) > 0,
        };
    }

    /**
     * @param array{title:string, description:string, alternative:string, date:string, ...} $media
     */
    private function saveDescription(File $file, array $media, bool $isOwnFile): void
    {
        $title = mb_strcut($media['title'], 0, self::MAX_TITLE_BYTES, 'UTF-8');
        $values = [
            'title' => $title,
            'description' => $title === $media['title'] ? $media['description'] : trim($media['title'] . "\n" . $media['description']),
            'alternative' => $media['alternative'],
        ];
        // Without a date, TYPO3 may already have found one in the photo. It stays, unless the date was empty in genealogy, too.
        $date = PhotoDate::normalize($media['date']);
        if ($date !== null && ($date !== '' || $isOwnFile)) {
            $values[PhotoDate::FIELD] = $date;
        } elseif ($date === null) {
            $values['description'] = trim($values['description'] . ' (' . $media['date'] . ')');
        }
        $file->getMetaData()->add($values)->save();
    }
}
