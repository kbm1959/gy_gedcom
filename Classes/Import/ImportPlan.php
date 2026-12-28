<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use KBM\GyGedcom\Gedcom\Message;

/**
 * Everything the import of a GEDCOM file will create. Tables are used without the prefix "tx_genealogy_domain_model_".
 */
final class ImportPlan
{
    /** @var array<string, array<int|string, true>> Names, titles and other short texts by table */
    public array $names = [];
    /** @var array<string, RecordDraft> */
    public array $places = [];
    /** @var array<int|string, RecordDraft> */
    public array $sources = [];
    /** @var array<int|string, RecordDraft> By identifier in the file */
    public array $people = [];
    /** @var list<RecordDraft> */
    public array $marriages = [];
    /** @var list<RecordDraft> */
    public array $relations = [];
    /** @var list<Message> */
    public array $messages = [];
    /** @var array<string, array{path:string, tag:string, isRepeated:bool, count:int, line:int, example:string}> Data that is added to comments */
    public array $withoutField = [];
    public int $mediaCount = 0;
}
