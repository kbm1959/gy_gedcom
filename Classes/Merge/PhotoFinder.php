<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

use KBM\GyGedcom\Import\ImportFile;
use KBM\GyGedcom\Import\ImportPlan;
use KBM\GyGedcom\Tree\FamilyTree;

/**
 * Finds photos of a file that already exist in the family tree, by their content
 */
final class PhotoFinder
{
    /**
     * @return array<string, int> Uids of the same files by key of the import plan
     */
    public function find(ImportPlan $plan, ImportFile $file, FamilyTree $tree): array
    {
        $existing = [];
        foreach ($tree->files as $uid => $treeFile) {
            // Files that do not exist any more can be replaced by the merge.
            if ($treeFile['isAvailable'] && $treeFile['sha1'] !== '') {
                $existing[$treeFile['size']][$treeFile['sha1']] ??= $uid;
            }
        }
        $found = [];
        foreach ($plan->photos as $photos) {
            foreach ($photos as ['media' => $key]) {
                $entry = $plan->media[$key]['entry'];
                // Reading a file takes time, so the size is compared first.
                $sameSize = $existing[$file->getSize($entry)] ?? [];
                $uid = $sameSize === [] ? null : $sameSize[$file->getHash($entry)] ?? null;
                if ($uid !== null) {
                    $found[$key] = $uid;
                }
            }
        }

        return $found;
    }
}
