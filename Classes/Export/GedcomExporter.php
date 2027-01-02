<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Export;

use KBM\Genealogy\Domain\SourceDetails;
use KBM\Genealogy\Domain\Address;
use KBM\GyGedcom\Gedcom\DateFormatter;
use KBM\GyGedcom\Gedcom\DateParser;
use KBM\GyGedcom\Gedcom\DatePrecision;
use KBM\GyGedcom\Gedcom\GedcomDate;
use KBM\GyGedcom\Gedcom\GedcomNode;
use KBM\GyGedcom\Gedcom\GedcomVersion;
use KBM\GyGedcom\Gedcom\GedcomWriter;
use KBM\GyGedcom\Import\ImportPlanBuilder;
use KBM\GyGedcom\Tree\EventTypes;
use KBM\GyGedcom\Tree\FamilyTree;
use KBM\GyGedcom\Tree\NameTypes;
use KBM\GyGedcom\Tree\WeddingTypes;

/**
 * Converts a family tree to a GEDCOM file
 *
 * Tags with a leading underscore are own extensions, which the standard allows and other programs ignore:
 * _COUNTRY and _REGION are the last parts of the name of a place, because GEDCOM has no fields for them there.
 * _POST is the zip code of a place, as in other German programs. Version 5.5.5 does not allow this tag, because POST exists.
 * Therefore, it is _ZIP there. _FAMILY is the family a married name belongs to.
 * _ALT is the alternative text of a photo and _TAKEN its date. Below the link from a person to a photo, _USE tells that the
 * file is not in the field for photos. _TITLE, _CAPTION, _ALT and _CROP are only there if they differ for this person.
 * Below a source, _LINK is its link, which is also the last line of the note, and "_USE text" tells that the source exists only as
 * text at people. _TYPE below a phone number is "phone" or "mobile". _INUSE is "N" below an address that is not in use,
 * and "Y" at a person whose address is in use, but empty.
 *
 * _LOC is a record for a place, as defined by the German group GEDCOM-L. _CITY, _REGION, _COUNTRY and _LINK are additions to it.
 * _TERM is a record with the long and short form and the comment of a name, title, denomination or profession. "_USE none" tells
 * that nobody uses it, and "_NOBILITY Y" that such a title is one of nobility.
 * Some lines are only there if the normal line is ambiguous: _GIVN, _NPFX and _NSFX are the single parts of a name, _DATE the
 * fields of a date, _SEX the sex, _SORT the position in the list of partners, and _PARENT the text about a foster parent.
 * Below an event or a further name, _TYPE is the key of its type in genealogy. All further names have it, so they are never
 * mistaken for the name at birth, a married name or a nickname. _TEXT is the text of a further wedding, because TYPE already tells
 * whether it is a civil or a church wedding.
 */
