<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

use KBM\Genealogy\Domain\Address;
use KBM\Genealogy\Domain\SourceDetails;
use KBM\Genealogy\Service\EventTypeService;
use KBM\GyGedcom\Gedcom\Message;
use KBM\GyGedcom\Import\ImportPlan;
use KBM\GyGedcom\Import\ImportPlanBuilder;
use KBM\GyGedcom\Import\ImportWriter;
use KBM\GyGedcom\Import\PhotoMatcher;
use KBM\GyGedcom\Import\RecordDraft;
use KBM\GyGedcom\Tree\EventTypes;
use KBM\GyGedcom\Tree\FamilyTree;
use KBM\GyGedcom\Tree\NameTypes;
use KBM\GyGedcom\Tree\PhotoLoader;

/**
 * Finds what the file knows about people who are already in the family tree
 *
 * Data that is missing in the file or less exact there is no change, because a merge never deletes anything.
 */
final class RecordComparer
{
    private const EVENTS = ['birth', 'baptism', 'death', 'burial'];
    /** Fields with exactly one value */
    private const TEXTS = ['nickname', 'death_reason', 'email'];
    /** Fields with several lines */
    private const LINES = ['education', 'source_general', 'comment'];

    private ImportPlan $plan;
    private FamilyTree $tree;
    private MatchResult $matches;
    /** @var array<int|string, int> Uids of all recognized people, also outside of the selected branch */
    private array $known = [];
    /** @var list<Message> */
    private array $messages = [];
    /** @var array<int|string, list<Change>> By identifier in the file */
    private array $changes = [];
    /** @var array<int|string, true> */
    private array $newPeople = [];
    /** @var array<int|string, true> People without a place in the family tree, so nothing can refer to them */
    private array $missingPeople = [];
    /** @var array<int, array{id:int|string, key:int|string}> Person and key in the file by uid of the source */
    private array $sources = [];
    /** Record of the family tree that is compared now, and the record of the file */
    private string $table = 'person';
    private int $uid = 0;
    private RecordDraft $draft;

    public function __construct(
        private readonly NameComparer $nameComparer,
        private readonly PersonDescriber $personDescriber,
        private readonly EventMatcher $eventMatcher
    ) {
    }

    /**
     * @param array<string, int> $files Uids of photos that already exist in the family tree, by key of the import plan
     */
    public function compare(ImportPlan $plan, FamilyTree $tree, MatchResult $matches, array $files = []): Comparison
    {
        $this->plan = $plan;
        $this->tree = $tree;
        $this->matches = $matches;
        $this->known = $matches->getKnownPeople();
        $this->changes = $this->messages = $this->sources = [];
        $this->newPeople = array_fill_keys($matches->new, true);
        $this->missingPeople = array_fill_keys([...array_keys($matches->uncertain), ...$matches->empty, ...$matches->skipped], true)
            + array_fill_keys(array_keys(array_diff_key($matches->outside, $this->known)), true);

        foreach ($matches->certain as $id => $match) {
            $this->changes[$id] = [];
            $this->comparePerson($id, $plan->people[$id], $match->uid);
            $this->comparePhotos($id, $match->uid, $files);
        }

        // This adds changes, so it has to happen first.
        $newMarriages = $this->compareMarriages();
        $knownSources = $this->compareSourceRecords();

        return new Comparison($this->changes, $newMarriages, $this->findNewRelations(), $this->messages, $knownSources);
    }

    private function comparePerson(int|string $id, RecordDraft $draft, int $uid): void
    {
        $this->table = 'person';
        $this->uid = $uid;
        $this->draft = $draft;
        $person = $this->tree->people[$uid];
        $this->compareItems($id, 'title', $this->getTexts($draft, 'title'), $this->getNames('title', 'titles', $uid));
        $this->compareGivenNames($id, $draft, $uid);
        $this->compareText($id, 'birth_name', $draft->getKey('birth_name'), $this->tree->getName('surnames', $person['birth_name']));
        $this->compareItems($id, 'name_suffix', $this->getTexts($draft, 'name_suffix'), $this->getNames('name_suffix', 'namesuffixes', $uid));

        $fileGender = (string)$draft->fields['gender'];
        $treeGender = (string)$person['gender'];
        if ($fileGender !== 'u' && $fileGender !== $treeGender) {
            $this->addChange($id, 'gender', in_array($treeGender, ['', 'u'], true) ? ChangeKind::Addition : ChangeKind::Difference, $treeGender, $fileGender);
        }
        $this->compareSources($id, SourceDetails::LISTS['person'][SourceDetails::NAME], $draft, $person, '');
        foreach (self::EVENTS as $event) {
            $this->compareEvent($id, $event, $draft, $person);
        }
        if (($draft->fields['deceased'] ?? 0) === 1 && (int)($person['deceased'] ?? 0) === 0 && (int)$person['death_year'] === 0) {
            $this->addChange($id, 'deceased', ChangeKind::Addition, '', 'Y');
        }

        $this->compareItems($id, 'profession', $this->getTexts($draft, 'profession'), $this->getTreeNames('profession', $person['profession']));
        $this->compareText($id, 'denomination', $draft->getKey('denomination'), $this->tree->getName('denomination', $person['denomination']));
        $furtherNames = array_map(fn (array $row): string => $this->nameComparer->normalize($this->joinName($row)), $this->tree->furtherNames[$uid] ?? []);
        $this->compareCallName($id, $draft, $uid);
        foreach (self::TEXTS as $field) {
            $text = (string)($draft->fields[$field] ?? '');
            // The import uses short names as nickname, but the family tree may have them as further name.
            if ($field !== 'nickname' || !in_array($this->nameComparer->normalize($text), $furtherNames, true)) {
                $this->compareText($id, $field, $text, (string)$person[$field]);
            }
        }
        $this->compareAddress($id, $draft, $person);
        foreach (['phone', 'mobile'] as $field) {
            $number = (string)($draft->fields[$field] ?? '');
            // The import guesses the kind of a number, so it may be in the other field.
            if (!in_array($this->nameComparer->normalize($number), [$this->nameComparer->normalize((string)$person['phone']), $this->nameComparer->normalize((string)$person['mobile'])], true)) {
                $this->compareText($id, $field, $number, (string)$person[$field]);
            }
        }
        foreach (self::LINES as $field) {
            $this->compareLines($id, $field, (string)($draft->fields[$field] ?? ''), (string)$person[$field]);
        }
        foreach (['father', 'mother'] as $role) {
            $this->compareParent($id, $role, $draft->getKey($role), FamilyTree::getUid($person[$role]));
        }
        $this->compareEvents($id, 'person', $draft, $uid);
        $this->compareFurtherNames($id, $draft, $uid);
    }

