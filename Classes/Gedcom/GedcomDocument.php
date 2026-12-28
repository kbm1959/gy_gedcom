<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Gedcom;

/**
 * Content of a GEDCOM file
 */
final class GedcomDocument
{
    /** @var array<string, GedcomNode> */
    private array $recordsById = [];

    /**
     * @param list<GedcomNode> $records
     * @param list<Message> $messages
     */
    public function __construct(
        public readonly array $records,
        public readonly string $encoding,
        public readonly int $lineCount,
        public readonly array $messages
    ) {
        foreach ($records as $record) {
            if ($record->id !== '') {
                // The first record wins, the parser reports identifiers that are used twice.
                $this->recordsById[$record->id] ??= $record;
            }
        }
    }

    public function getHeader(): GedcomNode
    {
        return $this->records[0];
    }

    public function getVersion(): string
    {
        return $this->getHeader()->getValue('GEDC', 'VERS');
    }

    /**
     * Returns the name of the program that wrote the file.
     */
    public function getSourceProgram(): string
    {
        $name = $this->getHeader()->getValue('SOUR', 'NAME') ?: $this->getHeader()->getValue('SOUR');

        return trim($name . ' ' . $this->getHeader()->getValue('SOUR', 'VERS'));
    }

    public function find(string $id, string $tag): ?GedcomNode
    {
        $record = $this->recordsById[$id] ?? null;

        return $record?->tag === $tag ? $record : null;
    }

    /**
     * @return list<GedcomNode>
     */
    public function getRecords(string $tag): array
    {
        return array_values(array_filter($this->records, static fn (GedcomNode $record): bool => $record->tag === $tag));
    }
}