final class GedcomExporter
{
    public const PROGRAM = 'GY_GEDCOM';
    /** Reference number of a person: key of the family tree and uid. Most programs keep it, so the person can be recognized later. */
    public const REFERENCE_PATTERN = '/^GY([0-9a-f]{8})-(\d{1,10})$/';
    private const PROGRAM_VERSION = '1.1.0';
    private const MAX_EXAMPLES = 10;
    private const MAX_RELATION_LENGTH = 25;
    private const PHOTO_FOLDER = 'media/';
    /** Orphaned records to choose from, by table. PHP accepts only 1000 fields in a form by default. */
    private const MAX_ORPHANS = 200;
    /** Value of "_USE" in the record of a name, title, denomination or profession nobody uses */
    public const UNUSED = 'none';
    /** Types of the records with details of names, by table */
    public const TERMS = [
        'surnames' => 'surname',
        'givennames' => 'given name',
        'titles' => 'title',
        'namesuffixes' => 'name addition',
        'denomination' => 'denomination',
        'profession' => 'profession',
    ];
    /** Tags of a person that also contain the profession, the education and the life locations, which are no events */
    public const FIELD_TAGS = ['OCCU', 'EDUC', 'RESI'];
    /** Tags whose line contains a text. For all others, the standard allows only the letter "Y" there. */
    public const TEXT_TAGS = [EventTypes::GENERAL_TAG, 'FACT', 'OCCU', 'EDUC', 'CAST', 'DSCR', 'IDNO', 'NATI', 'NCHI', 'NMR', 'PROP', 'SSN'];
    private const IMAGE_FORMATS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'tif', 'tiff', 'svg'];

    private FamilyTree $tree;
    private ExportOptions $options;
    /** @var array<string, Family> */
    private array $families = [];
    /** @var array<int, bool> */
    private array $living = [];
    /** The import ignores this name. */
    private const UNKNOWN_ARCHIVE = '[no name]';

    /** @var array<string, GedcomNode> Records of the used sources by identifier */
    private array $sources = [];
    /** @var array<string, string> Identifiers of sources that exist only as text */
    private array $sourceTexts = [];
    /** @var array<string, GedcomNode> Records of the archives by name */
    private array $archives = [];
    /** @var array<int, GedcomNode> Records of the used places by uid */
    private array $usedLocations = [];
    /** @var array<string, GedcomNode> Records of the countries and regions by name */
    private array $areas = [];
    /** @var array<string, array<int, true>> Uids of the used names by table */
    private array $usedNames = [];
    /** @var array<string, array<int, true>> Uids of orphaned denominations, professions and titles by table */
    private array $unusedNames = [];
    /** @var array<int, GedcomNode> Records of the used files by uid */
    private array $photoRecords = [];
    /** @var array<string, int> Uids of the used files by path */
    private array $files = [];
    /** @var array<int, true> Files that also belong to somebody whose data is not exported completely */
    private array $protectedFiles = [];
    private int $eventCount = 0;
    private int $furtherNameCount = 0;
    private int $sourceDetailCount = 0;
    /** @var array<string, array{count:int, examples:list<string>}> */
    private array $remarks = [];

    public function __construct(
        private readonly FamilyBuilder $familyBuilder,
        private readonly LivingPeopleFinder $livingPeopleFinder,
        private readonly DateFormatter $dateFormatter,
        private readonly GedcomWriter $gedcomWriter,
        private readonly DateParser $dateParser,
        private readonly OrphanFinder $orphanFinder
    ) {
    }

    public function export(FamilyTree $tree, ExportOptions $options, \DateTimeImmutable $now, string $fileName): ExportResult
    {
        $this->tree = $tree;
        $this->options = $options;
        $this->sources = $this->sourceTexts = $this->archives = $this->usedLocations = $this->areas = $this->usedNames = $this->unusedNames = $this->remarks = $this->photoRecords = $this->files = $this->protectedFiles = [];
        $this->eventCount = $this->furtherNameCount = $this->sourceDetailCount = 0;
        $this->living = $this->livingPeopleFinder->find($tree, $options->livingAge, (int)$now->format('Y'));
        // Also those of people who are skipped, because skipping somebody must not reveal anything.
        foreach ($tree->photos as $uid => $photos) {
            if (!isset($tree->people[$uid]) || !$this->isComplete($uid)) {
                $this->protectedFiles += array_fill_keys(array_column($photos, 'file'), true);
            }
        }
        $orphans = $this->buildOrphans();
        $skippedPeople = array_column(array_filter($orphans['person']['items'] ?? [], static fn (array $item): bool => $item['isSkipped']), 'uid');
        if ($skippedPeople !== []) {
            $tree = $this->tree = $tree->withoutPeople($skippedPeople);
            $this->living = array_diff_key($this->living, array_fill_keys($skippedPeople, true));
        }
        ['families' => $this->families, 'otherRelations' => $relations] = $this->familyBuilder->build($tree);
        $this->addLivingRemarks();

        $familyRecords = [];
        foreach ($this->families as $family) {
            $record = $this->buildFamily($family);
            if ($record !== null) {
                $familyRecords[$family->id] = $record;
            }
        }
        $this->families = array_intersect_key($this->families, $familyRecords);
        $personRecords = $this->buildPeople($relations);
        // Before the sources are read, because names can have sources, too.
        $terms = $this->buildTerms();

        $records = [
            $this->buildHeader($now, $fileName),
            $this->buildSubmitter(),
            ...$personRecords,
            ...array_values($familyRecords),
            ...array_values($this->sources),
            ...array_values($this->archives),
            ...array_values($this->photoRecords),
            ...array_values($this->usedLocations),
            ...array_values($this->areas),
            ...$terms,
        ];
        if ($tree->hiddenPeople > 0) {
            $this->remarks['hidden'] = ['count' => $tree->hiddenPeople, 'examples' => []];
        }

        return new ExportResult(
            $this->gedcomWriter->write($records, $options->version),
            [
                'people' => count($personRecords),
                'families' => count($familyRecords),
                'furtherNames' => $this->furtherNameCount,
                'events' => $this->eventCount,
                'places' => count($this->usedLocations),
                'sources' => count($this->sources),
                'sourceDetails' => $this->sourceDetailCount,
                'media' => count($this->files),
                'unusedNames' => array_sum(array_map(count(...), $this->unusedNames)),
            ],
            $this->remarks,
            $this->files,
            array_sum(array_map(static fn (int $uid): int => $tree->files[$uid]['size'], $this->files)),
            array_values($orphans)
        );
    }

    /**
     * Describes the orphaned records and decides which of them are exported.
     *
     * @return array<string, array{table:string, items:non-empty-list<array{uid:int, title:string, info:string, isSkipped:bool}>, uids:string, exported:int, count:int, more:int}> By table
     */
    private function buildOrphans(): array
    {
        $orphans = [];
        foreach ($this->orphanFinder->find($this->tree) as $table => $records) {
            $isPerson = $table === 'person';
            $items = [];
            foreach ($records as $uid => $group) {
                if ($isPerson && !$this->isExported($uid)) {
                    continue;
                }
                $details = $this->tree->nameDetails[$table][$uid] ?? ['long' => '', 'short' => '', 'comment' => ''];
                $forms = array_unique(array_filter([$this->tree->names[$table][$uid] ?? '', $details['long'], $details['short']], static fn (string $text): bool => $text !== ''));
                $items[] = [
                    'uid' => $uid,
                    'title' => $isPerson ? $this->getLabel($uid) : implode(' / ', $forms),
                    'info' => $isPerson ? implode('; ', array_map($this->getLabel(...), $group)) : $this->toLine($details['comment']),
                    'isSkipped' => false,
                ];
            }
            usort($items, static fn (array $left, array $right): int => strnatcasecmp($left['title'], $right['title']) ?: $left['uid'] <=> $right['uid']);
            $shown = array_slice($items, 0, self::MAX_ORPHANS);
            $skipped = array_fill_keys($this->options->skipped[$table] ?? [], true);
            foreach ($shown as $index => $item) {
                $shown[$index]['isSkipped'] = isset($skipped[$item['uid']]);
            }
            $exported = [...array_filter($shown, static fn (array $item): bool => !$item['isSkipped']), ...array_slice($items, self::MAX_ORPHANS)];
            if (!$isPerson && $exported !== []) {
                $this->unusedNames[$table] = array_fill_keys(array_column($exported, 'uid'), true);
            }
            if ($shown !== []) {
                $orphans[$table] = [
                    'table' => $table,
                    'items' => $shown,
                    'uids' => implode(',', array_column($shown, 'uid')),
                    'exported' => count($exported),
                    'count' => count($items),
                    'more' => count($items) - count($shown),
                ];
            }
        }

        return $orphans;
    }

    private function buildHeader(\DateTimeImmutable $now, string $fileName): GedcomNode
    {
        $header = new GedcomNode('HEAD');
        $isV555 = $this->options->version === GedcomVersion::V555;
        $addVersion = function () use ($header, $isV555): void {
            $gedcom = $header->add('GEDC');
            $gedcom->add('VERS', $this->options->version->value);
            $form = $gedcom->add('FORM', 'LINEAGE-LINKED');
            if ($isV555) {
                $form->add('VERS', $this->options->version->value);
            }
            $header->add('CHAR', 'UTF-8');
        };
        // The order is fixed in version 5.5.5.
        if ($isV555) {
            $addVersion();
        }
        $source = $header->add('SOUR', self::PROGRAM);
        $source->add('VERS', self::PROGRAM_VERSION);
        $source->add('NAME', 'gy_gedcom');
        $header->add('DATE', strtoupper($now->format('j M Y')))->add('TIME', $now->format('H:i:s'));
        $header->add('FILE', $fileName);
        $header->add('SUBM', '', 'U1');
        if (!$isV555) {
            $addVersion();
        }

        return $header;
    }

    private function buildSubmitter(): GedcomNode
    {
        $submitter = new GedcomNode('SUBM', '', 'U1');
        $submitter->add('NAME', $this->options->submitter ?: 'Unknown');

        return $submitter;
    }

    /**
     * @param array<int, array<string, mixed>> $relations
     * @return list<GedcomNode>
     */
    private function buildPeople(array $relations): array
    {
        $parentFamilies = $ownFamilies = $relationsByPerson = [];
        foreach ($this->families as $family) {
            foreach ($family->getParents() as $uid) {
                $ownFamilies[$uid][] = $family;
            }
            foreach ($family->children as $uid => $link) {
                $parentFamilies[$uid][] = [$family, $link];
            }
        }
        foreach ($relations as $relation) {
            $relationsByPerson[FamilyTree::getUid($relation['rself'])][] = $relation;
        }

        $records = [];
        foreach ($this->tree->people as $uid => $person) {
            if (!$this->isExported($uid)) {
                continue;
            }
            foreach (['mother', 'father'] as $role) {
                $parent = FamilyTree::getUid($person[$role]);
                if ($parent > 0 && !isset($this->tree->people[$parent])) {
                    $this->addRemark('missingParent', $this->getLabel($uid));
                }
            }
            $record = new GedcomNode('INDI', '', 'I' . $uid);
            $this->addNames($record, $person, $ownFamilies[$uid] ?? []);
            $sex = $record->add('SEX', $this->getSex((string)$person['gender'], $uid));
            if ($person['gender'] === 'd' && $sex->value !== 'X') {
                $sex->add('_SEX', 'X');
            }
            if ($this->isComplete($uid)) {
                $this->addDetails($record, $person);
            }

            // The family of birth comes first, most programs use the first one.
            $links = $parentFamilies[$uid] ?? [];
            usort($links, static fn (array $a, array $b): int => ($b[1]['kind'] === 'birth') <=> ($a[1]['kind'] === 'birth'));
            foreach ($links as [$family, $link]) {
                $node = $record->add('FAMC', '', $family->id);
                if ($link['kind'] !== 'birth') {
                    $node->add('PEDI', $link['kind']);
                }
                if ($link['note'] !== '' && $this->isComplete($uid)) {
                    $node->add('NOTE', $link['note']);
                }
                foreach ($this->isComplete($uid) ? $link['comments'] ?? [] : [] as $parent => $comment) {
                    if ($this->isComplete($parent)) {
                        $node->add('_PARENT', '', 'I' . $parent)->add('NOTE', $comment);
                    }
                }
            }

            $positions = $this->findPositions($uid, $ownFamilies[$uid] ?? []);
            foreach ($ownFamilies[$uid] ?? [] as $family) {
                $node = $record->add('FAMS', '', $family->id);
                if (isset($positions[$family->id])) {
                    $node->add('_SORT', (string)$positions[$family->id]);
                }
            }
            foreach ($relationsByPerson[$uid] ?? [] as $relation) {
                $this->addRelation($record, $relation);
            }
            if ($this->isComplete($uid)) {
                $this->addPersonSources($record, $person);
                $this->addText($record, 'NOTE', $person['comment']);
                $this->addPhotos($record, $uid);
            }
            if ($this->options->treeKey !== '') {
                $record->add('REFN', 'GY' . $this->options->treeKey . '-' . $uid)->add('TYPE', self::PROGRAM);
            }
            $records[] = $record;
        }

        return $records;
    }

    /**
     * @param array<string, mixed> $person
     * @param list<Family> $families
     */
    private function addNames(GedcomNode $record, array $person, array $families): void
    {
        $uid = (int)$person['uid'];
        $givenNames = $this->useNames('givennames', $this->tree->getLinkedUids('first_name', 'givennames', $uid));
        $given = implode(' ', $givenNames);
        $surname = $this->useNames('surnames', [FamilyTree::getUid($person['birth_name'])])[0] ?? '';
        $titles = $this->tree->getLinkedUids('title', 'titles', $uid);
        $isNobility = fn (int $title): bool => $this->tree->nameDetails['titles'][$title]['isNobility'] ?? false;
        $nobilityTitles = $this->useNames('titles', array_filter($titles, $isNobility));
        $prefixes = $this->useNames('titles', array_filter($titles, static fn (int $title): bool => !$isNobility($title)));
        $suffixes = $this->useNames('namesuffixes', $this->tree->getLinkedUids('name_suffix', 'namesuffixes', $uid));

        $fullName = $this->join(' ', ...$prefixes, ...[$this->cleanName($given), $surname === '' ? '' : '/' . $this->cleanName($surname) . '/'], ...$suffixes);
        $nickname = trim((string)$person['nickname']);
        $sources = $this->isComplete($uid) ? FamilyTree::getUids($person['birth_name_source'] ?? '') : [];
        if ($fullName !== '' || $nickname !== '' || $sources !== []) {
            $name = $record->add('NAME', $fullName);
            // Several titles are separated by commas here, but not in the full name.
            foreach (['NPFX' => implode(', ', $prefixes), 'GIVN' => $given, 'SURN' => $surname, 'NSFX' => implode(', ', $suffixes), 'NICK' => $nickname] as $tag => $part) {
                $this->addText($name, $tag, $part);
            }
            // Only one of the given names is allowed here (GEDCOM-L).
            $callName = trim((string)($person['call_name'] ?? ''));
            if ($callName !== '' && in_array($callName, $givenNames, true)) {
                $name->add('_RUFNAME', $callName);
            }
            foreach (['_NPFX' => [$prefixes, '/,/'], '_GIVN' => [$givenNames, '/[\s,]/u'], '_NSFX' => [$suffixes, '/,/']] as $tag => [$parts, $separator]) {
                // The parts can not be recognized in the text if one of them contains the separator.
                foreach (preg_grep($separator, $parts) === [] ? [] : $parts as $part) {
                    $name->add($tag, $part);
                }
            }
            if ($sources !== []) {
                $this->addSources($name, 'person', $uid, SourceDetails::NAME, $person['birth_name_source']);
            }
        }

        $marriages = array_values(array_filter($families, static fn (Family $family): bool => $family->marriage !== null));
        foreach ($marriages as $family) {
            $field = $family->husband === $uid ? 'm_marriage_name' : 'f_marriage_name';
            $marriedName = $this->useNames('surnames', [FamilyTree::getUid($family->marriage[$field] ?? '')])[0] ?? '';
            if ($marriedName === '') {
                continue;
            }
            $name = $record->add('NAME', $this->join(' ', $this->cleanName($given), '/' . $this->cleanName($marriedName) . '/'));
            $name->add('TYPE', 'married');
            $this->addText($name, 'GIVN', $given);
            $name->add('SURN', $marriedName);
            if (count($marriages) > 1) {
                $name->add('_FAMILY', $family->id);
            }
        }
        $this->addFurtherNames($record, $uid);
        foreach ($nobilityTitles as $title) {
            $record->add('TITL', $title);
        }
    }

    /**
     * Adds for example an alias or the name of a farm.
     */
    private function addFurtherNames(GedcomNode $record, int $uid): void
    {
        $types = $this->tree->nameTypes;
        foreach ($this->tree->furtherNames[$uid] ?? [] as $row) {
            $given = $this->toLine((string)$row['given_names']);
            $surname = $this->toLine((string)$row['surname']);
            $type = (string)$row['name_type'] ?: NameTypes::OTHER;
            $name = $record->add('NAME', $this->join(' ', $this->cleanName($given), $surname === '' ? '' : '/' . $this->cleanName($surname) . '/'));
            $name->add('TYPE', $types->getValue($type));
            $name->add('_TYPE', $type);
            $this->addText($name, 'GIVN', $given);
            $this->addText($name, 'SURN', $surname);
            // Of living people, only the names are exported.
            if ($this->isComplete($uid)) {
                $this->addSources($name, 'furthername', (int)$row['uid'], '', $row['name_source']);
                $this->addText($name, 'NOTE', $row['comment']);
            }
            $this->furtherNameCount++;
        }
    }

    /**
     * Returns the texts of names, titles and similar records and notes that they need a record with their details.
     *
     * @param array<int> $uids
     * @return list<string>
     */
    private function useNames(string $table, array $uids): array
    {
        $texts = [];
        foreach ($uids as $uid) {
            $text = $this->toLine($this->tree->names[$table][$uid] ?? '');
            if ($text !== '') {
                $this->usedNames[$table][$uid] = true;
                $texts[] = $text;
            }
        }

        return $texts;
    }

    /**
     * Records with everything that does not fit into the line of a name, title, denomination or profession
     *
     * @return list<GedcomNode>
     */
    private function buildTerms(): array
    {
        $terms = $isUsed = [];
        foreach ([$this->usedNames, $this->unusedNames] as $isUnused => $namesByTable) {
            foreach ($namesByTable as $table => $uids) {
                foreach (array_keys($uids) as $uid) {
                    $details = $this->tree->nameDetails[$table][$uid] ?? null;
                    if ($details === null) {
                        continue;
                    }
                    $text = $this->toLine($this->tree->names[$table][$uid]);
                    $key = $table . '|' . $text;
                    if (!$isUnused) {
                        $isUsed[$key] = true;
                    }
                    ['long' => $long, 'short' => $short, 'comment' => $comment, 'source' => $source] = $details + ['source' => 0];
                    // This is what the import would create without the record.
                    $isDefault = $long === $text && $short === (in_array($table, ['titles', 'namesuffixes'], true) ? $text : '');
                    if ($comment === '' && $source === 0 && $isDefault && isset($isUsed[$key])) {
                        continue;
                    }
                    // The same text may exist several times.
                    $terms[$key] ??= [
                        'type' => self::TERMS[$table], 'text' => $text, 'long' => $long, 'short' => $short, 'comments' => [], 'sources' => [],
                        'isUnused' => !isset($isUsed[$key]), 'isNobility' => $details['isNobility'],
                    ];
                    $terms[$key]['comments'][$comment] = $comment;
                    $terms[$key]['sources'][$source] = $source;
                }
            }
        }

        $records = [];
        foreach (array_values($terms) as $index => $term) {
            $records[] = $record = new GedcomNode('_TERM', '', 'T' . ($index + 1));
            $record->add('TYPE', $term['type']);
            $record->add('NAME', $term['text']);
            $this->addText($record, '_LONG', $term['long']);
            $this->addText($record, '_SHORT', $term['short']);
            $this->addText($record, 'NOTE', $this->join("\n", ...array_values($term['comments'])));
            foreach (array_filter($term['sources']) as $source) {
                $this->addSource($record, $source);
            }
            if ($term['isUnused']) {
                $record->add('_USE', self::UNUSED);
                if ($term['isNobility']) {
                    $record->add('_NOBILITY', 'Y');
                }
            }
        }

        return $records;
    }

    /**
     * Returns the positions of the marriages in the list of partners if they are not in the order of the families.
     *
     * @param list<Family> $families
     * @return array<string, int> By identifier of the family
     */
    private function findPositions(int $uid, array $families): array
    {
        $sorting = [];
        foreach ($families as $family) {
            if ($family->marriage !== null) {
                $sorting[$family->id] = (int)($family->marriage[FamilyTree::getUid($family->marriage['self']) === $uid ? 'sorting_self' : 'sorting_spouse'] ?? 0);
            }
        }
        $sorted = $sorting;
        asort($sorted);

        return array_keys($sorted) === array_keys($sorting) ? [] : array_combine(array_keys($sorted), range(1, count($sorted)));
    }

    /**
     * @param array<string, mixed> $person
     */
    private function addDetails(GedcomNode $record, array $person): void
    {
        $label = $this->getLabel((int)$person['uid']);
        foreach (['birth' => 'BIRT', 'baptism' => 'CHR', 'death' => 'DEAT', 'burial' => 'BURI'] as $event => $tag) {
            $node = $this->buildEvent($tag, $person, $event, $label);
            if ($event === 'death') {
                $this->addText($node, 'CAUS', $person['death_reason']);
                if ((int)($person['deceased'] ?? 0) === 1 && (int)$person['death_year'] === 0) {
                    $node->value = 'Y';
                }
            }
            if ($node->children !== [] || $node->value !== '') {
                $record->children[] = $node;
            }
        }
        foreach ($this->useNames('profession', FamilyTree::getUids($person['profession'])) as $profession) {
            $record->add('OCCU', $profession);
        }
        $this->addText($record, 'RELI', $this->useNames('denomination', [FamilyTree::getUid($person['denomination'])])[0] ?? '');
        $this->addText($record, 'EDUC', $person['education']);
        $this->addResidences($record, $person);
        $this->addEvents($record, EventTypes::PERSON, (int)$person['uid'], $label);
    }

    /**
     * Adds everything that has no fields of its own, for example an emigration.
     */
    private function addEvents(GedcomNode $record, string $kind, int $uid, string $label): void
    {
        $types = $this->tree->eventTypes;
        foreach ($this->tree->events[$kind][$uid] ?? [] as $event) {
            $type = (string)$event['event_type'] ?: EventTypes::OTHER;
            $wedding = $kind === EventTypes::COUPLE ? WeddingTypes::findByEventType($type) : null;
            $tag = $wedding === null ? $types->getTag($kind, $type) : WeddingTypes::TAG;
            $text = $this->toLine((string)$event['event_text']);
            if ($type === Address::RESIDENCE && $text !== '' && !$this->options->withContacts && isset($this->living[$uid])) {
                // It is the street of a former address.
                $text = '';
                $this->addRemark('contacts');
            }
            $details = $this->buildEvent($tag, $event, 'event', $label)->children;
            $isText = in_array($tag, self::TEXT_TAGS, true);
            $isConfirmed = !$isText && array_filter($details, static fn (GedcomNode $node): bool => in_array($node->tag, ['DATE', 'PLAC'], true)) === [];

            $node = $record->add($tag, $isText ? $text : ($isConfirmed ? 'Y' : ''));
            if ($tag === EventTypes::GENERAL_TAG) {
                $name = $type === EventTypes::OTHER ? $this->toLine((string)$event['event_name']) : '';
                $node->add('TYPE', $name ?: $types->getValue($kind, $type));
            } elseif ($wedding !== null) {
                $node->add('TYPE', WeddingTypes::getValue($wedding));
                $this->addText($node, '_TEXT', $text);
            } elseif (!$isText) {
                $this->addText($node, 'TYPE', $text);
            }
            // Without it, the import could take the event for a field of the person or the main wedding, or for another type.
            if (
                $details === []
                || in_array($tag, [EventTypes::GENERAL_TAG, ...self::FIELD_TAGS], true)
                || !in_array($tag, ImportPlanBuilder::EVENT_TAGS[$kind], true)
                || $types->findByTag($kind, $tag) !== $type
            ) {
                $node->add('_TYPE', $type);
            }
            array_push($node->children, ...$details);
            $this->addText($node, 'NOTE', $event['comment']);
            $this->eventCount++;
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function buildEvent(string $tag, array $row, string $event, string $label): GedcomNode
    {
        $node = new GedcomNode($tag);
        $value = static fn (string $part): int => (int)$row[$event . '_' . $part];
        $precision = DatePrecision::tryFrom($value('precision')) ?? DatePrecision::Exactly;
        $fields = array_map($value, ['day', 'month', 'year', 'day_two', 'month_two', 'year_two']);
        $date = $this->dateFormatter->format(new GedcomDate($precision, ...$fields));
        if ($date !== '') {
            $dateNode = $node->add('DATE', $date);
            $parsed = $this->dateParser->parse($date);
            if ($parsed === null || [$parsed->precision, $parsed->day, $parsed->month, $parsed->year, $parsed->dayTwo, $parsed->monthTwo, $parsed->yearTwo] !== [$precision, ...$fields]) {
                $dateNode->add('_DATE', vsprintf('%d %d.%d.%d %d.%d.%d', [$precision->value, ...$fields]));
            }
            if ($precision === DatePrecision::Between && $value('year') > 0 && $value('year_two') === 0) {
                $this->addRemark('between', $label . ': ' . $date);
            }
        }
        $this->addPlace($node, FamilyTree::getUid($row[$event . '_location']));
        [$table, $fact] = match ($event) {
            'event' => ['event', ''],
            'marriage', 'divorce' => ['marriage', $event],
            default => ['person', $event],
        };
        $this->addSources($node, $table, (int)$row['uid'], $fact, $row[$event . '_source']);

        return $node;
    }

    /**
     * @param array<string, mixed> $location
     */
    private function getPlaceName(array $location): string
    {
        return $this->join(', ', $location['city'], $location['region_name'], $location['city'] === $location['country_name'] ? '' : $location['country_name']);
    }

    private function addPlace(GedcomNode $node, int $uid): void
    {
        $location = $this->tree->locations[$uid] ?? null;
        // A place may be only a country.
        $name = $location === null ? '' : $this->getPlaceName($location);
        if ($name === '') {
            return;
        }
        $place = $node->add('PLAC', $name);
        $this->addMap($place, $location);
        $this->addText($place, $this->options->version === GedcomVersion::V555 ? '_ZIP' : '_POST', $this->getZip($location));
        $this->addText($place, '_REGION', $location['region_name']);
        $this->addText($place, '_COUNTRY', $location['country_name']);
        $this->addText($place, 'NOTE', $this->join("\n", $location['lo_comment'], $location['location_link']));
        $this->addPlaceRecord($place, $uid, $name);
    }

    /**
     * @param array<string, mixed> $location
     */
    private function addMap(GedcomNode $node, array $location, string $tag = 'MAP'): void
    {
        $latitude = str_replace(',', '.', trim((string)$location['latitude']));
        $longitude = str_replace(',', '.', trim((string)$location['longitude']));
        if (is_numeric($latitude) && is_numeric($longitude)) {
            $map = $node->add($tag);
            $map->add('LATI', ((float)$latitude < 0 ? 'S' : 'N') . ltrim($latitude, '+-'));
            $map->add('LONG', ((float)$longitude < 0 ? 'W' : 'E') . ltrim($longitude, '+-'));
        }
    }

    /**
     * Adds a link to the record of the place. It contains every field, so different places are never mixed up.
     */
    private function addPlaceRecord(GedcomNode $node, int $uid, string $name): void
    {
        $node->add('_LOC', '', 'P' . $uid);
        if (isset($this->usedLocations[$uid])) {
            return;
        }
        $location = $this->tree->locations[$uid];
        $this->usedLocations[$uid] = $record = new GedcomNode('_LOC', '', 'P' . $uid);
        $record->add('NAME', $name);
        $this->addText($record, $this->options->version === GedcomVersion::V555 ? '_ZIP' : '_POST', $this->getZip($location));
        $this->addMap($record, $location);
        $latitude = trim((string)$location['latitude']);
        $longitude = trim((string)$location['longitude']);
        if (preg_grep('/^-?\d{1,3}(\.\d+)?$/D', [$latitude, $longitude]) !== [$latitude, $longitude]) {
            $this->addText($record, '_LATI', $latitude);
            $this->addText($record, '_LONG', $longitude);
        }
        $this->addText($record, '_CITY', $location['city']);
        $this->addText($record, '_REGION', $location['region_name']);
        $this->addText($record, '_COUNTRY', $location['country_name']);
        $this->addText($record, 'NOTE', $location['lo_comment']);
        $this->addText($record, '_LINK', $location['location_link']);
        // The column is missing until the database is updated.
        $this->addSource($record, FamilyTree::getUid($location['lo_source'] ?? ''));
        if (trim((string)$location['city']) !== '') {
            $this->addArea($record, (string)$location['region_name'], (string)$location['country_name']);
        }
    }

    /**
     * Connects a place with its region, and the region with its country, so other programs know which part of the name is what.
     */
    private function addArea(GedcomNode $record, string $region, string $country): void
    {
        $name = $this->join(', ', $region, $country);
        if ($name === '') {
            return;
        }
        $area = $this->areas[$region . '|' . $country] ?? null;
        if ($area === null) {
            $this->areas[$region . '|' . $country] = $area = new GedcomNode('_LOC', '', 'PA' . (count($this->areas) + 1));
            $area->add('NAME', $region !== '' ? $region : $country);
            $area->add('TYPE', $region !== '' ? 'Region' : 'Country');
            $this->addText($area, '_REGION', $region);
            $this->addText($area, '_COUNTRY', $country);
            if ($region !== '') {
                $this->addArea($area, '', $country);
            }
        }
        $record->add('_LOC', '', $area->id)->add('TYPE', 'POLI');
    }

    /**
     * Adds a link to every source of a record. A source with several details has a link for each of them.
     *
     * @param string $table "person", "marriage", "event" or "furthername"
     * @param string $fact See {@see SourceDetails}
     * @param mixed $list Uids of the sources
     */
    private function addSources(GedcomNode $node, string $table, int $uid, string $fact, mixed $list): void
    {
        $details = [];
        foreach ($this->tree->getSourceDetails($table, $uid, $fact) as $row) {
            $details[(int)$row['source']][] = $row;
        }
        foreach (array_unique([...FamilyTree::getUids($list), ...array_keys($details)]) as $source) {
            foreach ($details[$source] ?? [null] as $row) {
                $link = $this->addSource($node, $source);
                if ($link === null || $row === null) {
                    continue;
                }
                $this->addText($link, 'PAGE', $this->toLine((string)$row['page']));
                if (trim((string)$row['quote']) !== '') {
                    $link->add('DATA')->add('TEXT', trim((string)$row['quote']));
                }
                $this->addText($link, 'NOTE', $this->join("\n", $row['comment'], $row['source_link']));
                $this->addText($link, '_LINK', $row['source_link']);
                $this->sourceDetailCount++;
            }
        }
    }

    private function addSource(GedcomNode $node, int $uid): ?GedcomNode
    {
        $source = $this->tree->sources[$uid] ?? null;
        if ($source === null) {
            return null;
        }
        $id = 'S' . $uid;
        if (!isset($this->sources[$id])) {
            $this->sources[$id] = new GedcomNode('SOUR', '', $id);
            $this->addText($this->sources[$id], 'TITL', $source['source']);
            // The columns are missing until the database is updated.
            $this->addText($this->sources[$id], 'AUTH', $source['author'] ?? '');
            $this->addText($this->sources[$id], 'PUBL', $source['publication'] ?? '');
            $this->addArchive($this->sources[$id], trim((string)($source['archive'] ?? '')), trim((string)($source['call_number'] ?? '')));
            $this->addText($this->sources[$id], 'NOTE', $this->join("\n", $source['s_comment'], $source['source_link']));
            $this->addText($this->sources[$id], '_LINK', $source['source_link']);
        }

        return $node->add('SOUR', '', $id);
    }

    /**
     * An archive always needs a record with a name, even if only the call number is known.
     */
    private function addArchive(GedcomNode $source, string $name, string $callNumber): void
    {
        if ($name === '' && $callNumber === '') {
            return;
        }
        $name = $name ?: self::UNKNOWN_ARCHIVE;
        if (!isset($this->archives[$name])) {
            $this->archives[$name] = new GedcomNode('REPO', '', 'R' . (count($this->archives) + 1));
            $this->archives[$name]->add('NAME', $name);
        }
        $this->addText($source->add('REPO', '', $this->archives[$name]->id), 'CALN', $callNumber);
    }

    private function addPhotos(GedcomNode $record, int $uid): void
    {
        $photos = $this->tree->photos[$uid] ?? [];
        if ($photos !== [] && !$this->options->withPhotos) {
            $this->addRemark('files', $this->getLabel($uid), count($photos));
            return;
        }
        $media = [];
        foreach ($photos as $photo) {
            // A poster belongs to the media file before it.
            if (isset($photo['posterOf']) && !isset($media[$photo['posterOf']])) {
                continue;
            }
            $file = $this->tree->files[$photo['file']];
            $example = $this->getLabel($uid) . ': ' . ($file['name'] ?: '?');
            if (isset($this->protectedFiles[$photo['file']])) {
                $this->addRemark('protectedFiles', $example);
                continue;
            }
            if (!$file['isAvailable']) {
                $this->addRemark('missingFiles', $example);
                continue;
            }
            $this->photoRecords[$photo['file']] ??= $this->buildPhoto($photo['file']);
            $link = $record->add('OBJE', '', 'O' . $photo['file']);
            if ($photo['field'] !== 'image') {
                $link->add('_USE', $photo['field']);
                $media[$photo['uid']] = true;
            }
            foreach (['title' => '_TITLE', 'description' => '_CAPTION', 'alternative' => '_ALT'] as $key => $tag) {
                if ($photo[$key] !== null && trim($photo[$key]) !== $file[$key]) {
                    $link->add($tag, trim($photo[$key]));
                }
            }
            if ($this->isCropped($photo['crop'])) {
                $link->add('_CROP', $photo['crop']);
            }
        }
    }

    private function buildPhoto(int $uid): GedcomNode
    {
        $file = $this->tree->files[$uid];
        $path = $this->createPath($file['name']);
        $this->files[$path] = $uid;

        $record = new GedcomNode('OBJE', '', 'O' . $uid);
        $node = $record->add('FILE', $path);
        $format = $node->add('FORM', $this->options->version === GedcomVersion::V555 ? strtoupper($file['extension']) : $file['extension']);
        if (in_array($file['extension'], self::IMAGE_FORMATS, true)) {
            $format->add('TYPE', 'photo');
        }
        $this->addText($node, 'TITL', $file['title']);
        $this->addText($record, 'NOTE', $file['description']);
        $this->addText($record, '_ALT', $file['alternative']);
        $this->addText($record, '_TAKEN', $this->formatPhotoDate($file['date']));

        return $record;
    }

    /**
     * Files from different folders may have the same name. Windows also makes no difference between "a.jpg" and "A.JPG".
     */
    private function createPath(string $name): string
    {
        $used = array_change_key_case($this->files);
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $base = pathinfo($name, PATHINFO_FILENAME);
        $path = self::PHOTO_FOLDER . $name;
        for ($number = 2; isset($used[strtolower($path)]); $number++) {
            $path = self::PHOTO_FOLDER . $base . '-' . $number . ($extension === '' ? '' : '.' . $extension);
        }

        return $path;
    }

    /**
     * Converts "24.12.1985", "12.1985", "1985" or "ca. 1985".
     */
    private function formatPhotoDate(string $date): string
    {
        if (preg_match('/^(ca\. )?(?:(?:(\d{2})\.)?(\d{2})\.)?(\d{4})$/', $date, $matches) !== 1) {
            return $date;
        }

        return $this->dateFormatter->format(new GedcomDate(
            $matches[1] === '' ? DatePrecision::Exactly : DatePrecision::About,
            (int)$matches[2],
            (int)$matches[3],
            (int)$matches[4]
        ));
    }

    /**
     * TYPO3 also saves settings if nothing is cut off.
     */
    private function isCropped(string $crop): bool
    {
        foreach ((array)json_decode($crop, true) as $variant) {
            $area = array_map(floatval(...), array_filter((array)($variant['cropArea'] ?? []), is_numeric(...))) + ['x' => 0.0, 'y' => 0.0, 'width' => 1.0, 'height' => 1.0];
            if ($area['x'] > 0 || $area['y'] > 0 || $area['width'] < 1 || $area['height'] < 1 || !empty($variant['focusArea'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sources without an own record. Version 5.5.5 does not allow them as text at the person.
     *
     * @param array<string, mixed> $person
     */
    private function addPersonSources(GedcomNode $record, array $person): void
    {
        $text = trim((string)$person['source_general']);
        if ($text === '') {
            return;
        }
        $id = $this->sourceTexts[$text] ??= 'ST' . (count($this->sourceTexts) + 1);
        if (!isset($this->sources[$id])) {
            $this->sources[$id] = new GedcomNode('SOUR', '', $id);
            $this->sources[$id]->add('TITL', $text);
            $this->sources[$id]->add('_USE', 'text');
        }
        $record->add('SOUR', '', $id);
    }

    /**
     * The address, phone numbers and the email address. Former addresses are events.
     *
     * @param array<string, mixed> $person
     */
    private function addResidences(GedcomNode $record, array $person): void
    {
        $uid = (int)$person['uid'];
        $cityUid = FamilyTree::getUid($person['city']);
        $city = $this->tree->locations[$cityUid] ?? null;
        $contact = new GedcomNode('RESI');
        // The address can have a zip code of its own, because a city can have many of them.
        $zip = $this->toLine((string)$person['address_zip']) ?: ($city === null ? '' : $this->getZip($city));
        $text = $this->join("\n", $person['address'], $this->join(' ', $zip, $city === null ? '' : (trim((string)$city['city']) ?: trim((string)$city['region_name']) ?: $city['country_name'])));
        if ($text !== '') {
            if ($this->options->withContacts || !isset($this->living[$uid])) {
                // Many programs only show the place, not the address.
                $this->addPlace($contact, $cityUid);
                if ((int)$person['address_in_use'] === 1) {
                    $contact->add('TYPE', 'current address');
                } else {
                    // Without it, the import would take the address for a former one, which is an event.
                    $contact->add('_INUSE', 'N');
                }
                $address = $contact->add('ADDR', $text);
                if ($city !== null) {
                    $this->addText($address, 'CITY', $city['city']);
                    $this->addText($address, 'STAE', $city['region_name']);
                }
                $this->addText($address, 'POST', $zip);
                if ($city !== null) {
                    $this->addText($address, 'CTRY', $city['country_name']);
                    $this->addPlaceRecord($address, $cityUid, $this->getPlaceName($city));
                }
                // The standard knows coordinates only for places.
                $this->addMap($address, ['latitude' => $person['address_latitude'], 'longitude' => $person['address_longitude']], '_MAP');
            } else {
                $this->addRemark('contacts');
            }
        } elseif ((int)$person['address_in_use'] === 1 && ($this->options->withContacts || !isset($this->living[$uid]))) {
            $record->add('_INUSE', 'Y');
        }
        foreach (['phone' => 'PHON', 'mobile' => 'PHON', 'email' => 'EMAIL'] as $field => $tag) {
            if (trim((string)$person[$field]) === '') {
                continue;
            }
            if ($this->options->withContacts) {
                $node = $contact->add($tag, trim((string)$person[$field]));
                if ($tag === 'PHON') {
                    $node->add('_TYPE', $field);
                }
            } else {
                $this->addRemark('contacts');
            }
        }

        if ($contact->children !== []) {
            $record->children[] = $contact;
        }
    }

    /**
     * @param array<string, mixed> $relation
     */
    private function addRelation(GedcomNode $record, array $relation): void
    {
        $other = FamilyTree::getUid($relation['relation']);
        if (!$this->isExported($other)) {
            return;
        }
        $comment = trim((string)$relation['r_comment']);
        $isShort = $comment !== '' && mb_strlen($comment) <= self::MAX_RELATION_LENGTH && !str_contains($comment, "\n");
        $isPublic = $this->isComplete((int)substr($record->id, 1)) && $this->isComplete($other);
        $node = $record->add('ASSO', '', 'I' . $other);
        $node->add('RELA', $isShort && $isPublic ? $comment : 'related');
        if (!$isShort && $isPublic) {
            $this->addText($node, 'NOTE', $comment);
        }
    }

    /**
     * Returns null if nothing is left of the family because living people are missing.
     */
    private function buildFamily(Family $family): ?GedcomNode
    {
        $record = new GedcomNode('FAM', '', $family->id);
        foreach (['HUSB' => $family->husband, 'WIFE' => $family->wife] as $tag => $uid) {
            if ($uid > 0 && $this->isExported($uid)) {
                $record->add($tag, '', 'I' . $uid);
            }
        }
        foreach (array_keys($family->children) as $uid) {
            if ($this->isExported($uid)) {
                $record->add('CHIL', '', 'I' . $uid);
            }
        }
        if (count($record->children) < 2) {
            return null;
        }

        if ($family->marriage === null && count($record->all('HUSB', 'WIFE')) === 2) {
            // Nothing tells whether the parents were a couple.
            $record->add('_STAT', 'UNKNOWN');
        }
        if ($family->marriage !== null && array_filter($family->getParents(), $this->isComplete(...)) === $family->getParents()) {
            $this->addMarriage($record, $family);
        }

        return $record;
    }

    private function addMarriage(GedcomNode $record, Family $family): void
    {
        $marriage = $family->marriage;
        $label = implode(' – ', array_map($this->getLabel(...), $family->getParents()));
        $isMarried = (int)$marriage['married'] === 1;
        if (!$isMarried) {
            $record->add('_STAT', 'NOT MARRIED');
        }
        foreach (['marriage' => 'MARR', 'divorce' => 'DIV'] as $event => $tag) {
            $isConfirmed = $event === 'marriage' ? $isMarried : (int)$marriage['divorced'] === 1;
            $node = $this->buildEvent($tag, $marriage, $event, $label);
            if ($node->children === []) {
                // Without date and place, the letter Y tells that the event took place.
                $node = $isConfirmed ? new GedcomNode($tag, 'Y') : null;
            } elseif ($event === 'marriage' && !$isMarried) {
                $partnership = new GedcomNode('EVEN');
                $partnership->add('TYPE', 'Partnership');
                array_push($partnership->children, ...$node->children);
                $node = $partnership;
            }
            $type = $event === 'marriage' && $isMarried ? WeddingTypes::getValue((string)($marriage['marriage_type'] ?? '')) : '';
            if ($type !== '') {
                array_unshift($node->children, new GedcomNode('TYPE', $type));
            }
            if ($node !== null) {
                $record->children[] = $node;
            }
        }
        $this->addEvents($record, EventTypes::COUPLE, (int)$marriage['uid'], $label);
        $this->addText($record, 'NOTE', $marriage['m_comment']);
    }

    private function getSex(string $gender, int $uid): string
    {
        if ($gender === 'd') {
            if ($this->options->version === GedcomVersion::V555) {
                return 'X';
            }
            $this->addRemark('diverse', $this->getLabel($uid));
        }

        return ['f' => 'F', 'm' => 'M'][$gender] ?? 'U';
    }

    private function isExported(int $uid): bool
    {
        return isset($this->tree->people[$uid])
            && ($this->options->livingPeople !== LivingPeople::LeaveOut || !isset($this->living[$uid]));
    }

    /**
     * Returns whether all data of the person may be exported, not only the name.
     */
    private function isComplete(int $uid): bool
    {
        return isset($this->tree->people[$uid])
            && ($this->options->livingPeople === LivingPeople::Complete || !isset($this->living[$uid]));
    }

    private function addLivingRemarks(): void
    {
        foreach (array_keys($this->living) as $uid) {
            $this->addRemark('living.' . $this->options->livingPeople->value);
        }
        foreach (array_keys($this->living, false, true) as $uid) {
            $this->addRemark('unknownAge', $this->getLabel($uid));
        }
    }

    private function addRemark(string $key, string $example = '', int $count = 1): void
    {
        $this->remarks[$key] ??= ['count' => 0, 'examples' => []];
        $this->remarks[$key]['count'] += $count;
        if ($example !== '' && count($this->remarks[$key]['examples']) < self::MAX_EXAMPLES) {
            $this->remarks[$key]['examples'][] = $example;
        }
    }

    private function getLabel(int $uid): string
    {
        return (string)($this->tree->people[$uid]['label_name'] ?? '') ?: '#' . $uid;
    }

    /**
     * @param array<string, mixed> $location
     */
    private function getZip(array $location): string
    {
        return (int)$location['zip'] > 0 ? (string)$location['zip'] : '';
    }

    /**
     * Slashes enclose the surname in GEDCOM files, so a name can not contain them.
     */
    private function cleanName(string $name): string
    {
        return $this->toLine(str_replace('/', '-', $name));
    }

    private function toLine(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    private function addText(GedcomNode $node, string $tag, mixed $text): void
    {
        $text = trim((string)$text);
        if ($text !== '') {
            $node->add($tag, $text);
        }
    }

    private function join(string $separator, mixed ...$parts): string
    {
        return implode($separator, array_filter(
            array_map(static fn (mixed $part): string => trim((string)$part), $parts),
            static fn (string $part): bool => $part !== ''
        ));
    }
}
