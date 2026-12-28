<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tree;

use KBM\Genealogy\Editing\PhotoDate;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Reads the photos and other files of people
 *
 * @phpstan-type Photo array{file:int, field:string, title:string|null, description:string|null, alternative:string|null, crop:string}
 * @phpstan-type PhotoFile array{name:string, extension:string, size:int, sha1:string, isAvailable:bool, title:string, description:string,
 *     alternative:string, date:string}
 */
final class PhotoLoader
{
    private const TABLE = FamilyTreeFinder::TABLE_PREFIX . 'person';
    public const FIELDS = ['image', 'media', 'media_poster'];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly ResourceFactory $resourceFactory
    ) {
    }

    /**
     * Also returns the photos of hidden people, because their photos may show other people, too.
     *
     * @param non-empty-list<int> $folders
     * @param bool $withHidden Whether photos are included that are hidden at the person
     * @return array{photos:array<int, list<Photo>>, files:array<int, PhotoFile>} Photos by person and files by uid
     */
    public function load(array $folders, bool $withHidden = false): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_file_reference');
        $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $equals = $queryBuilder->expr()->eq(...);
        $queryBuilder
            ->select('r.uid_foreign', 'r.uid_local', 'r.fieldname', 'r.title', 'r.description', 'r.alternative', 'r.crop')
            ->from('sys_file_reference', 'r')
            ->join('r', self::TABLE, 'p', 'p.uid = r.uid_foreign')
            ->where(
                $equals('r.tablenames', $queryBuilder->createNamedParameter(self::TABLE)),
                $queryBuilder->expr()->in('r.fieldname', $queryBuilder->createNamedParameter(self::FIELDS, Connection::PARAM_STR_ARRAY)),
                $queryBuilder->expr()->in('r.sys_language_uid', [0, -1]),
                $queryBuilder->expr()->in('p.pid', $queryBuilder->createNamedParameter($folders, Connection::PARAM_INT_ARRAY))
            )
            ->orderBy('r.uid_foreign')
            ->addOrderBy('r.fieldname')
            ->addOrderBy('r.sorting_foreign')
            ->addOrderBy('r.uid');
        if (!$withHidden) {
            $queryBuilder->andWhere($equals('r.hidden', 0));
        }
        $rows = $queryBuilder->executeQuery();

        $photos = $files = [];
        while ($row = $rows->fetchAssociative()) {
            $file = (int)$row['uid_local'];
            $files[$file] ??= $this->loadFile($file);
            $photos[(int)$row['uid_foreign']][] = [
                'file' => $file,
                'field' => (string)$row['fieldname'],
                'title' => $row['title'],
                'description' => $row['description'],
                'alternative' => $row['alternative'],
                'crop' => (string)$row['crop'],
            ];
        }

        return ['photos' => $photos, 'files' => $files];
    }

    /**
     * @return PhotoFile
     */
    private function loadFile(int $uid): array
    {
        $file = ['name' => '', 'extension' => '', 'size' => 0, 'sha1' => '', 'isAvailable' => false, 'title' => '', 'description' => '', 'alternative' => '', 'date' => ''];
        try {
            $object = $this->resourceFactory->getFileObject($uid);
            $metaData = $object->getMetaData()->get();
            $file['name'] = $object->getName();
            $file['extension'] = strtolower($object->getExtension());
            $file['size'] = (int)$object->getSize();
            $file['sha1'] = (string)$object->getProperty('sha1');
            // Users may only take along what they can also see in the file list.
            $file['isAvailable'] = $object->exists() && $object->checkActionPermission('read');
        } catch (\Exception) {
            return $file;
        }
        foreach (['title' => 'title', 'description' => 'description', 'alternative' => 'alternative', 'date' => PhotoDate::FIELD] as $key => $field) {
            $file[$key] = trim((string)($metaData[$field] ?? ''));
        }

        return $file;
    }
}
