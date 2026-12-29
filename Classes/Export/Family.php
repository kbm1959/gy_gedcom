<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Export;

/**
 * A couple or a single parent with their children. Genealogy has no such record, a person refers to both parents.
 */
final class Family
{
    /** @var array<int, array{kind:string, note:string, comments?:array<int, string>}> Kind is "birth", "foster" or "adopted", by uid of the child. The comments (by uid of the parent) are only set if kind and note do not tell them. */
    public array $children = [];

    /**
     * @param array<string, mixed>|null $marriage
     */
    public function __construct(
        public readonly string $id,
        public readonly int $husband,
        public readonly int $wife,
        public readonly ?array $marriage = null
    ) {
    }

    /**
     * @return list<int>
     */
    public function getParents(): array
    {
        return array_values(array_filter([$this->husband, $this->wife]));
    }
}
