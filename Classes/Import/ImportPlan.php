<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use KBM\GyGedcom\Gedcom\Message;

/**
 * Everything the import of a GEDCOM file will create. Tables are used without the prefix "tx_genealogy_domain_model_".
 */
final class ImportPlan
{
    /** Whether the file was written by this extension */
    public bool $isOwnFile = false;
    /** @var array<int|string, list<array{tree:string, uid:int}>> Reference numbers from an export of this extension, see TreeKey */
    public array $references = [];
    /** @var array<string, array<int|string, true>> Names, titles and other short texts by table */
    public array $names = [];
    /** @var array<string, array<int|string, array{long?:string, short?:string, comment?:string, isNobility?:bool, source?:string}>> Other fields of these names, if the file contains them. "source" is the key of a source. */
    public array $nameDetails = [];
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
    /** @var list<array{table:'person'|'marriage', uid:int, sorting:int, draft:RecordDraft}> New events of people and marriages that already exist, only used by a merge */
    public array $events = [];
    /** @var list<array{uid:int, sorting:int, draft:RecordDraft}> New further names of people who already exist, only used by a merge */
    public array $furtherNames = [];
    /** @var list<array{table:string, uid:int, owner:array{string, int}, draft:RecordDraft, source:int}> New source details of records that already exist, only used by a merge. "owner" is the person or marriage. "source" is 0 if the source comes from the file. */
    public array $sourceDetails = [];
    /** @var list<Message> */
    public array $messages = [];
    /** @var array<string, array{path:string, tag:string, isRepeated:bool, count:int, line:int, example:string}> Data that is added to comments */
    public array $withoutField = [];
    /**
     * Photos and other files by key. "entry" is their path in the uploaded ZIP file, the date is written like "ca. 1985".
     *
     * @var array<string, array{path:string, entry:string, line:int, title:string, description:string, alternative:string, date:string}>
     */
    public array $media = [];
    /**
     * Files of the people in their order. A text is null if the file has the same text for everybody. A poster follows its
     * media file, "posterOf" is the key of this file.
     *
     * @var array<int|string, list<array{media:string, posterOf?:string, field:string, title:string|null, description:string|null, alternative:string|null, crop:string}>>
     */
    public array $photos = [];
}
