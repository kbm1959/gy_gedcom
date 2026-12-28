<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

/**
 * Uses identifiers that may be known from an earlier export or import
 *
 * The same identifier can also exist in a file that has nothing to do with it. Therefore, a list is only used if most of
 * its people have the same name on both sides.
 */
final class HintFinder
{
    private const MIN_SHARE = 0.9;

    public function __construct(private readonly NameComparer $nameComparer)
    {
    }

    /**
     * @param array<int|string, PersonProfile> $people
     * @param array<int, PersonProfile> $tree
     * @param list<array<int|string, int>> $lists Uids by identifier in the file, the most reliable list first
     */
    public function addHints(array $people, array $tree, array $lists): void
    {
        foreach ($lists as $list) {
            $list = array_filter($list, static fn (int $uid, int|string $id): bool => isset($people[$id], $tree[$uid]), ARRAY_FILTER_USE_BOTH);
            $sameCount = $count = 0;
            foreach ($list as $id => $uid) {
                $givenName = $this->nameComparer->compareGivenNames($people[$id]->givenNames, $tree[$uid]->givenNames);
                $surname = $this->nameComparer->compareSurnames($people[$id]->getSurnames(), $tree[$uid]->getSurnames());
                if ($givenName !== null && $surname !== null) {
                    $count++;
                    $sameCount += min($givenName, $surname) >= NameComparer::SAME ? 1 : 0;
                }
            }
            if ($count === 0 || $sameCount / $count < self::MIN_SHARE) {
                continue;
            }
            foreach ($list as $id => $uid) {
                if ($people[$id]->hint === 0) {
                    $people[$id]->hint = $uid;
                }
            }
        }
    }
}
