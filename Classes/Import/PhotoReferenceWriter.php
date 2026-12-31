<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use KBM\Genealogy\Service\MediaListService;
use KBM\GyGedcom\Tree\FamilyTreeFinder;
use KBM\GyGedcom\Tree\PhotoLoader;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Imaging\ImageManipulation\CropVariantCollection;

/**
 * Connects people with their photos
 *
 * "owner" is the uid of the existing reference to the media file of a poster. Without it, the media file is in the same list.
 *
 * @phpstan-type PlannedPhoto array{media:string, posterOf?:string, owner?:int, field:string, title:string|null, description:string|null, alternative:string|null, crop:string}
 */
final class PhotoReferenceWriter
{
    /**
     * @param list<PlannedPhoto> $photos
     * @param array<string, int> $files Uids of the files by key of the import plan
     * @param array<string, int> $positions Last position of the photos the person already has, by field
     * @return array<int, string> Fields by uid of the new references
     */
    public function write(Connection $connection, int $person, int $folder, array $photos, array $files, array $positions = []): array
    {
        $references = $media = [];
        foreach ($photos as $photo) {
            $isPoster = $photo['field'] === PhotoLoader::POSTER;
            $owner = $isPoster ? ($photo['owner'] ?? 0) ?: $media[$photo['posterOf'] ?? ''] ?? 0 : $person;
            if ($owner === 0) {
                // The media file could not be saved.
                continue;
            }
            $connection->insert('sys_file_reference', [
                'pid' => $folder,
                'crdate' => $GLOBALS['EXEC_TIME'],
                'tstamp' => $GLOBALS['EXEC_TIME'],
                'uid_local' => $files[$photo['media']],
                'uid_foreign' => $owner,
                'tablenames' => $isPoster ? 'sys_file_reference' : FamilyTreeFinder::TABLE_PREFIX . 'person',
                'fieldname' => $isPoster ? MediaListService::POSTER_FIELD : $photo['field'],
                'sorting_foreign' => $isPoster ? 1 : $positions[$photo['field']] = ($positions[$photo['field']] ?? 0) + 1,
                'title' => $photo['title'],
                'description' => $photo['description'],
                'alternative' => $photo['alternative'],
                'crop' => $this->cleanCrop($photo['crop']),
                'link' => '',
            ]);
            $uid = (int)$connection->lastInsertId();
            $references[$uid] = $photo['field'];
            if ($photo['field'] === 'media') {
                $media[$photo['media']] = $uid;
            } elseif ($isPoster) {
                $connection->update('sys_file_reference', [MediaListService::POSTER_FIELD => 1], ['uid' => $owner]);
            }
        }

        return $references;
    }

    /**
     * Returns null if the text does not describe a part of a photo.
     */
    private function cleanCrop(string $crop): ?string
    {
        if ($crop === '') {
            return null;
        }
        try {
            $variants = CropVariantCollection::create($crop);

            return $variants->asArray() === [] ? null : (string)$variants;
        } catch (\Throwable) {
            return null;
        }
    }
}
