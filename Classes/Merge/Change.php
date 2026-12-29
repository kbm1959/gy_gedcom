<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

use KBM\GyGedcom\Import\RecordDraft;

/**
 * Value of the file that is not in the family tree
 */
final class Change
{
    private const MAX_LENGTH = 300;

    public readonly string $treeValue;
    public readonly string $fileValue;
    /** Changes if one of the values changes */
    public readonly string $hash;
    /** Whether the merge uses the value of the file */
    public bool $isTaken;

    /**
     * @param string $key Unique for this person of the file
     * @param string $field Name of the field, also the key of the label "merge.field.<key>"
     * @param string $detail For example the name of the partner of a marriage
     * @param string $table "person", "marriage", "event", "furthername" or "source"
     * @param int $uid Record of the family tree that is changed. For a new event or further name, table and uid are its person or marriage
     * @param RecordDraft|null $draft Record of the file the value comes from
     * @param array{media:string, field:string, title:string|null, description:string|null, alternative:string|null, crop:string, entry:string}|null $photo Photo of the import plan with its path in the uploaded file
     * @param list<string> $items Keys of the draft that are added to the field, if it can contain several records
     */
    public function __construct(
        public readonly string $key,
        public readonly string $field,
        public readonly ChangeKind $kind,
        string $treeValue,
        string $fileValue,
        public readonly string $detail = '',
        public readonly string $table = 'person',
        public readonly int $uid = 0,
        public readonly ?RecordDraft $draft = null,
        public readonly array $items = [],
        public readonly string $text = '',
        public readonly ?array $photo = null
    ) {
        $this->treeValue = $this->shorten($treeValue);
        $this->fileValue = $this->shorten($fileValue);
        $this->hash = md5(implode("\0", [$key, $kind->value, $treeValue, $fileValue, (string)$uid]));
        $this->isTaken = $this->isDefault();
    }

    /**
     * Returns whether the value is used without a decision of the user. The family tree takes precedence.
     */
    public function isDefault(): bool
    {
        return $this->kind !== ChangeKind::Difference;
    }

    private function shorten(string $text): string
    {
        return mb_strlen($text) > self::MAX_LENGTH ? mb_substr($text, 0, self::MAX_LENGTH) . '…' : $text;
    }
}
