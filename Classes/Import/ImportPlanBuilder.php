<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use KBM\Genealogy\Domain\Address;
use KBM\Genealogy\Domain\SourceDetails;
use KBM\Genealogy\Service\EventTypeService;
use KBM\GyGedcom\Export\FamilyBuilder;
use KBM\GyGedcom\Export\GedcomExporter;
use KBM\GyGedcom\Gedcom\DateFormatter;
use KBM\GyGedcom\Gedcom\DateParser;
use KBM\GyGedcom\Gedcom\DatePrecision;
use KBM\GyGedcom\Gedcom\GedcomDate;
use KBM\GyGedcom\Gedcom\GedcomDocument;
use KBM\GyGedcom\Gedcom\GedcomNode;
use KBM\GyGedcom\Gedcom\Message;
use KBM\GyGedcom\Tree\EventTypes;
use KBM\GyGedcom\Tree\NameTypes;
use KBM\GyGedcom\Tree\PhotoLoader;
use KBM\GyGedcom\Tree\WeddingTypes;

/**
 * Converts a GEDCOM file to the records of the extension genealogy
 *
 * Every line that is stored in a field gets marked as used. What is left at the end is added to the comment together
 * with its GEDCOM field, so nothing gets lost unnoticed.
 */
final class ImportPlanBuilder
{
    /** Technical data without meaning for the family tree */
    private const IGNORED = ['CHAN', 'RIN', 'RFN', 'AFN', '_UID', 'SUBM', 'SUBN', 'ANCI', 'DESI', '_CREA', '_CREAT', '_NSTY'];
    /** Values that only repeat what the field is, by path */
    private const REDUNDANT = ['NAME.TYPE' => 'birth', 'MARR.TYPE' => 'marriage'];
    /** Events of the standard. If a family tree has no type with this tag, the event gets the type "other". */
    public const EVENT_TAGS = [
        EventTypes::PERSON => [
            'ADOP', 'BARM', 'BASM', 'BLES', 'CENS', 'CHRA', 'CONF', 'CREM', 'EMIG', 'FCOM', 'GRAD', 'IMMI', 'NATU', 'ORDN', 'PROB', 'RETI', 'WILL',
            ...GedcomExporter::FIELD_TAGS,
        ],
        EventTypes::COUPLE => ['ANUL', 'CENS', 'DIVF', 'ENGA', 'MARB', 'MARC', 'MARL', 'MARS'],
    ];
    private const MAX_NAME_LENGTH = 255;
    /** Zip code and coordinates of an address */
    private const MAX_ZIP_LENGTH = 20;
    /** Names some programs write for an unknown archive, the last one also the export of this extension */
    private const EMPTY_ARCHIVES = ['source repository', 'repository', 'unknown', 'no name'];
    /** Ancestry only repeats the name of the person here */
    private const EMPTY_QUOTE = '/^Record for [^\n]*$/D';
    private const MAX_EVENT_NAME_LENGTH = 100;
    private const MAX_NICKNAME_LENGTH = 100;
    private const MAX_EXAMPLE_LENGTH = 120;
    private const DATE_FIELDS = ['day' => 'day', 'month' => 'month', 'year' => 'year', 'day_two' => 'dayTwo', 'month_two' => 'monthTwo', 'year_two' => 'yearTwo'];

    private GedcomDocument $document;
    private CountryList $countries;
    private EventTypes $eventTypes;
    private NameTypes $nameTypes;
    private ImportPlan $plan;
    /** @var \Closure(string): string */
    private \Closure $getLabel;
    /** @var array<int, true> Lines stored in a field, by object id */
    private array $used = [];
    /** @var array<string, string> Keys of the places by identifier of their record */
    private array $placeKeys = [];
    /** @var array<string, list<array{person:RecordDraft, place:RecordDraft}>> Addresses by key of their place without zip code */
    private array $cities = [];
    /** @var array<int, true> Residences that are the address of the person, by id of the object */
    private array $currentAddresses = [];
    /** @var list<array{event:RecordDraft, address:RecordDraft}> Events with an address */
    private array $residences = [];
    /** Whether codes like "CA" at the end of a place stand for a state */
    private bool $withStateCodes = false;

    public function __construct(private readonly DateParser $dateParser, private readonly DateFormatter $dateFormatter)
    {
    }

    /**
     * @param \Closure(string): string $getLabel Returns the meaning of a tag, or an empty text
     * @param EventTypes $eventTypes Types of the events in the family tree the data is for
     * @param NameTypes $nameTypes The same for the further names
     */
    public function build(GedcomDocument $document, CountryList $countries, \Closure $getLabel, EventTypes $eventTypes, NameTypes $nameTypes): ImportPlan
    {
        $this->document = $document;
        $this->countries = $countries;
        $this->getLabel = $getLabel;
        $this->eventTypes = $eventTypes;
        $this->nameTypes = $nameTypes;
        $this->plan = new ImportPlan();
        $this->plan->isOwnFile = $document->getHeader()->getValue('SOUR') === GedcomExporter::PROGRAM;
        $this->used = $this->placeKeys = $this->cities = $this->currentAddresses = $this->residences = [];
        $this->withStateCodes = $countries->usesStateCodes($this->findEndsOfPlaces($document->records));

        foreach ($document->getRecords('SOUR') as $source) {
            if (!self::isOnlyText($source)) {
                $this->addSourceRecord($source);
            }
        }
        $marriedNames = [];
        foreach ($document->getRecords('INDI') as $person) {
            // Records with an identifier that was used before can not be referred to.
            if ($document->find($person->id, 'INDI') === $person) {
                $marriedNames[$person->id] = $this->addPerson($person);
            }
        }
        $this->addParents();
        foreach ($document->getRecords('FAM') as $family) {
            $this->addFamily($family, $marriedNames);
        }
        foreach ($document->getRecords('INDI') as $person) {
            $draft = $this->plan->people[$person->id] ?? null;
            if ($draft !== null && $document->find($person->id, 'INDI') === $person) {
                foreach ($marriedNames[$person->id] as $node) {
                    // No marriage was found for this name.
                    unset($this->used[spl_object_id($node)]);
                }
                $this->addEvents($draft, EventTypes::PERSON, $person);
                $this->addRest($draft, 'comment', $person);
                $this->addPhotos([$person->id], $person);
            }
        }
        foreach ($document->getRecords('FAM') as $family) {
            if ($document->find($family->id, 'FAM') === $family) {
                // Photos of a wedding belong to both partners.
                $this->addPhotos(array_values($this->findParents($family->id)), $family);
            }
        }
        foreach ($document->getRecords('SOUR') as $source) {
            foreach ($this->findMedia($source) as $node) {
                $this->plan->messages[] = new Message('mediaOfSource', $node->line, $this->toLine($source->getValue('TITL')));
            }
        }

        $this->addCities();
        $this->completeResidences();
        $this->addTerms();

        return $this->plan;
    }

    /**
     * Returns whether the record of a place contains the separate fields the export of this extension writes.
     */
    public static function isOwnPlace(GedcomNode $record): bool
    {
        return $record->tag === '_LOC' && $record->all('_CITY', '_REGION', '_COUNTRY') !== [];
    }

    /**
     * @param list<GedcomNode> $nodes
     * @return iterable<string> Last part of the name of each place without a separate country
     */
    private function findEndsOfPlaces(array $nodes): iterable
    {
        foreach ($nodes as $node) {
            if ($node->tag === 'PLAC' && $node->first('_COUNTRY') === null) {
                yield $this->splitLast(trim($this->toLine($node->value), ' ,'))[1];
            }
            yield from $this->findEndsOfPlaces($node->children);
        }
    }

    /**
     * Reads the long and short forms, the comments and the sources of names, titles, denominations and professions.
     */
    private function addTerms(): void
    {
        foreach ($this->document->getRecords('_TERM') as $record) {
            $table = array_search($record->getValue('TYPE'), GedcomExporter::TERMS, true);
            $text = $this->toLine($record->getValue('NAME'));
            if ($table !== false && $text !== '' && $record->getValue('_USE') === GedcomExporter::UNUSED) {
                $text = $this->shorten($text, self::MAX_NAME_LENGTH);
                $this->plan->names[$table][$text] = true;
                if ($record->getValue('_NOBILITY') === 'Y') {
                    $this->plan->nameDetails[$table][$text]['isNobility'] = true;
                }
            }
            if ($table !== false && isset($this->plan->names[$table][$text])) {
                $this->plan->nameDetails[$table][$text] = [
                    ...$this->plan->nameDetails[$table][$text] ?? [],
                    'long' => $this->shorten($this->toLine($record->getValue('_LONG')), self::MAX_NAME_LENGTH),
                    'short' => $this->shorten($this->toLine($record->getValue('_SHORT')), self::MAX_NAME_LENGTH),
                    'comment' => trim($record->getValue('NOTE')),
                ];
                $source = $record->first('SOUR');
                if ($source !== null && in_array($table, ['surnames', 'givennames'], true)) {
                    $this->plan->nameDetails[$table][$text]['source'] = $this->findSource($source);
                }
            }
        }
    }

    private function use(GedcomNode ...$nodes): void
    {
        foreach ($nodes as $node) {
            $this->used[spl_object_id($node)] = true;
        }
    }

    /**
     * Marks a line and all lines below it as used.
     */
    private function useAll(GedcomNode $node): void
    {
        $this->use($node);
        array_map($this->useAll(...), $node->children);
    }

    /**
     * Returns the value of the first line with this tag and marks it as used.
     */
    private function take(GedcomNode $parent, string $tag): string
    {
        $node = $parent->first($tag);
        if ($node === null || $node->pointer !== '') {
            return '';
        }
        $this->use($node);

        return trim($node->value);
    }

