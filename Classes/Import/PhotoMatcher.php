<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use KBM\GyGedcom\Gedcom\Message;

/**
 * Finds the photos of an import plan in the uploaded file and removes the ones that can not be imported
 */
final class PhotoMatcher
{
    /** Number of files genealogy allows in its fields */
    private const MAX_FILES = ['image' => 25, 'media' => 1, 'media_poster' => 1];

    /**
     * @param list<string> $imageTypes Allowed file extensions of photos
     * @param list<string> $mediaTypes Allowed file extensions of the field "media"
     */
    public function match(ImportPlan $plan, ImportFile $file, array $imageTypes, array $mediaTypes): void
    {
        if (!$file->isArchive()) {
            foreach ($plan->media as $media) {
                $plan->messages[] = new Message('mediaNotInFile', $media['line'], $media['path']);
            }
            $plan->photos = [];
            return;
        }

        $extensions = $used = [];
        foreach ($plan->media as $key => $media) {
            $path = $file->find($media['path']);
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
        foreach (array_diff($file->getPaths(), array_map(strval(...), array_keys($used))) as $path) {
            $plan->messages[] = new Message('unusedFile', 0, $path);
        }

        foreach ($plan->photos as $person => $photos) {
            $numbers = array_fill_keys(array_keys(self::MAX_FILES), 0);
            $accepted = [];
            foreach ($photos as $photo) {
                $extension = $extensions[$photo['media']] ?? null;
                if ($extension === null) {
                    continue;
                }
                $isImage = in_array($extension, $imageTypes, true);
                if ($photo['field'] === 'media' ? !in_array($extension, $mediaTypes, true) : !$isImage) {
                    $photo['field'] = $isImage ? 'image' : 'media';
                }
                if ($numbers[$photo['field']] >= self::MAX_FILES[$photo['field']]) {
                    $media = $plan->media[$photo['media']];
                    $plan->messages[] = new Message('tooManyFiles', $media['line'], $media['path']);
                    continue;
                }
                $numbers[$photo['field']]++;
                $accepted[] = $photo;
            }
            $plan->photos[$person] = $accepted;
        }
        $plan->photos = array_filter($plan->photos);
    }
}
