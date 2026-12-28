<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Check;

/**
 * Result of the check of a GEDCOM file, before anything is imported
 */
final class CheckResult
{
    /**
     * @param array<string, int> $counts Number of records, key of the label "count.<key>" as key
     * @param list<array{key:string, count:int, isError:bool, examples:list<array{line:int, detail:string}>}> $messages
     * @param list<array{path:string, tag:string, isRepeated:bool, count:int, line:int, example:string}> $withoutField Data for the comments
     * @param list<array{id:string, name:string, sex:string, birth:string, death:string, parents:string, partners:string}> $people
     */
    public function __construct(
        public readonly array $counts,
        public readonly array $messages,
        public readonly array $withoutField,
        public readonly array $people
    ) {
    }

    /**
     * Returns whether the file can be imported. People who are their own ancestor would make lists endless.
     */
    public function isImportable(): bool
    {
        return $this->counts['people'] > 0 && !in_array('ancestorLoop', array_column($this->messages, 'key'), true);
    }
}
