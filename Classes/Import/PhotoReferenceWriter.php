<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use KBM\GyGedcom\Tree\FamilyTreeFinder;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Imaging\ImageManipulation\CropVariantCollection;

/**
 * Connects people with their photos
 *
 * @phpstan-type PlannedPhoto array{media:string, field:string, title:string|null, description:string|null, alternative:string|null, crop:string}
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
        $references = [];
        foreach ($photos as $photo) {
            $connection->insert('sys_file_reference', [
                'pid' => $folder,
                'crdate' => $GLOBALS['EXEC_TIME'],
                'tstamp' => $GLOBALS['EXEC_TIME'],
                'uid_local' => $files[$photo['media']],
                'uid_foreign' => $person,
                'tablenames' => FamilyTreeFinder::TABLE_PREFIX . 'person',
                'fieldname' => $photo['field'],
                'sorting_foreign' => $positions[$photo['field']] = ($positions[$photo['field']] ?? 0) + 1,
                'title' => $photo['title'],
                'description' => $photo['description'],
                'alternative' => $photo['alternative'],
                'crop' => $this->cleanCrop($photo['crop']),
                'link' => '',
            ]);
            $references[(int)$connection->lastInsertId()] = $photo['field'];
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