    /**
     * @param array<string, int> $files
     */
    private function comparePhotos(int|string $id, int $uid, array $files): void
    {
        $photosOfTree = array_filter($this->tree->photos[$uid] ?? [], fn (array $photo): bool => $this->tree->files[$photo['file']]['isAvailable'] ?? false);
        $numbers = array_count_values(array_column($this->tree->photos[$uid] ?? [], 'field'));
        // The same photo can be several times in the file list.
        $known = array_fill_keys(array_map(fn (int $file): string => $this->tree->files[$file]['sha1'], array_column($photosOfTree, 'file')), true);
        // References to the media files of the person by content, and whether they have a poster
        $references = [];
        foreach ($photosOfTree as $photo) {
            if ($photo['field'] === 'media') {
                $references[$this->tree->files[$photo['file']]['sha1']] ??= $photo['uid'];
            }
        }
        $owners = array_diff($references, array_column($this->tree->photos[$uid] ?? [], 'posterOf'));
        $newMedia = [];
        foreach ($this->plan->photos[$id] ?? [] as $index => $photo) {
            $media = $this->plan->media[$photo['media']];
            $getContent = fn (string $key): string => isset($files[$key]) ? $this->tree->files[$files[$key]]['sha1'] : $key;
            $content = $getContent($photo['media']);
            $detail = '';
            if ($photo['field'] === PhotoLoader::POSTER) {
                // The poster may also be a photo of the person. It is only new if its media file has none.
                $mediaFile = $photo['posterOf'] ?? '';
                $owner = $owners[$getContent($mediaFile)] ?? 0;
                if ($owner === 0 && !isset($newMedia[$mediaFile])) {
                    continue;
                }
                $photo['owner'] = $owner;
                $detail = basename(str_replace('\\', '/', $this->plan->media[$mediaFile]['path']));
            } elseif (isset($known[$content])) {
                continue;
            } else {
                $numbers[$photo['field']] = ($numbers[$photo['field']] ?? 0) + 1;
                if ($numbers[$photo['field']] > PhotoMatcher::MAX_FILES[$photo['field']]) {
                    $this->messages[] = new Message('tooManyFiles', $media['line'], $this->getPlanName((string)$id) . ': ' . $media['path']);
                    continue;
                }
                $known[$content] = true;
                if ($photo['field'] === 'media') {
                    $newMedia[$photo['media']] = true;
                }
            }
            $name = basename(str_replace('\\', '/', $media['path']));
            $title = (string)($photo['title'] ?? $media['title']);
            $this->changes[$id][] = new Change('p' . $index, $photo['field'] === PhotoLoader::POSTER ? 'poster' : 'photo', ChangeKind::Addition, '', $title === '' ? $name : $title . ' (' . $name . ')', $detail, uid: $uid, photo: [...$photo, 'entry' => $media['entry']]);
        }
    }

    private function compareGivenNames(int|string $id, RecordDraft $draft, int $uid): void
    {
        $fileName = implode(' ', $draft->references['first_name']['keys'] ?? []);
        $treeName = $this->tree->getLinkedNames('first_name', 'givennames', $uid);
        $fileParts = $this->nameComparer->splitGivenName($fileName);
        $treeParts = $this->nameComparer->splitGivenName($treeName);
        if ($fileParts === [] || array_diff($fileParts, $treeParts) === []) {
            return;
        }
        $this->addChange($id, 'first_name', match (true) {
            $treeParts === [] => ChangeKind::Addition,
            array_diff($treeParts, $fileParts) === [] => ChangeKind::MoreExact,
            default => ChangeKind::Difference,
        }, $treeName, $fileName);
    }

