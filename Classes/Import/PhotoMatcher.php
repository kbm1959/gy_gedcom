<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use KBM\GyGedcom\Gedcom\Message;
use KBM\GyGedcom\Tree\PhotoLoader;

/**
 * Finds the photos of an import plan in the uploaded file and removes the ones that can not be imported
 */
final class PhotoMatcher
{
    /** Number of files genealogy allows in its fields */
    public const MAX_FILES = ['image' => 25, 'media' => 10];

    /**
     * @param list<string> $imageTypes Allowed file extensions of photos
     * @param list<string> $mediaTypes Allowed file extensions of the field "media"
     */
    public function match(ImportPlan $plan, ImportFile $importFile, array $imageTypes, array $mediaTypes): void
    {
        if (!$importFile->isArchive()) {
            foreach ($plan->media as $media) {
                $plan->messages[] = new Message('mediaNotInFile', $media['line'], $media['path']);
            }
            $plan->photos = [];
            return;
        }

        $extensions = $used = [];
        foreach ($plan->media as $key => $media) {
            $path = $importFile->find($media['path']);
            if ($path === null) {
                $plan->messages[] = new Message('missingFile', $media['line'], $media['path']);
                continue;
            }
            $used[$path] = true;
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (!in_array($extension, [...$imageTypes, ...$mediaTypes], true)) {
                $plan->messages[] = new Message('fileType', $media['line'], $media['path']);
                continue;
            }
            $plan->media[$key]['entry'] = $path;
            $extensions[$key] = $extension;
        }
        foreach (array_diff($importFile->getPaths(), array_map(strval(...), array_keys($used))) as $path) {
            $plan->messages[] = new Message('unusedFile', 0, $path);
        }

        foreach ($plan->photos as $person => $photos) {
            $numbers = array_fill_keys(array_keys(self::MAX_FILES), 0);
            $accepted = $media = [];
            foreach ($photos as $photo) {
                $extension = $extensions[$photo['media']] ?? null;
                if ($extension === null) {
                    continue;
                }
                $isImage = in_array($extension, $imageTypes, true);
                if ($isImage && isset($media[$photo['posterOf'] ?? ''])) {
                    $accepted[] = $photo;
                    continue;
                }
                // A poster without its media file is a photo.
                unset($photo['posterOf']);
                if ($photo['field'] === PhotoLoader::POSTER || ($photo['field'] === 'media' ? !in_array($extension, $mediaTypes, true) : !$isImage)) {
                    $isPoster = $photo['field'] === PhotoLoader::POSTER;
                    $photo['field'] = $isImage ? 'image' : 'media';
                    if ($isPoster && in_array([$photo['media'], $photo['field']], array_map(static fn (array $other): array => [$other['media'], $other['field']], $accepted), true)) {
                        continue;
                    }
                }
                if ($numbers[$photo['field']] >= self::MAX_FILES[$photo['field']]) {
                    $file = $plan->media[$photo['media']];
                    $plan->messages[] = new Message('tooManyFiles', $file['line'], $file['path']);
                    continue;
                }
                $numbers[$photo['field']]++;
                if ($photo['field'] === 'media') {
                    $media[$photo['media']] = true;
                }
                $accepted[] = $photo;
            }
            $plan->photos[$person] = $accepted;
        }
        $plan->photos = array_filter($plan->photos);
    }
}