    private function addSourceRecord(GedcomNode $source): void
    {
        if ($source->id === '' || isset($this->plan->sources[$source->id])) {
            return;
        }
        $title = $this->take($source, 'TITL') ?: $this->take($source, 'ABBR') ?: '@' . $source->id . '@';
        $draft = $this->plan->sources[$source->id] = $this->createSource($title);
        if ($source->getValue('_USE') === 'text') {
            $this->take($source, '_USE');
        }
        $this->addSourceText($draft, 'author', $this->toLine($this->take($source, 'AUTH')));
        $draft->addText('publication', $this->take($source, 'PUBL'));
        $archive = $this->addArchive($draft, $source);
        $this->addNotes($draft, 's_comment', $source);
        $this->addSourceLink($draft, 's_comment', $source);
        $this->addRest($draft, 's_comment', $source);
        if ($archive !== null) {
            // The address of the archive
            $this->addRest($draft, 's_comment', $archive, ['REPO'], 'SOUR');
        }
    }

    /**
     * @param string $commentField Field with the text of the notes
     */
    private function addSourceLink(RecordDraft $draft, string $commentField, GedcomNode $node): void
    {
        $link = trim($node->getValue('_LINK'));
        if (preg_match('#^https?://\S+$#', $link) !== 1) {
            return;
        }
        $draft->fields['source_link'] = $this->take($node, '_LINK');
        // The export also writes the link as last line of the note, because other programs do not know the field.
        $lines = explode("\n", (string)($draft->fields[$commentField] ?? ''));
        if (end($lines) === $link) {
            array_pop($lines);
            $draft->fields[$commentField] = trim(implode("\n", $lines));
        }
    }

    /**
     * Reads what a line SOUR tells about this use of the source, for example the page. Without such details, the source is
     * only part of the list of sources.
     *
     * @param RecordDraft $draft Record the source belongs to
     * @param string $fact See {@see SourceDetails}
     * @param string $key Key of the source
     * @param list<string> $path Tags from the record to the line
     */
    private function addSourceDetail(RecordDraft $draft, string $fact, GedcomNode $node, string $key, array $path, string $recordTag): void
    {
        $detail = new RecordDraft();
        $page = $this->toLine($this->take($node, 'PAGE'));
        $detail->addText('page', $this->shorten($page, self::MAX_NAME_LENGTH));
        $detail->addText('comment', mb_strlen($page) > self::MAX_NAME_LENGTH ? $page : '');
        // Version 5.5.1 also allows a text directly below a source without a record.
        foreach ([$node, ...$node->all('DATA')] as $parent) {
            foreach ($parent->all('TEXT') as $text) {
                $this->use($parent, $text);
                $quote = trim($text->value);
                $detail->addText('quote', preg_match(self::EMPTY_QUOTE, $quote) === 1 ? '' : $quote, "\n\n");
            }
        }
        $this->addNotes($detail, 'comment', $node);
        $this->addSourceLink($detail, 'comment', $node);
        $detail->fields = array_filter($detail->fields, static fn (int|string $value): bool => $value !== '');
        if ($detail->fields === []) {
            return;
        }

        $this->addRest($detail, 'comment', $node, $path, $recordTag);
        $this->useAll($node);
        if ($fact !== '') {
            $detail->fields['fact'] = $fact;
        }
        $detail->refer('source', 'source', $key);
        foreach ($draft->sourceDetails as $other) {
            if ($other->fields == $detail->fields && $other->references === $detail->references) {
                return;
            }
        }
        $draft->sourceDetails[] = $detail;
    }

    /**
     * Reads the first archive of a source. Further ones stay for the comment.
     *
     * @return GedcomNode|null Record of the archive
     */
    private function addArchive(RecordDraft $draft, GedcomNode $source): ?GedcomNode
    {
        $node = $source->first('REPO');
        $record = $node === null || $node->pointer === '' ? null : $this->document->find($node->pointer, 'REPO');
        if ($node === null || ($node->pointer !== '' && $record === null)) {
            return null;
        }
        $this->use($node);
        $name = $this->toLine($record === null ? $node->value : $this->take($record, 'NAME'));
        if (!in_array(mb_strtolower(trim($name, '[]()<>? ')), ['', ...self::EMPTY_ARCHIVES], true)) {
            $this->addSourceText($draft, 'archive', $name);
        }
        $this->addSourceText($draft, 'call_number', $this->toLine($this->take($node, 'CALN')));

        return $record;
    }

    /**
     * Texts that are too long are also in the comment.
     */
    private function addSourceText(RecordDraft $draft, string $field, string $text): void
    {
        $short = $this->shorten($text, self::MAX_NAME_LENGTH);
        $draft->addText($field, $short);
        $draft->addText('s_comment', $short === $text ? '' : $text);
    }

    /**
     * Returns whether the source stands for a text at people, see the export. Another program may have added data to it.
     */
    public static function isOnlyText(GedcomNode $source): bool
    {
        return $source->getValue('_USE') === 'text'
            && array_diff(array_map(static fn (GedcomNode $node): string => $node->tag, $source->children), ['TITL', '_USE', ...self::IGNORED]) === [];
    }

    private function createSource(string $title): RecordDraft
    {
        $draft = new RecordDraft();
        $line = $this->toLine($title);
        $draft->fields['source'] = $this->shorten($line, self::MAX_NAME_LENGTH);
        if ($line !== $draft->fields['source']) {
            $draft->fields['s_comment'] = $title;
        }

        return $draft;
    }

    /**
     * @return list<GedcomNode> Names after a marriage. They belong to the marriage and are added there.
     */
    private function addPerson(GedcomNode $person): array
    {
        $draft = $this->plan->people[$person->id] = new RecordDraft();
        $this->use($person);
        $sex = strtoupper($this->take($person, 'SEX'));
        $sexNode = $person->first('SEX');
        if ($sexNode !== null && $sexNode->getValue('_SEX') !== '') {
            // Version 5.5.1 has no value for it.
            $sex = $this->take($sexNode, '_SEX') === 'X' && $sex === 'U' ? 'X' : $sex;
        }
        $draft->fields['gender'] = ['M' => 'm', 'F' => 'f', 'X' => 'd'][$sex] ?? 'u';
        $marriedNames = $this->addNames($draft, $person);

        $this->addEvent($draft, 'birth', $person->first('BIRT'));
        $this->addEvent($draft, 'baptism', $person->all('CHR', 'BAPM')[0] ?? null);
        $burial = $person->first('BURI');
        $cremation = $person->first('CREM');
        if ($burial === null && $cremation !== null && $cremation->all('DATE', 'PLAC') !== [] && $this->eventTypes->findByTag(EventTypes::PERSON, 'CREM') === null) {
            $burial = $cremation;
            // The fields of the burial do not tell the difference.
            $draft->addText('comment', (($this->getLabel)('CREM') ?: 'CREM') . ' (GEDCOM: CREM)');
        }
        $this->addEvent($draft, 'burial', $burial);
        $death = $person->first('DEAT');
        $this->addEvent($draft, 'death', $death);
        if ($death !== null) {
            $draft->fields['death_reason'] = $this->take($death, 'CAUS');
            if (strtoupper(trim($death->value)) === 'Y' && ($draft->fields['death_year'] ?? 0) === 0) {
                $this->use($death);
                $draft->fields['deceased'] = 1;
            }
            $birth = $person->first('BIRT');
            if ($birth !== null && $draft->fields['death_reason'] === '') {
                // Some programs offer this field for every event, but only a death has a cause.
                $draft->fields['death_reason'] = $this->take($birth, 'CAUS');
            }
        }

        // Events of this extension are not stored in the fields, see addEvents().
        $getFieldNodes = static fn (string $tag): array => array_filter($person->all($tag), static fn (GedcomNode $node): bool => $node->first('_TYPE') === null);
        foreach ($getFieldNodes('OCCU') as $node) {
            $this->addName($draft, 'profession', 'profession', $node);
        }
        $religion = $person->first('RELI');
        if ($religion !== null) {
            $this->addName($draft, 'denomination', 'denomination', $religion);
        }
        foreach ($getFieldNodes('EDUC') as $node) {
            $this->use($node);
            $draft->addText('education', trim($node->value));
        }
        $this->addContacts($draft, $person);
        foreach ($getFieldNodes('RESI') as $residence) {
            if ($this->getEventText($residence) === '') {
                // Other texts have no field at the person. They belong to an event or the comment.
                $this->use($residence);
            }
            $isCurrent = $residence->getValue('TYPE') === 'current address';
            if ($residence->first('ADDR') !== null && ($isCurrent || $residence->getValue('_INUSE') === 'N')) {
                $this->take($residence, $isCurrent ? 'TYPE' : '_INUSE');
                $this->addCurrentAddress($draft, $residence, $isCurrent);
            }
            $this->addPhoneNumbers($draft, $residence);
        }
        if ($this->take($person, '_INUSE') === 'Y') {
            $draft->fields['address_in_use'] = 1;
        }
        foreach ($person->all('SOUR') as $node) {
            $this->use($node);
            $page = $this->take($node, 'PAGE');
            $draft->addText('source_general', implode(', ', array_filter([$this->getSourceText($node), $page], static fn (string $text): bool => $text !== '')));
        }
        foreach ($person->all('ASSO') as $node) {
            $this->addRelation($person, $node);
        }
        foreach ($person->all('REFN') as $node) {
            if (preg_match(GedcomExporter::REFERENCE_PATTERN, trim($node->value), $matches) === 1) {
                $this->useAll($node);
                $this->plan->references[$person->id][] = ['tree' => $matches[1], 'uid' => (int)$matches[2]];
            }
        }
        $this->addNotes($draft, 'comment', $person);

        return $marriedNames;
    }

