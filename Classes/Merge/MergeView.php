<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

/**
 * One page of the list of people
 *
 * @phpstan-import-type Description from PersonDescriber
 */
final class MergeView
{
    public const UNCERTAIN = 'uncertain';
    public const CERTAIN = 'certain';
    public const NEW = 'new';
    public const SKIPPED = 'skipped';

    /**
     * @param array<string, int> $counts Number of people by view
     * @param list<array{person:Description, choice:string, isRefused:bool, match:PersonMatch|null, other:Description|null,
     *     options:list<Description>, candidates:list<array{match:PersonMatch, other:Description}>, changes:list<Change>, shown:string}> $rows
     */
    public function __construct(
        public readonly string $name,
        public readonly array $counts,
        public readonly array $rows,
        public readonly int $page,
        public readonly int $pageCount
    ) {
    }
}
