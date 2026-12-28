<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Gedcom;

/**
 * One line of a GEDCOM file with all lines below it. Continued lines (CONC, CONT) are already part of the value.
 */
final class GedcomNode
{
    /** @var list<GedcomNode> */
    public array $children = [];

    /**
     * @param string $id Identifier of a record without "@", for example "I1"
     * @param string $pointer Identifier of the record this line refers to, without "@"
     */
    public function __construct(
        public readonly string $tag,
        public string $value = '',
        public readonly string $id = '',
        public readonly string $pointer = '',
        public readonly int $line = 0
    ) {
    }

    /**
     * Adds a line below this one and returns it.
     */
    public function add(string $tag, string $value = '', string $pointer = ''): self
    {
        return $this->children[] = new self($tag, $value, '', $pointer);
    }

    public function first(string $tag): ?self
    {
        foreach ($this->children as $child) {
            if ($child->tag === $tag) {
                return $child;
            }
        }

        return null;
    }

    /**
     * @return list<GedcomNode>
     */
    public function all(string ...$tags): array
    {
        return array_values(array_filter($this->children, static fn (self $child): bool => in_array($child->tag, $tags, true)));
    }

    /**
     * Returns the value of the first line with this path, for example getValue('BIRT', 'DATE').
     */
    public function getValue(string ...$path): string
    {
        $node = $this;
        foreach ($path as $tag) {
            $node = $node->first($tag);
            if ($node === null) {
                return '';
            }
        }

        return trim($node->value);
    }
}