    /**
     * @return list<GedcomNode>
     */
    private function addNames(RecordDraft $draft, GedcomNode $person): array
    {
        $names = $ownFurtherNames = [];
        foreach ($person->all('NAME') as $node) {
            if ($node->first('_TYPE') !== null) {
                // Written by this extension
                $ownFurtherNames[] = $node;
            } elseif ($this->isEmptyName($node)) {
                // Some programs write a line for every kind of name, even if there is no such name.
                $this->useAll($node);
            } else {
                $names[] = $node;
            }
        }
        $marriedNames = array_values(array_filter($names, static fn (GedcomNode $name): bool => strtolower($name->getValue('TYPE')) === 'married'));
        $name = array_values(array_filter($names, static fn (GedcomNode $name): bool => !in_array($name, $marriedNames, true)))[0] ?? null;
        if ($name !== null) {
            $this->use($name);
            $givenNames = $this->takeParts($name, 'GIVN', ' ');
            ['given' => $given, 'surname' => $surname] = $this->splitName($name);
            foreach ($this->takeParts($name, 'NPFX', ', ') ?? $this->splitList($this->take($name, 'NPFX')) as $title) {
                $this->addNameText($draft, 'title', 'titles', $title);
            }
            foreach ($this->takeParts($name, 'NSFX', ', ') ?? $this->splitList($this->take($name, 'NSFX')) as $suffix) {
                $this->addNameText($draft, 'name_suffix', 'namesuffixes', $suffix);
            }
            $this->addNameText($draft, 'birth_name', 'surnames', $surname);
            foreach ($name->all('SOUR') as $source) {
                $this->use($source);
                $key = $this->findSource($source);
                $draft->refer('birth_name_source', 'source', $key);
                $this->addSourceDetail($draft, SourceDetails::NAME, $source, $key, ['NAME', 'SOUR'], 'INDI');
            }
            // Many programs write the name after the marriage below the name at birth.
            array_push($marriedNames, ...$name->all('_MARNM'));
        } else {
            // Only the name after the marriage is known.
            $given = $marriedNames === [] ? '' : $this->splitName($marriedNames[0])['given'];
        }
        // Longer texts go to the comment, like everything without a field.
        $nameNode = $name ?? $marriedNames[0] ?? null;
        $nickname = trim($this->toLine($nameNode?->getValue('NICK') ?? ''), '" ');
        if ($nameNode !== null && $nickname !== '' && mb_strlen($nickname) <= self::MAX_NICKNAME_LENGTH) {
            $this->take($nameNode, 'NICK');
            $draft->fields['nickname'] = $nickname;
        }
        $otherNames = array_filter($names, static fn (GedcomNode $other): bool => $other !== $name && !in_array($other, $marriedNames, true));
        $this->takeOtherNickname($draft, $otherNames, $given . ' ' . ($surname ?? ''));
        foreach ([...$otherNames, ...$ownFurtherNames] as $node) {
            // The nickname is already used.
            if (!isset($this->used[spl_object_id($node)])) {
                $this->addFurtherName($draft, $node, $name);
            }
        }
        foreach ($givenNames ?? preg_split('/[\s,]+/u', $given, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $givenName) {
            $this->addNameText($draft, 'first_name', 'givennames', $givenName);
        }
        if ($nameNode !== null) {
            $this->takeCallName($draft, $nameNode);
        }
        foreach ($person->all('TITL') as $title) {
            $this->addName($draft, 'title', 'titles', $title);
            $text = $this->toLine($title->value);
            if (isset($this->plan->names['titles'][$text])) {
                $this->plan->nameDetails['titles'][$text]['isNobility'] = true;
            }
        }

        return $marriedNames;
    }

    /**
     * The call name has to be one of the given names. Everything else goes to the comment, like all lines without a field.
     */
    private function takeCallName(RecordDraft $draft, GedcomNode $name): void
    {
        foreach (['_RUFNAME', 'RUFNAME'] as $tag) {
            $callName = mb_strtolower($this->toLine($name->getValue($tag)));
            foreach ($draft->references['first_name']['keys'] ?? [] as $givenName) {
                if ($callName !== '' && mb_strtolower((string)$givenName) === $callName) {
                    $this->take($name, $tag);
                    $draft->fields['call_name'] = (string)$givenName;

                    return;
                }
            }
        }
    }

    /**
     * Returns whether a name consists only of its type, for example "//" with the type "birth".
     */
    private function isEmptyName(GedcomNode $name): bool
    {
        $details = array_filter($name->children, static fn (GedcomNode $node): bool => $node->tag !== 'TYPE' && (trim($node->value) !== '' || $node->pointer !== '' || $node->children !== []));

        return trim($name->value, '/ ') === '' && $details === [];
    }

    /**
     * Uses a further name like "Betty" as nickname, if the file contains no other one.
     *
     * @param array<GedcomNode> $names
     * @param string $fullName Given names and surname
     */
    private function takeOtherNickname(RecordDraft $draft, array $names, string $fullName): void
    {
        $getWords = static fn (string $text): array => preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($names as $name) {
            $text = trim($this->toLine(rtrim($name->value, '/ ')), '" ');
            $words = $getWords($text);
            $isNickname = in_array(strtolower($name->getValue('TYPE')), ['aka', 'also known as', 'nickname'], true)
                && !str_contains($text, '/')
                && $name->getValue('SURN') === ''
                && in_array(count($words), [1, 2], true)
                && array_intersect($words, $getWords($fullName)) === []
                && mb_strlen($text) <= self::MAX_NICKNAME_LENGTH;
            if ($isNickname && ($draft->fields['nickname'] ?? $text) === $text) {
                $draft->fields['nickname'] = $text;
                $this->use($name, ...$name->all('TYPE'));
                if ($this->toLine($name->getValue('GIVN')) === $text) {
                    $this->take($name, 'GIVN');
                }
            }
        }
    }

    /**
     * @param GedcomNode|null $mainName Name at birth
     */
    private function addFurtherName(RecordDraft $draft, GedcomNode $node, ?GedcomNode $mainName): void
    {
        $isOwn = $node->first('_TYPE') !== null;
        $value = $this->toLine($node->value);
        $type = strtolower(trim($node->getValue('TYPE')));
        $details = array_diff(array_map(static fn (GedcomNode $child): string => $child->tag, $node->children), ['TYPE', 'GIVN', 'SURN', ...self::IGNORED]);
        if (!$isOwn && $value !== '' && $value === $this->toLine($mainName->value ?? '') && $details === [] && in_array($type, NameTypes::ALIASES, true)) {
            // The same name again
            $this->useAll($node);
            return;
        }
        ['given' => $given, 'surname' => $surname, 'tags' => $tags] = $this->splitFurtherName($node);
        if ($given === '' && $surname === '') {
            return;
        }

        $name = new RecordDraft();
        $this->use($node, ...$node->all(...$tags));
        $ownType = $this->take($node, '_TYPE');
        $nameType = $this->nameTypes->has($ownType) ? $ownType : $this->nameTypes->findByValue($node->getValue('TYPE'));
        if ($nameType !== null) {
            // Otherwise, the type gets to the comment.
            $this->use(...$node->all('TYPE'));
        }
        $name->fields = ['name_type' => $nameType ?? NameTypes::OTHER];
        foreach (['given_names' => $given, 'surname' => $surname] as $field => $text) {
            $name->fields[$field] = $this->shorten($text, self::MAX_NAME_LENGTH);
            $name->addText('comment', $name->fields[$field] === $text ? '' : $text);
        }
        foreach ($node->all('SOUR') as $source) {
            $this->use($source);
            $key = $this->findSource($source);
            $name->refer('name_source', 'source', $key);
            $this->addSourceDetail($name, '', $source, $key, ['NAME', 'SOUR'], 'INDI');
        }
        $this->addNotes($name, 'comment', $node);
        $this->addRest($name, 'comment', $node, ['NAME'], 'INDI');
        $this->useAll($node);
        $draft->furtherNames[] = $name;
    }

    /**
     * Splits a further name. Titles and additions stay part of it, because they have no fields there.
     *
     * @return array{given:string, surname:string, tags:list<string>} Tags with parts of the name that are not needed any more
     */
    private function splitFurtherName(GedcomNode $node): array
    {
        $get = fn (string $tag): string => $this->toLine($node->getValue($tag));
        $clean = fn (string $text): string => $this->toLine(str_replace('/', '-', $text));
        $join = fn (string ...$parts): string => $this->toLine(implode(' ', $parts));
        $value = $this->toLine($node->value);
        if (trim($value, '/ ') === '') {
            $surname = $get('SURN');
            $prefix = str_starts_with($surname, $get('SPFX') . ' ') ? '' : $get('SPFX');

            return ['given' => $join($get('NPFX'), $get('GIVN')), 'surname' => $join($prefix, $surname, $get('NSFX')), 'tags' => ['NPFX', 'GIVN', 'SPFX', 'SURN', 'NSFX']];
        }

        $parts = explode('/', $value);
        // Some programs write "Gerald R/Jr/Ford/". Nobody can tell what the surname is.
        [$given, $surname] = count($parts) > 3 ? [$join(...$parts), ''] : [trim($parts[0]), $join($parts[1] ?? '', $parts[2] ?? '')];
        // The name can not contain slashes, the single parts can.
        $given = $clean($get('GIVN')) === $given ? $get('GIVN') : $given;
        $surname = $clean($get('SURN')) === $surname ? $get('SURN') : $surname;
        if (count($parts) === 1 && $get('SURN') !== '' && str_ends_with(' ' . $given, ' ' . $get('SURN'))) {
            $surname = $get('SURN');
            $given = trim(substr($given, 0, -strlen($surname)));
        }
        $fullName = ' ' . $clean($given . ' ' . $surname) . ' ';

        return [
            'given' => $given,
            'surname' => $surname,
            'tags' => array_values(array_filter(
                ['NPFX', 'GIVN', 'SPFX', 'SURN', 'NSFX'],
                static fn (string $tag): bool => str_contains($fullName, ' ' . $clean($get($tag)) . ' ')
            )),
        ];
    }

    /**
     * Returns the single parts of a name if the file contains them, see the export.
     *
     * @return list<string>|null
     */
    private function takeParts(GedcomNode $name, string $tag, string $separator): ?array
    {
        $nodes = $name->all('_' . $tag);
        $parts = array_map(fn (GedcomNode $node): string => $this->toLine($node->value), $nodes);
        // Another program may have changed only the complete text.
        if ($parts === [] || implode($separator, $parts) !== $this->toLine($name->getValue($tag))) {
            return null;
        }
        $this->use(...$nodes, ...$name->all($tag));

        return $parts;
    }

    /**
     * @return array{given:string, surname:string}
     */
    private function splitName(GedcomNode $name): array
    {
        $given = $this->toLine($this->take($name, 'GIVN'));
        $surname = $this->toLine($this->take($name, 'SURN'));
        $prefix = $this->toLine($this->take($name, 'SPFX'));
        if ($prefix !== '' && $surname !== '' && !str_starts_with($surname, $prefix . ' ')) {
            $surname = $prefix . ' ' . $surname;
        }
        $parts = explode('/', $this->toLine($name->value));
        if (count($parts) > 1 && trim($parts[1]) !== '') {
            // The name can not contain slashes, SURN can.
            $surname = str_replace('/', '-', $surname) === trim($parts[1]) ? $surname : trim($parts[1]);
        }
        if ($given === '') {
            $given = trim($parts[0]);
            // Several titles are separated by commas in NPFX, but not in the name.
            foreach ([$this->toLine($name->getValue('NPFX')), $this->toLine(str_replace(',', ' ', $name->getValue('NPFX')))] as $title) {
                if ($title !== '' && str_starts_with($given . ' ', $title . ' ')) {
                    $given = trim(substr($given, strlen($title)));
                    break;
                }
            }
        }

        return ['given' => $given, 'surname' => $surname];
    }

    /**
     * Adds a name from a line of its own, for example the profession.
     */
    private function addName(RecordDraft $draft, string $field, string $table, GedcomNode $node): void
    {
        // Texts that do not fit are not used and get to the comment.
        if (trim($node->value) !== '' && mb_strlen($this->toLine($node->value)) <= self::MAX_NAME_LENGTH) {
            $this->use($node);
            $this->addNameText($draft, $field, $table, $node->value);
        }
    }

    private function addNameText(RecordDraft $draft, string $field, string $table, string $text): void
    {
        $text = $this->shorten($this->toLine($text), self::MAX_NAME_LENGTH);
        if ($text !== '') {
            $this->plan->names[$table][$text] = true;
            $draft->refer($field, $table, $text);
        }
    }

    /**
     * @param string $event Beginning of the database fields, for example "birth"
     */
    private function addEvent(RecordDraft $draft, string $event, ?GedcomNode $node, string $recordTag = 'INDI'): void
    {
        // "Y" without details tells only that the event took place. This has no field.
        if ($node === null || ($node->children === [] && trim($node->value) !== '')) {
            return;
        }
        $this->use($node);
        $dateNode = $node->first('DATE');
        $exactDate = $dateNode === null ? null : $this->takeExactDate($dateNode);
        $date = $exactDate ?? ($dateNode === null ? null : $this->dateParser->parse($dateNode->value));
        if ($dateNode !== null && $date !== null) {
            $draft->fields[$event . '_precision'] = $date->precision->value;
            foreach (self::DATE_FIELDS as $suffix => $property) {
                $draft->fields[$event . '_' . $suffix] = $date->$property;
            }
            if ($date->isJulian) {
                $this->plan->messages[] = new Message('julianDate', $dateNode->line, $this->toLine($dateNode->value));
            }
            // The calendar and texts in brackets have no field, so the original date also gets to the comment.
            if ($exactDate !== null || (!$date->isJulian && !str_contains($dateNode->value, '('))) {
                $this->use($dateNode);
            }
        } elseif ($dateNode !== null && trim($dateNode->value) !== '') {
            $this->plan->messages[] = new Message('unknownDate', $dateNode->line, $this->shorten($this->toLine($dateNode->value), self::MAX_EXAMPLE_LENGTH));
        }
        $place = $node->first('PLAC');
        if ($place !== null) {
            $this->addPlace($draft, $event . '_location', $place);
        }
        foreach ($node->all('SOUR') as $source) {
            $this->use($source);
            $key = $this->findSource($source);
            $draft->refer($event . '_source', 'source', $key);
            $this->addSourceDetail($draft, $event === 'event' ? '' : $event, $source, $key, [$node->tag, 'SOUR'], $recordTag);
        }
    }

    /**
     * Adds everything with a date or place that has no fields of its own, for example an emigration. A profession, an
     * education or a residence with a date is an event in addition to the field of the person.
     *
     * @param RecordDraft $draft Person or marriage
     */
    private function addEvents(RecordDraft $draft, string $kind, GedcomNode $record): void
    {
        foreach ($record->children as $node) {
            // Fields of the person are already used, but only their text. All others were taken for something else then.
            $isTaken = isset($this->used[spl_object_id($node)]) && !in_array($node->tag, GedcomExporter::FIELD_TAGS, true);
            if (!$isTaken && $this->isEvent($kind, $node)) {
                $draft->events[] = $this->createEvent($kind, $node, $record->tag);
            }
        }
    }

    private function isEvent(string $kind, GedcomNode $node): bool
    {
        $isGeneral = in_array($node->tag, [EventTypes::GENERAL_TAG, 'FACT'], true);
        if ($node->first('_TYPE') !== null && ($isGeneral || EventTypes::isUsable($kind, $node->tag))) {
            // Written by this extension
            return true;
        }
        if ($kind === EventTypes::COUPLE && $node->tag === WeddingTypes::TAG) {
            // Further wedding. Without a known type, it may only be another opinion about the date.
            return !$this->isDenied($node) && $this->findWeddingEvent($node) !== null;
        }
        $isKnown = $isGeneral || in_array($node->tag, self::EVENT_TAGS[$kind], true) || $this->eventTypes->findByTag($kind, $node->tag) !== null;
        $details = array_filter($node->all('DATE', 'PLAC', 'SOUR'), static fn (GedcomNode $detail): bool => trim($detail->value) !== '' || $detail->pointer !== '');

        return $isKnown && ($details !== [] || ($node->tag === 'RESI' && $node->first('ADDR') !== null)) && !isset($this->currentAddresses[spl_object_id($node)]);
    }

    private function createEvent(string $kind, GedcomNode $node, string $recordTag): RecordDraft
    {
        $event = new RecordDraft();
        $this->use($node);
        $isGeneral = in_array($node->tag, [EventTypes::GENERAL_TAG, 'FACT'], true);
        $name = $isGeneral ? $this->toLine($this->take($node, 'TYPE')) : '';
        $type = $this->take($node, '_TYPE');
        $weddingEvent = $kind === EventTypes::COUPLE ? $this->findWeddingEvent($node) : null;
        if ($weddingEvent !== null && $node->tag === WeddingTypes::TAG) {
            $this->take($node, 'TYPE');
        }
        if ($weddingEvent !== null && !$this->eventTypes->has($kind, $type) && $this->eventTypes->findByName($kind, $name) === null) {
            $type = $weddingEvent;
        }
        if (!$this->eventTypes->has($kind, $type)) {
            $type = ($isGeneral ? $this->eventTypes->findByName($kind, $name ?: $type) : $this->eventTypes->findByTag($kind, $node->tag)) ?? EventTypes::OTHER;
            $name = $name ?: ($isGeneral ? '' : (($this->getLabel)($node->tag) ?: $node->tag));
        }
        $event->fields['event_type'] = $type;
        if ($type === EventTypes::OTHER && $this->eventTypes->findByName($kind, $name) !== $type) {
            $event->fields['event_name'] = $this->shorten($name, self::MAX_EVENT_NAME_LENGTH);
            $event->addText('comment', $event->fields['event_name'] === $name ? '' : $name);
        }

        $text = $this->getEventText($node) ?: ($node->tag === WeddingTypes::TAG ? $this->toLine($this->take($node, '_TEXT')) : '');
        $typeNode = $isGeneral ? null : $node->first('TYPE');
        if ($text === '' && $typeNode !== null && !isset($this->used[spl_object_id($typeNode)])) {
            $text = $this->toLine($this->take($node, 'TYPE'));
        }
        // Longer texts only fit into the comment.
        $isShort = mb_strlen($text) <= self::MAX_NAME_LENGTH;
        $event->fields['event_text'] = $isShort ? $text : '';
        $event->addText('comment', $isShort ? '' : $text);

        $this->addEvent($event, 'event', $node, $recordTag);
        $address = $node->tag === 'RESI' ? $node->first('ADDR') : null;
        if ($address !== null) {
            $this->addFormerAddress($event, $address);
        }
        $this->addNotes($event, 'comment', $node);
        $this->addRest($event, 'comment', $node, [$node->tag], $recordTag);
        $this->useAll($node);

        return $event;
    }

    /**
     * Returns the type of events for a civil or church wedding: MARR with a known type, or a general event like "Religious wedding".
     */
    private function findWeddingEvent(GedcomNode $node): ?string
    {
        $isWedding = $node->tag === WeddingTypes::TAG;
        $wedding = $isWedding || $node->tag === EventTypes::GENERAL_TAG ? WeddingTypes::find($node->getValue('TYPE'), !$isWedding) : null;
        $type = $wedding === null ? null : EventTypeService::WEDDINGS[$wedding];

        return $type !== null && $this->eventTypes->has(EventTypes::COUPLE, $type) ? $type : null;
    }

    /**
     * Reads the address of a residence. Its text needs the zip codes of all places, see completeResidences().
     */
    private function addFormerAddress(RecordDraft $event, GedcomNode $node): void
    {
        $address = new RecordDraft();
        $this->addAddress($address, $node);
        $this->residences[] = ['event' => $event, 'address' => $address];
        $city = $this->findCity($address);
        if ($event->getKey('event_location') !== '' && $city !== null) {
            // The place of the event is more exact.
            [$key, $index] = $city;
            $name = (string)$this->cities[$key][$index]['place']->fields['city'];
            unset($this->cities[$key][$index]);
            $this->cities = array_filter($this->cities);
            if (!str_contains(mb_strtolower((string)$this->plan->places[$event->getKey('event_location')]->fields['city']), mb_strtolower($name))) {
                $address->addText('address', $name);
            }
        }
        if (isset($address->fields['address_latitude'])) {
            // Events have no coordinates of their own.
            $event->addText('comment', $address->fields['address_latitude'] . ', ' . $address->fields['address_longitude']);
        }
    }

    /**
     * Gives the residences the place and the text of their address, and removes those that tell nothing new.
     */
    private function completeResidences(): void
    {
        foreach ($this->residences as ['event' => $event, 'address' => $address]) {
            $city = $address->getKey('city');
            if ($city !== '' && $event->getKey('event_location') === '') {
                $event->refer('event_location', 'location', $city);
            }
            $zip = (string)($address->fields['address_zip'] ?? '');
            $place = $this->plan->places[$event->getKey('event_location')] ?? null;
            $text = Address::buildEventText((string)$address->fields['address'], $zip === (string)($place->fields['zip'] ?? '') ? '' : $zip);
            $texts = array_filter([(string)$event->fields['event_text'], $text], static fn (string $part): bool => $part !== '');
            $event->fields['event_text'] = $this->shorten(implode(', ', $texts), self::MAX_NAME_LENGTH);
        }

        foreach ($this->plan->people as $person) {
            $known = ($person->fields['address_in_use'] ?? 0) === 1 ? [$person->getKey('city') => true] : [];
            foreach ($person->events as $event) {
                if (($event->fields['event_type'] ?? '') === Address::RESIDENCE && !self::isOnlyLivingPlace($event)) {
                    $known[$event->getKey('event_location')] = true;
                }
            }
            foreach ($person->events as $index => $event) {
                if (self::isOnlyLivingPlace($event)) {
                    if (isset($known[$event->getKey('event_location')])) {
                        unset($person->events[$index]);
                    }
                    $known[$event->getKey('event_location')] = true;
                }
            }
            $person->events = array_values($person->events);
        }
    }

    /**
     * Returns whether an event only tells where a person lived.
     */
    public static function isOnlyLivingPlace(RecordDraft $event): bool
    {
        $fields = array_filter(array_diff_key($event->fields, ['event_type' => true]), static fn (int|string $value): bool => $value !== '' && $value !== 0);

        return ($event->fields['event_type'] ?? '') === Address::RESIDENCE && $fields === [] && array_keys($event->references) === ['event_location'] && $event->sourceDetails === [];
    }

    /**
     * Returns the text in the line of an event. The letter "Y" only tells that the event took place.
     */
    private function getEventText(GedcomNode $node): string
    {
        $text = $this->toLine($node->value);

        return strtoupper($text) === 'Y' && !in_array($node->tag, GedcomExporter::TEXT_TAGS, true) ? '' : $text;
    }

    /**
     * Reads the separate fields of a date, which the export adds if the date itself does not tell them.
     */
    private function takeExactDate(GedcomNode $node): ?GedcomDate
    {
        if (preg_match('/^(\d) (\d+)\.(\d+)\.(\d+) (\d+)\.(\d+)\.(\d+)$/D', $node->getValue('_DATE'), $matches) !== 1) {
            return null;
        }
        [, $precision, $day, $month, $year, $dayTwo, $monthTwo, $yearTwo] = array_map(intval(...), $matches);
        $date = new GedcomDate(DatePrecision::tryFrom($precision) ?? DatePrecision::Exactly, $day, $month, $year, $dayTwo, $monthTwo, $yearTwo);
        $this->take($node, '_DATE');

        // Another program may have changed only the date itself.
        return $this->dateFormatter->format($date) === trim($node->value) ? $date : null;
    }

    /**
     * Returns the key of the source a line refers to. The source may also be written there as text.
     */
    private function findSource(GedcomNode $node): string
    {
        $record = $node->pointer === '' ? null : $this->document->find($node->pointer, 'SOUR');
        if ($record !== null) {
            $this->addSourceRecord($record);
        }
        if ($node->pointer !== '' && isset($this->plan->sources[$node->pointer])) {
            return $node->pointer;
        }
        $title = trim($node->value) ?: '@' . $node->pointer . '@';
        // Identifiers can not contain a colon at the beginning.
        $key = ':' . $title;
        $this->plan->sources[$key] ??= $this->createSource($title);

        return $key;
    }

    private function getSourceText(GedcomNode $node): string
    {
        $record = $this->document->find($node->pointer, 'SOUR');

        return match (true) {
            $record !== null => $record->getValue('TITL') ?: $record->getValue('ABBR') ?: '@' . $record->id . '@',
            $node->pointer !== '' => '@' . $node->pointer . '@',
            default => trim($node->value),
        };
    }

    private function addPlace(RecordDraft $draft, string $field, GedcomNode $node): void
    {
        $name = trim($this->toLine($node->value), ' ,');
        if ($name === '') {
            return;
        }
        $this->use($node);
        $key = $this->findPlaceOfRecord($node, $name);
        if ($key !== null) {
            $this->use(...$node->all('_POST', '_ZIP', '_REGION', '_COUNTRY', 'NOTE'));
            array_map($this->useAll(...), $node->all('MAP'));
            $draft->refer($field, 'location', $key);
            return;
        }
        ['city' => $name, 'country' => $country, 'region' => $region, 'comment' => $comment] = $this->splitPlace($node, $name);
        $place = new RecordDraft();
        $place->fields = ['city' => $name, 'zip' => (int)($this->take($node, '_POST') ?: $this->take($node, '_ZIP')), 'country' => $country, 'region' => $region];
        $map = $node->first('MAP');
        if ($map !== null) {
            $latitude = $this->parseCoordinate($map->getValue('LATI'));
            $longitude = $this->parseCoordinate($map->getValue('LONG'));
            if ($latitude !== '' && $longitude !== '') {
                $this->useAll($map);
                $place->fields += ['latitude' => $latitude, 'longitude' => $longitude];
            }
        }
        $place->addText('lo_comment', $comment);
        $this->addNotes($place, 'lo_comment', $node);
        $lines = explode("\n", (string)($place->fields['lo_comment'] ?? ''));
        if (preg_match('#^https?://\S+$#', end($lines)) === 1) {
            $place->fields['location_link'] = array_pop($lines);
            $place->fields['lo_comment'] = trim(implode("\n", $lines));
        }
        $draft->refer($field, 'location', $this->addPlaceDraft($place));
    }

    /**
     * Returns the key of the place whose record a line refers to, if the record is from this extension and still fits.
     */
    private function findPlaceOfRecord(GedcomNode $node, string $name): ?string
    {
        $link = $node->first('_LOC');
        $record = $link === null ? null : $this->document->find($link->pointer, '_LOC');
        if ($record === null || !self::isOwnPlace($record)) {
            return null;
        }
        $this->use($link);
        $countryName = $this->toLine($record->getValue('_COUNTRY'));
        $country = $this->countries->findCountry($countryName);
        $region = $this->countries->findRegion($country, $this->toLine($record->getValue('_REGION')));
        // Another program may have changed only the line at the event. Unknown countries stay part of the name.
        if ($name !== trim($this->toLine($record->getValue('NAME')), ' ,')
            || ($country === 0 && $countryName !== '')
            || ($region === 0 && $record->getValue('_REGION') !== '')
        ) {
            return null;
        }

        return $this->placeKeys[$record->id] ??= $this->addPlaceRecord($record, $country, $region);
    }

    private function addPlaceRecord(GedcomNode $record, int $country, int $region): string
    {
        $this->use(...$record->all('NAME', '_REGION', '_COUNTRY'));
        // Links to the region and the country
        array_map($this->useAll(...), $record->all('_LOC', 'MAP'));
        $place = new RecordDraft();
        $place->fields = [
            'city' => $this->shorten($this->toLine($this->take($record, '_CITY')), self::MAX_NAME_LENGTH),
            'zip' => (int)($this->take($record, '_POST') ?: $this->take($record, '_ZIP')),
            'country' => $country,
            'region' => $region,
            'latitude' => $this->take($record, '_LATI') ?: $this->parseCoordinate($record->getValue('MAP', 'LATI')),
            'longitude' => $this->take($record, '_LONG') ?: $this->parseCoordinate($record->getValue('MAP', 'LONG')),
            'location_link' => $this->take($record, '_LINK'),
        ];
        // A place has only one source, the others are added to the comment.
        $source = $record->first('SOUR');
        if ($source !== null) {
            $this->use($source);
            $place->refer('lo_source', 'source', $this->findSource($source));
        }
        $this->addNotes($place, 'lo_comment', $record);
        $this->addRest($place, 'lo_comment', $record);
        $place->fields = array_filter($place->fields, static fn (int|string $value): bool => $value !== '') + ['city' => ''];

        $key = $this->buildPlaceKey($place);
        // Several places may differ only in the other fields.
        $key .= isset($this->plan->places[$key]) ? '|@' . $record->id . '@' : '';
        $this->plan->places[$key] = $place;

        return $key;
    }

    private function buildPlaceKey(RecordDraft $place): string
    {
        return implode('|', [$place->fields['city'], $place->fields['zip'], $place->fields['country'], $place->fields['region']]);
    }

    /**
     * Separates the country and the region from the name of a place.
     *
     * @return array{city:string, country:int, region:int, comment:string}
     */
    private function splitPlace(GedcomNode $node, string $name): array
    {
        $countryName = $this->toLine($node->getValue('_COUNTRY'));
        $country = $this->countries->findCountry($countryName);
        if ($country > 0) {
            // Written by this extension, so nothing has to be guessed.
            $this->take($node, '_COUNTRY');
            $city = $this->removeLast($name, $countryName);
            $regionName = $this->toLine($node->getValue('_REGION'));
            $region = $this->countries->findRegion($country, $regionName);
            if ($region > 0) {
                $this->take($node, '_REGION');
                $city = $this->removeLast($city, $regionName);
            }

            return ['city' => $city === '' && $region === 0 ? $countryName : $city, 'country' => $country, 'region' => $region, 'comment' => ''];
        }

        [$city, $rest] = $this->splitLast($name);
        $country = $this->countries->findCountry($rest);
        $guess = $this->countries->guessRegion($rest, $this->withStateCodes);
        // "Georgia" is a country, too.
        if ($city !== '' && $guess !== null && ($country === 0 || ($this->withStateCodes && $this->countries->hasStateCodes($guess['country'])))) {
            return ['city' => $city, 'comment' => ''] + $guess;
        }
        if ($city === '' && $country === 0) {
            // A city like "New York" or "Hamburg", or a region without a city
            $country = $this->countries->guessRegion($rest, false)['country'] ?? 0;

            return ['city' => $name, 'country' => $country, 'region' => 0, 'comment' => ''];
        }
        $comment = $city !== '' && $this->countries->isPartOfUnitedKingdom($rest) ? $rest : '';
        $region = 0;
        if ($country > 0) {
            $name = $city === '' ? $rest : $city;
            [$city, $rest] = $this->splitLast($name);
            $region = $city === '' ? 0 : $this->countries->findRegion($country, $rest);
            $name = $region > 0 ? $city : $name;
        }

        return ['city' => $name, 'country' => $country, 'region' => $region, 'comment' => $comment];
    }

    /**
     * Removes the last part of the name of a place. The part itself may contain commas.
     */
    private function removeLast(string $name, string $part): string
    {
        if ($name === $part) {
            return '';
        }

        return str_ends_with($name, ', ' . $part) ? substr($name, 0, -strlen(', ' . $part)) : $name;
    }

    private function addPlaceDraft(RecordDraft $place): string
    {
        $place->fields['city'] = $this->shorten((string)$place->fields['city'], self::MAX_NAME_LENGTH);
        $key = $this->buildPlaceKey($place);
        $this->plan->places[$key] ??= $place;
        // Details may be written only at one of the events.
        $this->plan->places[$key]->fields = array_filter($this->plan->places[$key]->fields, static fn (int|string $value): bool => $value !== '') + $place->fields;

        return $key;
    }

    /**
     * Splits "Trier, Rheinland-Pfalz, Deutschland" before the last part.
     *
     * @return array{string, string}
     */
    private function splitLast(string $name): array
    {
        $position = strrpos($name, ',');

        return $position === false ? ['', $name] : [rtrim(substr($name, 0, $position), ' ,'), trim(substr($name, $position + 1))];
    }

    private function parseCoordinate(string $value): string
    {
        if (preg_match('/^([NSEW+-]?)\s*(\d{1,3}(?:\.\d+)?)$/i', $value, $matches) !== 1) {
            return '';
        }

        return (in_array(strtoupper($matches[1]), ['S', 'W', '-'], true) ? '-' : '') . $matches[2];
    }

    /**
     * Address, phone numbers and email address. Only the first of each kind has a field.
     */
    private function addContacts(RecordDraft $draft, GedcomNode $parent): void
    {
        $address = $parent->first('ADDR');
        if ($address !== null && !isset($draft->fields['address'])) {
            $this->addAddress($draft, $address);
        }
        $this->addPhoneNumbers($draft, $parent);
    }

    /**
     * Reads an address for the fields of the person. All other residences are events, see addEvents().
     */
    private function addCurrentAddress(RecordDraft $draft, GedcomNode $residence, bool $isInUse): void
    {
        if (isset($draft->fields['address'])) {
            return;
        }
        $this->currentAddresses[spl_object_id($residence)] = true;
        if ($isInUse) {
            $draft->fields['address_in_use'] = 1;
        }
        /** @var GedcomNode $address */
        $address = $residence->first('ADDR');
        $this->addAddress($draft, $address);
        $place = $residence->first('PLAC');
        if ($place !== null && $this->findCity($draft) === null && !isset($draft->references['city'])) {
            $this->addPlace($draft, 'city', $place);
        } elseif ($place !== null) {
            // It repeats the city of the address.
            $this->useAll($place);
        }
    }

    /**
     * Returns the position of the address of a person or event in the list of cities.
     *
     * @return array{string, int}|null
     */
    private function findCity(RecordDraft $draft): ?array
    {
        foreach ($this->cities as $key => $addresses) {
            foreach ($addresses as $index => $address) {
                if ($address['person'] === $draft) {
                    return [(string)$key, $index];
                }
            }
        }

        return null;
    }

    private function addPhoneNumbers(RecordDraft $draft, GedcomNode $parent): void
    {
        foreach ($parent->all('PHON') as $node) {
            $number = $this->toLine($node->value);
            $type = $node->getValue('_TYPE');
            $isMobile = preg_match('/^(?:\+49|0049|0)[\s\/().-]*0?[\s\/().-]*1[567]/', $number) === 1;
            // Only files of this extension tell the kind of the number.
            $field = in_array($type, ['phone', 'mobile'], true) ? $type : ($isMobile ? 'mobile' : 'phone');
            if (!isset($draft->fields[$field])) {
                $this->use($node);
                if ($type === $field) {
                    $this->take($node, '_TYPE');
                }
                $draft->fields[$field] = $this->shorten($number, self::MAX_NAME_LENGTH);
            }
        }
        if (!isset($draft->fields['email']) && $parent->getValue('EMAIL') !== '') {
            $draft->fields['email'] = $this->shorten($this->take($parent, 'EMAIL'), self::MAX_NAME_LENGTH);
        }
    }

    private function addAddress(RecordDraft $draft, GedcomNode $address): void
    {
        $this->use($address);
        $city = $this->toLine($this->take($address, 'CITY'));
        $lines = array_map(trim(...), explode("\n", $address->value));
        $structuredLines = [];
        foreach (['ADR1', 'ADR2', 'ADR3'] as $tag) {
            $structuredLines[] = $this->take($address, $tag);
        }
        if (trim($address->value) === '') {
            $lines = $structuredLines;
        }
        $zip = $this->shorten($this->toLine($this->take($address, 'POST')), self::MAX_ZIP_LENGTH);
        $lines = array_diff($lines, [$zip]);
        if ($city !== '' || $this->countries->findCountry($address->getValue('CTRY')) > 0) {
            $country = $this->take($address, 'CTRY');
            $region = $this->take($address, 'STAE');
            $countryUid = $this->countries->findCountry($country);
            $regionUid = $this->countries->findRegion($countryUid, $region);
            // Names that are not known stay in the text of the address.
            if ($countryUid === 0 && !in_array($country, $lines, true)) {
                $lines[] = $country;
            }
            if ($regionUid === 0 && !in_array($region, $lines, true)) {
                $lines[] = $region;
            }
            $record = $this->document->find($address->first('_LOC')?->pointer ?? '', '_LOC');
            $isSame = $record !== null && $this->toLine($record->getValue('_CITY')) === $city
                && $this->toLine($record->getValue('_COUNTRY')) === $this->toLine($country) && $this->toLine($record->getValue('_REGION')) === $this->toLine($region);
            $key = $isSame ? $this->findPlaceOfRecord($address, trim($this->toLine($record->getValue('NAME')), ' ,')) : null;
            if ($key !== null) {
                $draft->refer('city', 'location', $key);
                $zip = $zip === (string)$this->plan->places[$key]->fields['zip'] ? '' : $zip;
            } else {
                $place = new RecordDraft();
                $place->fields = ['city' => $this->shorten($city === '' && $regionUid === 0 ? $country : $city, self::MAX_NAME_LENGTH), 'zip' => 0, 'country' => $countryUid, 'region' => $regionUid];
                if ($this->countries->isPartOfUnitedKingdom($country)) {
                    $place->fields['lo_comment'] = $this->toLine($country);
                }
                $this->cities[$this->buildPlaceKey($place)][] = ['person' => $draft, 'place' => $place];
            }
            // These lines are now part of the place.
            $lines = array_diff($lines, [$city, trim($address->getValue('POST') . ' ' . $city), trim($city . ' ' . $address->getValue('POST'))]);
            if ($countryUid > 0) {
                $lines = array_diff($lines, [$country, ...($regionUid > 0 ? [$region] : [])]);
            }
        } elseif ($zip !== '' && str_contains(implode("\n", $lines), $zip)) {
            // It belongs to the name of a city there.
            $zip = '';
        }
        $draft->fields['address'] = implode("\n", array_filter($lines, static fn (string $line): bool => $line !== ''));
        if ($zip !== '') {
            $draft->fields['address_zip'] = $zip;
        }

        $map = $address->first('_MAP') ?? $address->first('MAP');
        $latitude = $this->parseCoordinate($map?->getValue('LATI') ?? '');
        $longitude = $this->parseCoordinate($map?->getValue('LONG') ?? '');
        if ($map !== null && $latitude !== '' && $longitude !== '') {
            $this->useAll($map);
            $draft->fields['address_latitude'] = substr($latitude, 0, self::MAX_ZIP_LENGTH);
            $draft->fields['address_longitude'] = substr($longitude, 0, self::MAX_ZIP_LENGTH);
        }
    }

    /**
     * Connects the people with the city of their address. This has to wait until all places of the file are known.
     *
     * A city is one place, no matter how many zip codes it has. They stay at the addresses then. Only if there is no more
     * than one zip code, it belongs to the place.
     */
    private function addCities(): void
    {
        foreach ($this->cities as $key => $addresses) {
            $zips = array_values(array_unique(array_map(static fn (array $address): string => (string)($address['person']->fields['address_zip'] ?? ''), $addresses)));
            $isOnlyZip = count($zips) === 1 && !isset($this->plan->places[$key]);
            foreach ($addresses as ['person' => $person, 'place' => $place]) {
                $zip = (string)($person->fields['address_zip'] ?? '');
                if (preg_match('/^[1-9]\d{0,8}$/', $zip) === 1) {
                    $placeWithZip = clone $place;
                    $placeWithZip->fields['zip'] = (int)$zip;
                    if ($isOnlyZip || isset($this->plan->places[$this->buildPlaceKey($placeWithZip)])) {
                        $place = $placeWithZip;
                        unset($person->fields['address_zip']);
                    }
                }
                $person->refer('city', 'location', $this->addPlaceDraft($place));
            }
        }
    }

    private function addRelation(GedcomNode $person, GedcomNode $node): void
    {
        if ($this->document->find($node->pointer, 'INDI') === null) {
            return;
        }
        $this->use($node);
        $kind = $this->take($node, 'RELA') ?: $this->take($node, 'ROLE');
        // This is what the export writes if there is no comment.
        $relation = $this->createRelation($person->id, $node->pointer, strtolower($kind) === 'related' ? '' : $kind);
        $this->addNotes($relation, 'r_comment', $node);
    }

    private function createRelation(string $person, string $other, string $comment): RecordDraft
    {
        $relation = new RecordDraft();
        $relation->refer('rself', 'person', $person);
        $relation->refer('relation', 'person', $other);
        $relation->fields['r_comment'] = $comment;

        return $this->plan->relations[] = $relation;
    }

    /**
     * Connects children with their parents. Links are used even if they exist only at the child or at the family.
     */
    private function addParents(): void
    {
        $families = [];
        foreach ($this->plan->people as $id => $draft) {
            $person = $this->document->find((string)$id, 'INDI');
            foreach ($person?->all('FAMC') ?? [] as $link) {
                if ($this->document->find($link->pointer, 'FAM') !== null) {
                    $kind = strtolower($this->take($link, 'PEDI'));
                    $families[$id][$link->pointer] ??= ['kind' => isset(FamilyBuilder::PARENTS[$kind]) ? $kind : 'birth', 'link' => $link];
                    $this->use($link);
                }
            }
            foreach ($person?->all('FAMS') ?? [] as $link) {
                if ($this->document->find($link->pointer, 'FAM') !== null) {
                    $this->use($link);
                }
            }
            $adoption = $person?->first('ADOP')?->first('FAMC')?->pointer ?? '';
            if (isset($families[$id][$adoption])) {
                $families[$id][$adoption]['kind'] = 'adopted';
            }
        }
        foreach ($this->document->getRecords('FAM') as $family) {
            foreach ($family->all('CHIL') as $child) {
                if (isset($this->plan->people[$child->pointer])) {
                    $families[$child->pointer][$family->id] ??= ['kind' => 'birth', 'link' => null];
                }
            }
        }

        foreach ($families as $id => $links) {
            $draft = $this->plan->people[$id];
            $hasParents = false;
            foreach ($links as $familyId => ['kind' => $kind, 'link' => $link]) {
                $parents = $this->findParents((string)$familyId);
                if ($kind !== 'birth') {
                    $note = $link === null ? '' : $this->takeNotes($link);
                    $comments = $link === null ? [] : $this->takeParentComments($link, $note);
                    foreach ($parents as $role => $parent) {
                        $gender = $this->plan->people[$parent]->fields['gender'];
                        $role = ['m' => 'father', 'f' => 'mother'][$gender] ?? $role;
                        $this->createRelation((string)$id, $parent, $comments[$parent] ?? trim(FamilyBuilder::PARENTS[$kind][$role] . ' ' . $note));
                    }
                } elseif (!$hasParents) {
                    foreach ($parents as $role => $parent) {
                        $draft->refer($role, 'person', $parent);
                    }
                    $hasParents = $parents !== [];
                } elseif ($link !== null) {
                    unset($this->used[spl_object_id($link)]);
                }
            }
        }
    }

    /**
     * Returns the separate comments about foster and adoptive parents, see the export.
     *
     * @return array<string, string> By identifier of the parent
     */
    private function takeParentComments(GedcomNode $link, string $note): array
    {
        $comments = [];
        foreach ($link->all('_PARENT') as $node) {
            $this->use($node);
            $comments[$node->pointer] = $this->takeNotes($node);
        }
        foreach (explode("\n", $note) as $line) {
            // Another program may have changed only the note.
            if (trim($line) !== '' && !str_contains(implode("\n", $comments), trim($line))) {
                return [];
            }
        }

        return $comments;
    }

    /**
     * @return array<string, string> Identifiers of "father" and "mother"
     */
    private function findParents(string $familyId): array
    {
        $family = $this->document->find($familyId, 'FAM');
        $fathers = $this->findMembers($family, 'HUSB');
        $mothers = $this->findMembers($family, 'WIFE');
        // Some programs write same-sex couples as two husbands or two wives.
        $parents = ['father' => $fathers[0] ?? $mothers[1] ?? '', 'mother' => $mothers[0] ?? $fathers[1] ?? ''];

        return array_filter($parents, static fn (string $id): bool => $id !== '');
    }

    /**
     * @return list<string>
     */
    private function findMembers(?GedcomNode $family, string $tag): array
    {
        $ids = array_map(static fn (GedcomNode $node): string => $node->pointer, $family?->all($tag) ?? []);

        return array_values(array_filter($ids, fn (string $id): bool => isset($this->plan->people[$id])));
    }

    /**
     * @param array<int|string, list<GedcomNode>> $marriedNames
     */
    private function addFamily(GedcomNode $family, array &$marriedNames): void
    {
        if ($this->document->find($family->id, 'FAM') !== $family) {
            return;
        }
        $this->use($family, ...array_filter($family->all('HUSB', 'WIFE', 'CHIL'), fn (GedcomNode $node): bool => isset($this->plan->people[$node->pointer])));
        $couple = $this->findParents($family->id);
        if (count($couple) < 2 || $couple['father'] === $couple['mother']) {
            // Without a partner there is no marriage record, so its data gets to the parent or to the child.
            $person = array_values($couple)[0] ?? $this->findMembers($family, 'CHIL')[0] ?? null;
            if ($person !== null) {
                $this->addRest($this->plan->people[$person], 'comment', $family);
            }
            return;
        }

        $status = strtoupper($family->getValue('_STAT'));
        $otherTags = array_diff(array_map(static fn (GedcomNode $node): string => $node->tag, $family->children), ['HUSB', 'WIFE', 'CHIL', '_STAT', ...self::IGNORED]);
        if ($status === 'UNKNOWN' && $family->first('CHIL') !== null && $otherTags === []) {
            // This is how the export writes parents without a marriage record.
            $this->take($family, '_STAT');
            return;
        }

        $marriage = $this->plan->marriages[] = new RecordDraft();
        $marriage->refer('self', 'person', $couple['father']);
        $marriage->refer('spouse', 'person', $couple['mother']);
        // Further weddings are events. Those of the export have the key of their type.
        $wedding = $family->first(WeddingTypes::TAG);
        foreach ($family->all(WeddingTypes::TAG) as $node) {
            if ($node->first('_TYPE') === null) {
                $wedding = $node;
                break;
            }
        }
        if ($wedding?->first('_TYPE') !== null) {
            $wedding = null;
        }
        $divorce = $family->first('DIV');
        $isNotMarried = $wedding !== null && $this->isDenied($wedding);
        if ($isNotMarried) {
            $this->use($wedding);
            $wedding = null;
        }
        if ($divorce !== null && $this->isDenied($divorce)) {
            $this->use($divorce);
            $divorce = null;
        }
        $weddingType = $wedding === null ? null : WeddingTypes::find($wedding->getValue('TYPE'));
        if ($weddingType !== null) {
            $marriage->fields['marriage_type'] = $weddingType;
            $this->take($wedding, 'TYPE');
        }
        $marriage->fields['married'] = !$isNotMarried && ($wedding !== null || $divorce !== null) ? 1 : 0;
        if ($wedding === null && $status === 'NOT MARRIED') {
            $marriage->fields['married'] = 0;
            $this->take($family, '_STAT');
        }
        foreach (['father' => 'self', 'mother' => 'spouse'] as $role => $field) {
            foreach ($this->document->find($couple[$role], 'INDI')?->all('FAMS') ?? [] as $link) {
                if ($link->pointer === $family->id && (int)$link->getValue('_SORT') > 0) {
                    $marriage->positions[$field] = (int)$this->take($link, '_SORT');
                }
            }
        }
        $state = strtolower($family->getValue('_MSTAT'));
        $marriage->fields['divorced'] = $divorce !== null || $state === 'divorced' ? 1 : 0;
        if ($state === 'divorced' || ($wedding !== null && in_array($state, ['current', 'married', 'deceased', 'widowed'], true))) {
            // "My Family Tree" repeats what the wedding and the dates of death tell.
            $this->take($family, '_MSTAT');
        }
        if ($wedding === null) {
            // This is how the export writes couples who are not married.
            foreach ($family->all('EVEN') as $event) {
                if ($event->getValue('TYPE') === 'Partnership' && $event->first('_TYPE') === null) {
                    $wedding = $event;
                    $this->take($event, 'TYPE');
                    break;
                }
            }
        }
        foreach (['marriage' => $wedding, 'divorce' => $divorce] as $event => $node) {
            $this->addEvent($marriage, $event, $node, 'FAM');
            if ($node !== null && $node->children === [] && strtoupper(trim($node->value)) === 'Y') {
                $this->use($node);
            }
        }
        foreach (['father' => 'm_marriage_name', 'mother' => 'f_marriage_name'] as $role => $field) {
            $this->addMarriedName($marriage, $field, $family->id, $couple[$role], $marriedNames[$couple[$role]]);
        }
        $this->addEvents($marriage, EventTypes::COUPLE, $family);
        $this->addNotes($marriage, 'm_comment', $family);
        $this->addRest($marriage, 'm_comment', $family);
    }

    /**
     * Some programs write "DIV N" for couples who are not divorced, although the standard does not allow it.
     */
    private function isDenied(GedcomNode $event): bool
    {
        return $event->children === [] && in_array(strtoupper(trim($event->value)), ['N', 'NO'], true);
    }

    /**
     * Takes the name for this marriage, or the first one that is left. Names are usually in the order of the marriages.
     *
     * @param list<GedcomNode> $names
     */
    private function addMarriedName(RecordDraft $marriage, string $field, string $familyId, string $personId, array &$names): void
    {
        foreach ($names as $index => $name) {
            $family = ($name->getValue('_FAMILY') ?: $name->getValue('_FAMS'));
            if ($family !== '' && $family !== $familyId && $this->document->find($family, 'FAM') !== null) {
                continue;
            }
            $this->useAll($name);
            $surname = $name->tag === '_MARNM' && !str_contains($name->value, '/') ? $this->toLine($name->value) : $this->splitName($name)['surname'];
            $this->addNameText($marriage, $field, 'surnames', $surname);
            unset($names[$index]);
            $names = array_values($names);
            return;
        }
    }

    /**
     * Adds the photos of a record, also those at its events.
     *
     * @param list<int|string> $people
     */
    private function addPhotos(array $people, GedcomNode $record): void
    {
        // The last media file, which the next poster belongs to
        $lastMedia = '';
        foreach ($people === [] ? [] : $this->findMedia($record) as $link) {
            $useTag = $link->getValue('_USE');
            $crop = $link->getValue('_CROP');
            $photo = [
                'field' => $useTag === 'media' ? 'media' : 'image',
                'title' => null,
                'description' => null,
                'alternative' => null,
                'crop' => $crop,
            ];
            if ($link->pointer !== '') {
                foreach (['title' => '_TITLE', 'description' => '_CAPTION', 'alternative' => '_ALT'] as $field => $tag) {
                    $photo[$field] = $link->first($tag) === null ? null : $link->getValue($tag);
                }
                $photo['title'] = $photo['title'] === null ? null : mb_strcut($photo['title'], 0, self::MAX_NAME_LENGTH, 'UTF-8');
            }
            foreach ($this->addMedia($link) as $key) {
                $file = ['media' => $key] + $photo;
                if ($useTag === 'poster' && $lastMedia !== '') {
                    $file = ['media' => $key, 'posterOf' => $lastMedia, 'field' => PhotoLoader::POSTER] + $photo;
                    $lastMedia = '';
                } elseif ($useTag === 'media') {
                    $lastMedia = $key;
                }
                $getKey = static fn (array $other): string => $other['media'] . '|' . $other['field'] . '|' . ($other['posterOf'] ?? '');
                foreach ($people as $person) {
                    if (!in_array($getKey($file), array_map($getKey, $this->plan->photos[$person] ?? []), true)) {
                        $this->plan->photos[$person][] = $file;
                    }
                }
            }
        }
    }

    /**
     * @return list<GedcomNode> All lines OBJE of a record
     */
    private function findMedia(GedcomNode $parent): array
    {
        $links = [];
        foreach ($parent->children as $node) {
            if ($node->tag === 'OBJE') {
                $links[] = $node;
            } else {
                array_push($links, ...$this->findMedia($node));
            }
        }

        return $links;
    }

    /**
     * Reads the files of a photo, which may be a record of its own or written directly at the person.
     *
     * @return list<string> Keys of the files
     */
    private function addMedia(GedcomNode $link): array
    {
        $record = $link->pointer === '' ? $link : $this->document->find($link->pointer, 'OBJE');
        $keys = [];
        foreach ($record?->all('FILE') ?? [] as $index => $file) {
            $path = trim($file->value);
            if ($path === '') {
                continue;
            }
            $title = $this->toLine($file->getValue('TITL') ?: $record->getValue('TITL'));
            $notes = array_filter(array_map($this->getNote(...), $record->all('NOTE')), static fn (?string $note): bool => (string)$note !== '');
            // The same photo is often written at several people.
            $key = $link->pointer === '' ? 'path:' . $path . '|' . $title . '|' . implode('|', $notes) : '@' . $link->pointer . '@' . $index;
            $keys[] = $key;
            $this->plan->media[$key] ??= [
                'path' => $path,
                'entry' => '',
                'line' => $file->line,
                'title' => $title,
                'description' => implode("\n\n", $notes),
                'alternative' => $record->getValue('_ALT'),
                'date' => $this->readPhotoDate($record->getValue('_TAKEN') ?: $record->getValue('_DATE') ?: $record->getValue('DATE') ?: $file->getValue('_DATE') ?: $file->getValue('DATE')),
            ];
        }
        if ($keys === []) {
            $this->plan->messages[] = new Message('mediaWithoutFile', $link->line, $this->toLine($record?->getValue('TITL') ?? '@' . $link->pointer . '@'));
        }

        return $keys;
    }

    /**
     * Returns the date like genealogy stores it, for example "24.12.1985" or "ca. 1985", or the text if this is not possible.
     */
    private function readPhotoDate(string $value): string
    {
        $date = $this->dateParser->parse($value);
        $isApproximate = in_array($date?->precision, [DatePrecision::About, DatePrecision::Estimated, DatePrecision::Calculated], true);
        if ($date === null || $date->year === 0 || $date->isJulian || (!$isApproximate && $date->precision !== DatePrecision::Exactly)) {
            return $value;
        }

        return ($isApproximate ? 'ca. ' : '')
            . ($date->day > 0 ? sprintf('%02d.', $date->day) : '')
            . ($date->month > 0 ? sprintf('%02d.', $date->month) : '')
            . $date->year;
    }

    private function addNotes(RecordDraft $draft, string $field, GedcomNode $parent): void
    {
        $draft->addText($field, $this->takeNotes($parent));
    }

    private function takeNotes(GedcomNode $parent): string
    {
        $texts = [];
        foreach ($parent->all('NOTE') as $node) {
            $text = $this->getNote($node);
            if ($text !== null) {
                $this->use($node);
                $texts[] = $text;
            }
        }

        return implode("\n\n", array_filter($texts, static fn (string $text): bool => $text !== ''));
    }

    private function getNote(GedcomNode $node): ?string
    {
        return $node->pointer === '' ? trim($node->value) : $this->document->find($node->pointer, 'NOTE')?->getValue();
    }

    /**
     * Adds everything that was not used to the comment, one line for each entry.
     *
     * @param list<string> $path Tags from the record to this line, if it is not the record itself
     */
    private function addRest(RecordDraft $draft, string $field, GedcomNode $record, array $path = [], string $recordTag = ''): void
    {
        $lines = [];
        $this->collectRest($record, $path, $recordTag ?: $record->tag, $lines);
        if ($lines !== []) {
            $draft->addText($field, implode("\n", $lines), "\n\n");
        }
    }

    /**
     * @param list<string> $path
     * @param list<string> $lines
     */
    private function collectRest(GedcomNode $parent, array $path, string $recordTag, array &$lines): void
    {
        $usedTags = [];
        foreach ($parent->children as $node) {
            // Photos have their own place, see addPhotos().
            if ($node->tag === 'OBJE' || in_array($node->tag, self::IGNORED, true)) {
                continue;
            }
            $nodePath = [...$path, $node->tag];
            if (isset($this->used[spl_object_id($node)])) {
                $usedTags[$node->tag] = true;
                $this->collectRest($node, $nodePath, $recordTag, $lines);
                continue;
            }
            $text = $this->describe($node);
            if ($text === '' || strtolower($text) === (self::REDUNDANT[implode('.', $nodePath)] ?? null)) {
                continue;
            }
            $labels = array_map(fn (string $tag): string => ($this->getLabel)($tag) ?: $tag, $nodePath);
            $lines[] = sprintf('%s: %s (GEDCOM: %s)', implode(', ', $labels), $text, implode('.', $nodePath));

            $key = $recordTag . '.' . implode('.', $nodePath);
            $isRepeated = isset($usedTags[$node->tag]);
            $entry = &$this->plan->withoutField[$key . ($isRepeated ? '+' : '')];
            $entry ??= ['path' => $key, 'tag' => $node->tag, 'isRepeated' => $isRepeated, 'count' => 0, 'line' => $node->line, 'example' => $this->shorten($this->toLine($text), self::MAX_EXAMPLE_LENGTH)];
            $entry['count']++;
            unset($entry);
        }
    }

    /**
     * Returns the text of a line and all lines below it, for example "1880, New York". References are replaced by the
     * name or title of the record.
     */
    private function describe(GedcomNode $node): string
    {
        $text = trim($node->value);
        if ($node->pointer !== '') {
            $text = match ($node->tag) {
                'SOUR' => $this->getSourceText($node),
                'NOTE' => $this->getNote($node) ?? '@' . $node->pointer . '@',
                'REPO' => $this->document->find($node->pointer, 'REPO')?->getValue('NAME') ?: '@' . $node->pointer . '@',
                'FAMC', 'FAMS' => implode(', ', array_map($this->getPersonName(...), $this->findParents($node->pointer))) ?: '@' . $node->pointer . '@',
                default => $this->document->find($node->pointer, 'INDI') === null ? '@' . $node->pointer . '@' : $this->getPersonName($node->pointer),
            };
        }
        $texts = [$text];
        foreach ($node->children as $child) {
            if (!in_array($child->tag, self::IGNORED, true) && $child->tag !== 'OBJE' && !isset($this->used[spl_object_id($child)])) {
                $texts[] = $this->describe($child);
            }
        }

        return implode(', ', array_filter($texts, static fn (string $text): bool => $text !== ''));
    }

    private function getPersonName(string $id): string
    {
        $name = $this->document->find($id, 'INDI')?->getValue('NAME') ?? '';

        return $this->toLine(str_replace('/', ' ', $name)) ?: '@' . $id . '@';
    }

    /**
     * @return list<string>
     */
    private function splitList(string $text): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', $text)), static fn (string $part): bool => $part !== ''));
    }

    private function toLine(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    private function shorten(string $text, int $length): string
    {
        return mb_strlen($text) > $length ? mb_substr($text, 0, $length - 1) . '…' : $text;
    }
}