    /**
     * @param array<string, mixed> $row Person, marriage or event of the family tree
     */
    private function compareEvent(int|string $id, string $event, RecordDraft $draft, array $row, string $detail = ''): void
    {
        $fileText = $this->personDescriber->formatDate($draft->fields, $event);
        $treeText = $this->personDescriber->formatDate($row, $event);
        if ($fileText !== '' && $fileText !== $treeText) {
            $fileDate = EventDate::create($draft->fields, $event);
            $treeDate = EventDate::create($row, $event);
            $kind = match (true) {
                $treeText === '' => ChangeKind::Addition,
                $fileDate === null || $treeDate === null => $treeDate === null ? ChangeKind::MoreExact : null,
                $fileDate->isMoreExactThan($treeDate) => ChangeKind::MoreExact,
                $treeDate->isMoreExactThan($fileDate), $fileDate->isSameAs($treeDate) => null,
                default => ChangeKind::Difference,
            };
            if ($kind !== null) {
                $this->addChange($id, $event, $kind, $treeText, $fileText, $detail);
            }
        }
        $this->comparePlace($id, $event . '_location', $draft, $row, $detail);
        $this->compareSources($id, $event . '_source', $draft, $row, $detail);
    }

    /**
     * Compares which sources a record has.
     *
     * @param array<string, mixed> $row
     */
    private function compareSources(int|string $id, string $field, RecordDraft $draft, array $row, string $detail): void
    {
        $titles = $treeTitles = [];
        foreach ($draft->references[$field]['keys'] ?? [] as $key) {
            $titles[$key] = (string)$this->plan->sources[$key]->fields['source'];
        }
        foreach (FamilyTree::getUids($row[$field] ?? '') as $uid) {
            $treeTitles[$uid] = (string)($this->tree->sources[$uid]['source'] ?? '');
        }
        $this->compareItems($id, $field, $titles, array_values($treeTitles), $detail);
        foreach ($titles as $key => $title) {
            foreach ($treeTitles as $uid => $treeTitle) {
                if ($treeTitle !== '' && $this->nameComparer->normalize($title) === $this->nameComparer->normalize($treeTitle)) {
                    $this->sources[$uid] ??= ['id' => $id, 'key' => $key];
                    break;
                }
            }
        }
        $this->compareSourceDetails($id, (string)array_search($field, SourceDetails::LISTS[$this->table], true), $draft, $treeTitles, $detail);
    }

    /**
     * Compares for example the page of a source. Source details are the same if nothing contradicts: the source has the same
     * name, and page and link are the same or missing.
     *
     * @param string $fact See {@see SourceDetails}
     * @param array<int, string> $treeTitles Titles of the sources in the list of sources by uid
     */
    private function compareSourceDetails(int|string $id, string $fact, RecordDraft $draft, array $treeTitles, string $detail): void
    {
        $rows = $this->tree->getSourceDetails($this->table, $this->uid, $fact);
        foreach ($rows as $row) {
            $treeTitles[(int)$row['source']] ??= (string)($this->tree->sources[(int)$row['source']]['source'] ?? '');
        }
        $treeTitles = array_filter(array_map($this->nameComparer->normalize(...), $treeTitles), static fn (string $title): bool => $title !== '');
        // Source details with the same page come first, because others may only seem to be the same.
        $same = [];
        foreach ([true, false] as $isExact) {
            foreach ($draft->sourceDetails as $index => $sourceDetail) {
                if (isset($same[$index]) || ($sourceDetail->fields['fact'] ?? '') !== $fact) {
                    continue;
                }
                $title = $this->nameComparer->normalize($this->getSourceTitle($sourceDetail));
                foreach ($rows as $number => $row) {
                    if (($treeTitles[(int)$row['source']] ?? null) === $title && $this->isSameSourceDetail($sourceDetail->fields, $row, $isExact)) {
                        $same[$index] = $row;
                        unset($rows[$number]);
                        break;
                    }
                }
            }
        }

        [$table, $uid, $ownDraft] = [$this->table, $this->uid, $this->draft];
        foreach ($draft->sourceDetails as $index => $sourceDetail) {
            if (($sourceDetail->fields['fact'] ?? '') !== $fact) {
                continue;
            }
            $key = $sourceDetail->getKey('source');
            $row = $same[$index] ?? null;
            $source = $row === null
                ? (int)array_search($this->nameComparer->normalize($this->getSourceTitle($sourceDetail)), $treeTitles, true)
                : (int)$row['source'];
            if ($source > 0) {
                $this->sources[$source] ??= ['id' => $id, 'key' => $key];
            }
            if ($row === null) {
                $prefix = ['marriage' => 'm', 'event' => 'e', 'furthername' => 'f'][$table] ?? '';
                $this->changes[$id][] = new Change(
                    ($prefix === '' ? '' : $prefix . $uid . '-') . 'd' . $index,
                    Change::SOURCE_DETAIL . ($fact ?: $table),
                    ChangeKind::Addition,
                    '',
                    $this->describeSourceDetail($this->getSourceTitle($sourceDetail), $sourceDetail->fields),
                    $detail,
                    $table,
                    $uid,
                    $sourceDetail,
                    source: $source
                );
                continue;
            }
            [$this->table, $this->uid, $this->draft] = ['sourcedetail', (int)$row['uid'], $sourceDetail];
            $title = $this->describeSourceDetail((string)$this->tree->sources[$source]['source'], ['page' => $row['page']]);
            $description = implode(', ', array_filter([$title, $detail], static fn (string $part): bool => $part !== ''));
            foreach (['page', 'quote'] as $field) {
                $this->compareText($id, $field, (string)($sourceDetail->fields[$field] ?? ''), (string)$row[$field], $description);
            }
            $link = (string)($sourceDetail->fields['source_link'] ?? '');
            $treeLink = trim((string)$row['source_link']);
            if ($link !== '' && $link !== $treeLink) {
                $this->addChange($id, 'source_link', $treeLink === '' ? ChangeKind::Addition : ChangeKind::Difference, $treeLink, $link, $description);
            }
            $this->compareLines($id, 'comment', (string)($sourceDetail->fields['comment'] ?? ''), (string)$row['comment'], $description);
            [$this->table, $this->uid, $this->draft] = [$table, $uid, $ownDraft];
        }
    }

