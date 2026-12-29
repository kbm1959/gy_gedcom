<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

/**
 * Record that will be created by the import
 */
final class RecordDraft
{
    /** @var array<string, int|string> Values by database field */
    public array $fields = [];

    /** @var array<string, array{table:string, keys:list<string>}> References to other drafts by database field */
    public array $references = [];

    /** @var array<string, int> Position in the list of partners by field of the person, if the file contains it */
    public array $positions = [];

    /** @var list<RecordDraft> Events of the person or marriage in their order */
    public array $events = [];

    /** @var list<RecordDraft> Further names of the person in their order */
    public array $furtherNames = [];

    /** @var list<RecordDraft> Source details in their order */
    public array $sourceDetails = [];

    public function refer(string $field, string $table, string $key): void
    {
        $this->references[$field] ??= ['table' => $table, 'keys' => []];
        if (!in_array($key, $this->references[$field]['keys'], true)) {
            $this->references[$field]['keys'][] = $key;
        }
    }

    public function getKey(string $field): string
    {
        return $this->references[$field]['keys'][0] ?? '';
    }

    public function addText(string $field, string $text, string $separator = "\n"): void
    {
        if ($text !== '') {
            $current = (string)($this->fields[$field] ?? '');
            $this->fields[$field] = $current === '' ? $text : $current . $separator . $text;
        }
    }

    /**
     * Returns the number of source details, including those of events and further names.
     */
    public function countSourceDetails(): int
    {
        $count = count($this->sourceDetails);
        foreach ([...$this->events, ...$this->furtherNames] as $record) {
            $count += count($record->sourceDetails);
        }

        return $count;
    }
}