    /**
     * @param array<string, int|string> $fields
     * @param array<string, mixed> $row
     * @param bool $isExact Whether page or link have to be the same, otherwise they may also be missing
     */
    private function isSameSourceDetail(array $fields, array $row, bool $isExact): bool
    {
        $agreements = $contradictions = 0;
        foreach (['page', 'source_link', 'quote'] as $field) {
            $texts = [trim((string)($fields[$field] ?? '')), trim((string)$row[$field])];
            if ($field !== 'source_link') {
                $texts = array_map($this->nameComparer->normalize(...), $texts);
            }
            if (!in_array('', $texts, true)) {
                $agreements += $field !== 'quote' && $texts[0] === $texts[1] ? 1 : 0;
                $contradictions += $texts[0] === $texts[1] ? 0 : 1;
            }
            if ($isExact && $field === 'page' && $agreements === 1) {
                return true;
            }
        }

        return $contradictions === 0 && ($agreements > 0 || !$isExact);
    }

    private function getSourceTitle(RecordDraft $sourceDetail): string
    {
        return (string)$this->plan->sources[$sourceDetail->getKey('source')]->fields['source'];
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function describeSourceDetail(string $source, array $fields): string
    {
        $parts = array_map(static fn (string $field): string => trim((string)($fields[$field] ?? '')), ['page', 'quote', 'source_link', 'comment']);

        return implode(', ', array_filter([trim($source), ...$parts], static fn (string $part): bool => $part !== ''));
    }

    /**
     * Compares the sources themselves. Many people can share a source, so its changes are only shown at the first one.
     *
     * @return array<int|string, int> Uids by key in the import plan, for sources that new records can use
     */
    private function compareSourceRecords(): array
    {
        $known = [];
        $this->table = 'source';
        foreach ($this->sources as $uid => ['id' => $id, 'key' => $key]) {
            $row = $this->tree->sources[$uid];
            $this->uid = $uid;
            $this->draft = $this->plan->sources[$key];
            foreach (ImportWriter::SOURCE_DETAILS as $field) {
                $this->compareText($id, $field, (string)($this->draft->fields[$field] ?? ''), (string)($row[$field] ?? ''), (string)$row['source']);
            }
            if (trim((string)($this->draft->fields['s_comment'] ?? '')) === trim((string)($row['s_comment'] ?? ''))) {
                $known[$key] ??= $uid;
            }
        }

        return $known;
    }

    /**
     * Compares the events that have no fields of their own. Call this after the fields of the person, because it changes the
     * compared record.
     *
     * @param 'person'|'marriage' $table Record the events belong to
     */
    private function compareEvents(int|string $id, string $table, RecordDraft $draft, int $uid, string $partner = ''): void
    {
        $kind = $table === 'person' ? EventTypes::PERSON : EventTypes::COUPLE;
        $rows = $this->tree->events[$kind][$uid] ?? [];
        ['same' => $same, 'similar' => $similar] = $this->eventMatcher->match(
            array_map(fn (RecordDraft $event): array => ['fields' => $event->fields, 'place' => $this->getPlanPlace($event->getKey('event_location'))], $draft->events),
            array_map(fn (array $row): array => ['fields' => $row, 'place' => $this->getTreePlaces($row['event_location'])[0] ?? ''], $rows),
            $this->tree->eventTypes
        );
        $address = $table === 'person' && (int)$this->tree->people[$uid]['address_in_use'] === 1 ? $this->getTreePlaces($this->tree->people[$uid]['city'])[0] ?? '' : '';
        foreach ($draft->events as $index => $event) {
            if (!isset($same[$index])) {
                if (ImportPlanBuilder::isOnlyLivingPlace($event) && $this->isKnownLivingPlace($this->describePlanPlace($event->getKey('event_location')), $address, $rows)) {
                    continue;
                }
                $row = isset($similar[$index]) ? $rows[$similar[$index]] : null;
                $this->changes[$id][] = new Change(
                    ($table === 'marriage' ? 'm' . $uid . '-' : '') . 'v' . $index,
                    $row === null ? 'newEvent' : 'similarEvent',
                    $row === null ? ChangeKind::Addition : ChangeKind::Difference,
                    $row === null ? '' : $this->describeEvent($kind, $row, $this->getTreePlaces($row['event_location'])[0] ?? ''),
                    $this->describeEvent($kind, $event->fields, $this->describePlanPlace($event->getKey('event_location'))),
                    $partner,
                    $table,
                    $uid,
                    $event
                );
                continue;
            }
            $row = $rows[$same[$index]];
            $this->table = 'event';
            $this->uid = (int)$row['uid'];
            $this->draft = $event;
            $detail = implode(', ', array_filter([$this->describeEvent($kind, $row, ''), $partner], static fn (string $part): bool => $part !== ''));
            $this->compareEvent($id, 'event', $event, $row, $detail);
            $fileText = (string)$event->fields['event_text'];
            $treeText = (string)$row['event_text'];
            // Both texts agree, but one of them may be longer.
            if (strlen($this->nameComparer->normalize($fileText)) > strlen($this->nameComparer->normalize($treeText))) {
                $this->addChange($id, 'event_text', trim($treeText) === '' ? ChangeKind::Addition : ChangeKind::MoreExact, $treeText, $fileText, $detail);
            }
            $this->compareLines($id, 'comment', (string)($event->fields['comment'] ?? ''), (string)$row['comment'], $detail);
        }
    }

    /**
     * Returns whether the current address or a residence of the family tree already has this place.
     *
     * @param list<array<string, mixed>> $rows Events of the person
     */
    private function isKnownLivingPlace(string $place, string $address, array $rows): bool
    {
        $places = [$address];
        foreach ($rows as $row) {
            $places[] = $row['event_type'] === Address::RESIDENCE ? $this->getTreePlaces($row['event_location'])[0] ?? '' : '';
        }

        return array_filter($places, fn (string $known): bool => $known !== '' && $this->nameComparer->isSamePlace($place, $known)) !== [];
    }

    /**
     * Names are the same if their text is the same, for example "Johann Muster". Their type may differ, because many programs
     * do not know the types. Call this after the fields of the person, because it changes the compared record.
     */
    private function compareFurtherNames(int|string $id, RecordDraft $draft, int $uid): void
    {
        $rows = [];
        foreach ($this->tree->furtherNames[$uid] ?? [] as $row) {
            $rows[$this->nameComparer->normalize($this->joinName($row))] ??= $row;
        }
        $known = [$this->nameComparer->normalize($this->getTreeName($uid)), $this->nameComparer->normalize((string)$this->tree->people[$uid]['nickname'])];
        foreach ($draft->furtherNames as $index => $name) {
            $text = $this->nameComparer->normalize($this->joinName($name->fields));
            $row = $rows[$text] ?? null;
            if ($row === null) {
                if (!in_array($text, $known, true)) {
                    $known[] = $text;
                    $this->changes[$id][] = new Change('w' . $index, 'newName', ChangeKind::Addition, '', $this->describeName($name->fields), uid: $uid, draft: $name);
                }
                continue;
            }
            $this->table = 'furthername';
            $this->uid = (int)$row['uid'];
            $this->draft = $name;
            $detail = $this->describeName($row);
            $types = $this->tree->nameTypes;
            if (in_array($row['name_type'], ['', NameTypes::OTHER], true) && $name->fields['name_type'] !== NameTypes::OTHER) {
                $this->addChange($id, 'name_type', ChangeKind::MoreExact, $types->getLabel(NameTypes::OTHER), $types->getLabel((string)$name->fields['name_type']), $detail);
            }
            $this->compareSources($id, 'name_source', $name, $row, $detail);
            $this->compareLines($id, 'comment', (string)($name->fields['comment'] ?? ''), (string)$row['comment'], $detail);
        }
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function joinName(array $fields): string
    {
        return trim(trim((string)$fields['given_names']) . ' ' . trim((string)$fields['surname']));
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function describeName(array $fields): string
    {
        return $this->tree->nameTypes->getLabel((string)$fields['name_type'] ?: NameTypes::OTHER) . ': ' . $this->joinName($fields);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function describeEvent(string $kind, array $fields, string $place): string
    {
        $type = (string)$fields['event_type'] ?: EventTypes::OTHER;
        $name = $type === EventTypes::OTHER ? trim((string)($fields['event_name'] ?? '')) : '';
        $parts = [$name ?: $this->tree->eventTypes->getLabel($kind, $type), trim((string)$fields['event_text']), $this->personDescriber->formatDate($fields, 'event'), $place];

        return implode(', ', array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function comparePlace(int|string $id, string $field, RecordDraft $draft, array $row, string $detail = ''): void
    {
        $filePlace = $this->getPlanPlace($draft->getKey($field));
        $treePlace = $this->getTreePlaces($row[$field])[0] ?? '';
        if ($filePlace !== '' && !$this->nameComparer->isSamePlace($filePlace, $treePlace)) {
            $this->addChange($id, $field, $treePlace === '' ? ChangeKind::Addition : ChangeKind::Difference, $treePlace, $filePlace, $detail);
        }
    }

    /**
     * Compares the city, the street and the details of the address. A new city brings its zip code along, and a new city
     * or street the coordinates, see {@see MergeWriter}.
     *
     * @param array<string, mixed> $person
     */
    private function compareAddress(int|string $id, RecordDraft $draft, array $person): void
    {
        $count = count($this->changes[$id]);
        $this->comparePlace($id, 'city', $draft, $person);
        $hasNewCity = count($this->changes[$id]) > $count;
        $this->compareText($id, 'address', (string)($draft->fields['address'] ?? ''), (string)$person['address']);
        $hasNewAddress = count($this->changes[$id]) > $count;

        if (!$hasNewCity) {
            // The zip code can be stored at the address or at the place.
            $fileZip = (string)($draft->fields['address_zip'] ?? '') ?: (string)(($this->plan->places[$draft->getKey('city')]->fields['zip'] ?? 0) ?: '');
            $treeZip = trim((string)$person['address_zip']) ?: (string)(($this->tree->locations[FamilyTree::getUid($person['city'])]['zip'] ?? 0) ?: '');
            $this->compareText($id, 'address_zip', $fileZip, $treeZip);
        }
        if (!$hasNewAddress) {
            $getCoordinates = static fn (array $fields): array => array_map(
                static fn (string $field): string => str_replace(',', '.', trim((string)($fields[$field] ?? ''))),
                ['address_latitude', 'address_longitude']
            );
            $file = $getCoordinates($draft->fields);
            $tree = $getCoordinates($person);
            if (!in_array('', $file, true) && array_map(floatval(...), $file) !== array_map(floatval(...), $tree)) {
                $treeText = trim(implode(', ', $tree), ', ');
                $this->addChange($id, 'address_latitude', $treeText === '' ? ChangeKind::Addition : ChangeKind::Difference, $treeText, implode(', ', $file));
            }
        }
    }

    private function getPlanPlace(string $key): string
    {
        return (string)($this->plan->places[$key]->fields['city'] ?? '');
    }

    /**
     * Returns the name of a place in the file, also if it is only a country or region that the family tree has as a place.
     */
    private function describePlanPlace(string $key): string
    {
        $fields = $this->plan->places[$key]->fields ?? [];
        if ($fields === [] || (string)$fields['city'] !== '') {
            return $this->getPlanPlace($key);
        }
        foreach ($this->tree->locations as $uid => $row) {
            if ((string)$row['city'] === '' && (int)$row['country'] === (int)($fields['country'] ?? 0) && (int)$row['region'] === (int)($fields['region'] ?? 0)) {
                return $this->getTreePlaces($uid)[0] ?? '';
            }
        }

        return '';
    }

    /**
     * @return list<string>
     */
    private function getTreePlaces(mixed $value): array
    {
        $places = [];
        foreach (FamilyTree::getUids($value) as $uid) {
            $location = $this->tree->locations[$uid] ?? [];
            $places[] = (string)($location['city'] ?? '') ?: (string)($location['region_name'] ?? '') ?: (string)($location['country_name'] ?? '');
        }

        return $places;
    }

    /**
     * @return list<string>
     */
    private function getNames(string $field, string $table, int $uid): array
    {
        return array_map(fn (int $nameUid): string => $this->tree->names[$table][$nameUid] ?? '', $this->tree->links[$field][$uid] ?? []);
    }

    /**
     * @return list<string>
     */
    private function getTreeNames(string $table, mixed $value): array
    {
        return array_map(fn (int $uid): string => $this->tree->names[$table][$uid] ?? '', FamilyTree::getUids($value));
    }

    /**
     * The call name has to be one of the given names. It is left out if the family tree writes this name in another way,
     * for example "Elisabet" instead of "Elisabeth".
     */
    private function compareCallName(int|string $id, RecordDraft $draft, int $uid): void
    {
        $callName = (string)($draft->fields['call_name'] ?? '');
        $treeNames = $this->getNames('first_name', 'givennames', $uid);
        $newNames = array_filter($this->changes[$id] ?? [], static fn (Change $change): bool => $change->field === 'first_name') === []
            ? [] : $this->getTexts($draft, 'first_name');
        if (in_array($callName, [...$treeNames, ...$newNames], true)) {
            $this->compareText($id, 'call_name', $callName, (string)($this->tree->people[$uid]['call_name'] ?? ''));
        }
    }

    private function compareText(int|string $id, string $field, string $fileText, string $treeText, string $detail = ''): void
    {
        if ($this->nameComparer->normalize($fileText) !== '' && $this->nameComparer->normalize($fileText) !== $this->nameComparer->normalize($treeText)) {
            $this->addChange($id, $field, trim($treeText) === '' ? ChangeKind::Addition : ChangeKind::Difference, $treeText, $fileText, $detail);
        }
    }

    /**
     * Compares fields that can have several values. Values that are missing in the family tree are added.
     *
     * @param array<int|string, string> $fileItems Texts by key in the import plan
     * @param list<string> $treeItems
     */
    private function compareItems(int|string $id, string $field, array $fileItems, array $treeItems, string $detail = ''): void
    {
        $known = array_map($this->nameComparer->normalize(...), $treeItems);
        $new = array_filter($fileItems, fn (string $item): bool => $this->nameComparer->normalize($item) !== '' && !in_array($this->nameComparer->normalize($item), $known, true));
        if ($new !== []) {
            $this->addChange($id, $field, ChangeKind::Addition, implode(', ', $treeItems), implode(', ', $new), $detail, array_map(strval(...), array_keys($new)));
        }
    }

    /**
     * @return array<int|string, string> Names of the file, which are their own key
     */
    private function getTexts(RecordDraft $draft, string $field): array
    {
        $names = $draft->references[$field]['keys'] ?? [];

        return array_combine($names, $names);
    }

    private function compareLines(int|string $id, string $field, string $fileText, string $treeText, string $detail = ''): void
    {
        $split = static fn (string $text): array => preg_split('/\R/u', $text) ?: [];
        $normalize = fn (string $line): string => $this->nameComparer->normalize($this->removeTagLabels($line));
        $known = $this->nameComparer->normalize($treeText) . "\n" . implode('', array_map($normalize, $split($treeText)));
        $new = array_filter(
            $split($fileText),
            static fn (string $line): bool => $normalize($line) !== '' && !str_contains($known, $normalize($line))
        );
        if ($new !== []) {
            $this->addChange($id, $field, ChangeKind::Addition, '', implode("\n", $new), $detail, [], implode("\n", $new));
        }
    }

    /**
     * An import adds data without a field to the comment, for example "Birth, Age: 0 (GEDCOM: BIRT.AGE)". The words at the
     * beginning depend on the language of the user, so only the rest is compared.
     */
    private function removeTagLabels(string $line): string
    {
        return preg_replace('/^[^:]*?(?:: (?=.*\(GEDCOM: [\w.]+\)$)|(?=\(GEDCOM: [\w.]+\)$))/u', '', trim($line)) ?? $line;
    }

    private function compareParent(int|string $id, string $role, string $parent, int $treeParent): void
    {
        if ($parent === '' || isset($this->missingPeople[$parent])) {
            // The user leaves the parent out or has to decide about them first.
            return;
        }
        if (($this->known[$parent] ?? null) === $treeParent) {
            return;
        }
        $hasParent = isset($this->tree->people[$treeParent]);
        $this->addChange($id, $role, $hasParent ? ChangeKind::Difference : ChangeKind::Addition, $hasParent ? $this->getTreeName($treeParent) : '', $this->getPlanName($parent));
    }

    /**
     * @return list<int> Numbers of the marriages that are not in the family tree
     */
    private function compareMarriages(): array
    {
        $marriages = [];
        foreach ($this->tree->marriages as $marriage) {
            $marriages[$this->getPairKey(FamilyTree::getUid($marriage['self']), FamilyTree::getUid($marriage['spouse']))] ??= $marriage;
        }
        $new = [];
        foreach ($this->plan->marriages as $index => $draft) {
            $self = $draft->getKey('self');
            $spouse = $draft->getKey('spouse');
            if (isset($this->missingPeople[$self]) || isset($this->missingPeople[$spouse])) {
                continue;
            }
            if (!$this->isInBranch($self) && !$this->isInBranch($spouse)) {
                continue;
            }
            // The changes are shown at a person who is compared.
            $isKnown = fn (string $id): bool => isset($this->matches->certain[$id]);
            [$person, $partner] = $isKnown($self) ? [$self, $spouse] : [$spouse, $self];
            $uids = [$this->known[$self] ?? 0, $this->known[$spouse] ?? 0];
            $marriage = in_array(0, $uids, true) ? null : $marriages[$this->getPairKey(...$uids)] ?? null;
            if ($marriage === null) {
                $new[] = $index;
                if ($isKnown($person)) {
                    $this->changes[$person][] = new Change('n' . $index, 'partner', ChangeKind::Addition, '', $this->getPlanName($partner), draft: $draft);
                }
                continue;
            }
            $this->table = 'marriage';
            $this->uid = (int)$marriage['uid'];
            $this->draft = $draft = $this->alignWeddings($draft, $marriage);
            $partner = $this->getPlanName($partner);
            foreach (['married', 'divorced'] as $field) {
                if ((int)$draft->fields[$field] === 1 && (int)$marriage[$field] === 0) {
                    $this->addChange($person, $field, ChangeKind::Addition, '', '✓', $partner);
                }
            }
            foreach (['marriage', 'divorce'] as $event) {
                $this->compareEvent($person, $event, $draft, $marriage, $partner);
            }
            $this->compareWeddingType($person, $draft, $marriage, $partner);
            foreach (['m_marriage_name', 'f_marriage_name'] as $field) {
                $this->compareText($person, $field, $draft->getKey($field), $this->tree->getName('surnames', $marriage[$field]), $partner);
            }
            $this->compareLines($person, 'm_comment', (string)($draft->fields['m_comment'] ?? ''), (string)$marriage['m_comment'], $partner);
            $this->compareEvents($person, 'marriage', $draft, $this->uid, $partner);
        }

        return $new;
    }

    /**
     * The file may contain the church wedding as main wedding, but the family tree the civil one. They are no contradiction,
     * so the draft gets the weddings in the same places as in the family tree.
     *
     * @param array<string, mixed> $marriage
     */
    private function alignWeddings(RecordDraft $draft, array $marriage): RecordDraft
    {
        $fileType = (string)($draft->fields['marriage_type'] ?? '');
        $treeType = (string)($marriage['marriage_type'] ?? '');
        $treeEvents = array_column($this->tree->events[EventTypes::COUPLE][(int)$marriage['uid']] ?? [], 'event_type');
        $weddings = EventTypeService::WEDDINGS;
        if (
            !isset($weddings[$fileType]) || $fileType === $treeType || !$this->tree->eventTypes->has(EventTypes::COUPLE, $weddings[$fileType])
            || (!isset($weddings[$treeType]) && !in_array($weddings[$fileType], $treeEvents, true))
        ) {
            return $draft;
        }

        $aligned = clone $draft;
        $further = new RecordDraft();
        $further->fields = ['event_type' => $weddings[$fileType], 'event_text' => ''];
        $this->moveWedding($aligned, 'marriage', $further, 'event');
        unset($aligned->fields['marriage_type']);

        foreach (isset($weddings[$treeType]) ? $aligned->events : [] as $index => $event) {
            if ($event->fields['event_type'] === $weddings[$treeType]) {
                // The event stays unchanged, because the plan of the import also contains it.
                $main = clone $event;
                $this->moveWedding($main, 'event', $aligned, 'marriage');
                $aligned->fields['marriage_type'] = $treeType;
                foreach (['event_text', 'comment'] as $field) {
                    $aligned->addText('m_comment', (string)($event->fields[$field] ?? ''));
                }
                $aligned->events[$index] = $further;

                return $aligned;
            }
        }
        $aligned->events[] = $further;

        return $aligned;
    }

    /**
     * Moves the date, place and sources of a wedding between the fields of a marriage and an event.
     *
     * @param 'marriage'|'event' $from Beginning of the fields
     * @param 'marriage'|'event' $to
     */
    private function moveWedding(RecordDraft $source, string $from, RecordDraft $target, string $to): void
    {
        foreach (['precision', 'day', 'month', 'year', 'day_two', 'month_two', 'year_two'] as $part) {
            if (isset($source->fields[$from . '_' . $part])) {
                $target->fields[$to . '_' . $part] = $source->fields[$from . '_' . $part];
                unset($source->fields[$from . '_' . $part]);
            }
        }
        foreach (['location', 'source'] as $part) {
            if (isset($source->references[$from . '_' . $part])) {
                $target->references[$to . '_' . $part] = $source->references[$from . '_' . $part];
                unset($source->references[$from . '_' . $part]);
            }
        }
        $fact = $from === 'event' ? '' : $from;
        foreach ($source->sourceDetails as $index => $detail) {
            if ((string)($detail->fields['fact'] ?? '') === $fact) {
                $moved = clone $detail;
                unset($moved->fields['fact']);
                if ($to !== 'event') {
                    $moved->fields['fact'] = $to;
                }
                $target->sourceDetails[] = $moved;
                unset($source->sourceDetails[$index]);
            }
        }
        $source->sourceDetails = array_values($source->sourceDetails);
    }

    /**
     * Call this after the date was compared: the type must not be added to the date of another wedding.
     *
     * @param array<string, mixed> $marriage
     */
    private function compareWeddingType(int|string $id, RecordDraft $draft, array $marriage, string $partner): void
    {
        $fileType = (string)($draft->fields['marriage_type'] ?? '');
        $treeType = (string)($marriage['marriage_type'] ?? '');
        if ($fileType === '' || $fileType === $treeType) {
            return;
        }
        $isOtherDate = array_filter($this->changes[$id] ?? [], fn (Change $change): bool => $change->table === 'marriage' && $change->uid === $this->uid
            && $change->field === 'marriage' && $change->kind === ChangeKind::Difference) !== [];
        $getLabel = fn (string $type): string => $type === '' ? '' : $this->tree->eventTypes->getLabel(EventTypes::COUPLE, EventTypeService::WEDDINGS[$type] ?? $type);
        $this->addChange($id, 'marriage_type', $treeType === '' && !$isOtherDate ? ChangeKind::Addition : ChangeKind::Difference, $getLabel($treeType), $getLabel($fileType), $partner);
    }

    /**
     * @return list<int>
     */
    private function findNewRelations(): array
    {
        $known = [];
        foreach ($this->tree->relations as $relation) {
            $known[$this->getPairKey(FamilyTree::getUid($relation['rself']), FamilyTree::getUid($relation['relation']))] = true;
        }
        $new = [];
        foreach ($this->plan->relations as $index => $draft) {
            if (!$this->isInBranch($draft->getKey('rself')) && !$this->isInBranch($draft->getKey('relation'))) {
                continue;
            }
            $uids = [];
            foreach (['rself', 'relation'] as $field) {
                $id = $draft->getKey($field);
                if (isset($this->missingPeople[$id])) {
                    continue 2;
                }
                $uids[] = $this->known[$id] ?? 0;
            }
            if (in_array(0, $uids, true) || !isset($known[$this->getPairKey(...$uids)])) {
                $new[] = $index;
            }
        }

        return $new;
    }

    private function isInBranch(string $id): bool
    {
        return !array_key_exists($id, $this->matches->outside);
    }

    private function getPairKey(int $one, int $two): string
    {
        return min($one, $two) . '-' . max($one, $two);
    }

    private function getTreeName(int $uid): string
    {
        return trim($this->tree->getLinkedNames('first_name', 'givennames', $uid) . ' ' . $this->tree->getName('surnames', $this->tree->people[$uid]['birth_name'])) ?: '#' . $uid;
    }

    private function getPlanName(string $id): string
    {
        $person = $this->plan->people[$id];
        $name = trim(implode(' ', $person->references['first_name']['keys'] ?? []) . ' ' . $person->getKey('birth_name')) ?: '@' . $id . '@';

        return isset($this->newPeople[$id]) ? $name . ' (+)' : $name;
    }

    /**
     * @param list<string> $items
     */
    private function addChange(int|string $id, string $field, ChangeKind $kind, string $treeValue, string $fileValue, string $detail = '', array $items = [], string $text = ''): void
    {
        $key = (['marriage' => 'm' . $this->uid . '-', 'event' => 'e' . $this->uid . '-', 'furthername' => 'f' . $this->uid . '-', 'sourcedetail' => 'd' . $this->uid . '-', 'source' => 's' . $this->uid . '-'][$this->table] ?? '') . $field;
        $this->changes[$id][] = new Change($key, $field, $kind, $treeValue, $fileValue, $detail, $this->table, $this->uid, $this->draft, $items, $text);
    }
}
