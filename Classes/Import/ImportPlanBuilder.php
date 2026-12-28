<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use KBM\GyGedcom\Export\GedcomExporter;
use KBM\GyGedcom\Gedcom\DateParser;
use KBM\GyGedcom\Gedcom\DatePrecision;
use KBM\GyGedcom\Gedcom\GedcomDocument;
use KBM\GyGedcom\Gedcom\GedcomNode;
use KBM\GyGedcom\Gedcom\Message;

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
    private const MAX_NAME_LENGTH = 255;
    private const MAX_NICKNAME_LENGTH = 100;
    private const MAX_EXAMPLE_LENGTH = 120;
    /** Comments of further relations, which the export recognizes as foster and adoptive parents */
    private const PARENTS = [
        'foster' => ['father' => 'Pflegevater', 'mother' => 'Pflegemutter'],
        'adopted' => ['father' => 'Adoptivvater', 'mother' => 'Adoptivmutter'],
    ];
    private const DATE_FIELDS = ['day' => 'day', 'month' => 'month', 'year' => 'year', 'day_two' => 'dayTwo', 'month_two' => 'monthTwo', 'year_two' => 'yearTwo'];

    private GedcomDocument $document;
    private CountryList $countries;
    private ImportPlan $plan;
    /** @var \Closure(string): string */
    private \Closure $getLabel;
    /** @var array<int, true> Lines stored in a field, by object id */
    private array $used = [];

    public function __construct(private readonly DateParser $dateParser)
    {
    }

    /**
     * @param \Closure(string): string $getLabel Returns the meaning of a tag, or an empty text
     */
    public function build(GedcomDocument $document, CountryList $countries, \Closure $getLabel): ImportPlan
    {
        $this->document = $document;
        $this->countries = $countries;
        $this->getLabel = $getLabel;
        $this->plan = new ImportPlan();
        $this->plan->isOwnFile = $document->getHeader()->getValue('SOUR') === GedcomExporter::PROGRAM;
        $this->used = [];

        foreach ($document->getRecords('SOUR') as $source) {
            $this->addSourceRecord($source);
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

        return $this->plan;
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
        $this->addNotes($draft, 's_comment', $source);
        $this->addRest($draft, 's_comment', $source);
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
        $draft->fields['gender'] = ['M' => 'm', 'F' => 'f', 'X' => 'd'][strtoupper($this->take($person, 'SEX'))] ?? 'u';
        $marriedNames = $this->addNames($draft, $person);

        $this->addEvent($draft, 'birth', $person->first('BIRT'));
        $this->addEvent($draft, 'baptism', $person->all('CHR', 'BAPM')[0] ?? null);
        $this->addEvent($draft, 'burial', $person->first('BURI'));
        $death = $person->first('DEAT');
        $this->addEvent($draft, 'death', $death);
        if ($death !== null) {
            $draft->fields['death_reason'] = $this->take($death, 'CAUS');
        }

        foreach ($person->all('OCCU') as $node) {
            $this->addName($draft, 'profession', 'profession', $node);
        }
        $religion = $person->first('RELI');
        if ($religion !== null) {
            $this->addName($draft, 'denomination', 'denomination', $religion);
        }
        foreach ($person->all('EDUC') as $node) {
            $this->use($node);
            $draft->addText('education', trim($node->value));
        }
        $this->addContacts($draft, $person);
        foreach ($person->all('RESI') as $residence) {
            $this->use($residence);
            $place = $residence->first('PLAC');
            if ($place !== null) {
                $this->addPlace($draft, 'life_location', $place);
            }
            if ($residence->getValue('TYPE') === 'current address' && $residence->first('ADDR') !== null) {
                $this->take($residence, 'TYPE');
                $draft->fields['address_in_use'] = 1;
            }
            $this->addContacts($draft, $residence);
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
        $names = $person->all('NAME');
        $marriedNames = array_values(array_filter($names, static fn (GedcomNode $name): bool => strtolower($name->getValue('TYPE')) === 'married'));
        $name = array_values(array_filter($names, static fn (GedcomNode $name): bool => !in_array($name, $marriedNames, true)))[0] ?? null;
        if ($name !== null) {
            $this->use($name);
            ['given' => $given, 'surname' => $surname] = $this->splitName($name);
            foreach ($this->splitList($this->take($name, 'NPFX')) as $title) {
                $this->addNameText($draft, 'title', 'titles', $title);
            }
            foreach ($this->splitList($this->take($name, 'NSFX')) as $suffix) {
                $this->addNameText($draft, 'name_suffix', 'namesuffixes', $suffix);
            }
            $this->addNameText($draft, 'birth_name', 'surnames', $surname);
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
        foreach (preg_split('/[\s,]+/u', $given, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $givenName) {
            $this->addNameText($draft, 'first_name', 'givennames', $givenName);
        }
        foreach ($person->all('TITL') as $title) {
            $this->addName($draft, 'title', 'titles', $title);
        }

        return $marriedNames;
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
            $surname = trim($parts[1]);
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
    private function addEvent(RecordDraft $draft, string $event, ?GedcomNode $node): void
    {
        // "Y" without details tells only that the event took place. This has no field.
        if ($node === null || ($node->children === [] && trim($node->value) !== '')) {
            return;
        }
        $this->use($node);
        $dateNode = $node->first('DATE');
        $date = $dateNode === null ? null : $this->dateParser->parse($dateNode->value);
        if ($dateNode !== null && $date !== null) {
            $draft->fields[$event . '_precision'] = $date->precision->value;
            foreach (self::DATE_FIELDS as $suffix => $property) {
                $draft->fields[$event . '_' . $suffix] = $date->$property;
            }
            if ($date->isJulian) {
                $this->plan->messages[] = new Message('julianDate', $dateNode->line, $this->toLine($dateNode->value));
            }
            // The calendar and texts in brackets have no field, so the original date also gets to the comment.
            if (!$date->isJulian && !str_contains($dateNode->value, '(')) {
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
            $draft->refer($event . '_source', 'source', $this->findSource($source));
        }
    }

    /**
     * Returns the key of the source a line refers to. The source may also be written there as text.
     */
    private function findSource(GedcomNode $node): string
    {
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
        ['city' => $name, 'country' => $country, 'region' => $region] = $this->splitPlace($node, $name);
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
        $this->addNotes($place, 'lo_comment', $node);
        $lines = explode("\n", (string)($place->fields['lo_comment'] ?? ''));
        if (preg_match('#^https?://\S+$#', end($lines)) === 1) {
            $place->fields['location_link'] = array_pop($lines);
            $place->fields['lo_comment'] = trim(implode("\n", $lines));
        }
        $draft->refer($field, 'location', $this->addPlaceDraft($place));
    }

    /**
     * Separates the country and the region from the name of a place.
     *
     * @return array{city:string, country:int, region:int}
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

            return ['city' => $city === '' && $region === 0 ? $countryName : $city, 'country' => $country, 'region' => $region];
        }

        [$city, $rest] = $this->splitLast($name);
        $country = $this->countries->findCountry($rest);
        $region = 0;
        if ($country > 0) {
            $name = $city === '' ? $rest : $city;
            [$city, $rest] = $this->splitLast($name);
            $region = $city === '' ? 0 : $this->countries->findRegion($country, $rest);
            $name = $region > 0 ? $city : $name;
        }

        return ['city' => $name, 'country' => $country, 'region' => $region];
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
        $key = implode('|', [$place->fields['city'], $place->fields['zip'], $place->fields['country'], $place->fields['region']]);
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
        if ($address !== null && !isset($draft->fields['address']) && !isset($draft->references['city'])) {
            $this->addAddress($draft, $address);
        }
        foreach ($parent->all('PHON') as $node) {
            $number = $this->toLine($node->value);
            $field = preg_match('/^(?:\+49|0049|0)[\s\/().-]*0?[\s\/().-]*1[567]/', $number) === 1 ? 'mobile' : 'phone';
            if (!isset($draft->fields[$field])) {
                $this->use($node);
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
        if ($city !== '' || $this->countries->findCountry($address->getValue('CTRY')) > 0) {
            $zip = $this->take($address, 'POST');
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
            $hasNumericZip = preg_match('/^[1-9]\d{0,8}$/', $zip) === 1;
            $place = new RecordDraft();
            $place->fields = ['city' => $city === '' && $regionUid === 0 ? $country : $city, 'zip' => $hasNumericZip ? (int)$zip : 0, 'country' => $countryUid, 'region' => $regionUid];
            $draft->refer('city', 'location', $this->addPlaceDraft($place));
            // These lines are now part of the place.
            $lines = array_diff($lines, [$city, ...($hasNumericZip || $zip === '' ? [trim($zip . ' ' . $city), trim($city . ' ' . $zip)] : [])]);
            if ($countryUid > 0) {
                $lines = array_diff($lines, [$country, ...($regionUid > 0 ? [$region] : [])]);
            }
            if (!$hasNumericZip && $zip !== '' && !str_contains(implode("\n", $lines), $zip)) {
                $lines[] = $zip . ' ' . $city;
            }
        }
        $draft->fields['address'] = implode("\n", array_filter($lines, static fn (string $line): bool => $line !== ''));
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
                    $families[$id][$link->pointer] ??= ['kind' => isset(self::PARENTS[$kind]) ? $kind : 'birth', 'link' => $link];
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
                    foreach ($parents as $role => $parent) {
                        $gender = $this->plan->people[$parent]->fields['gender'];
                        $role = ['m' => 'father', 'f' => 'mother'][$gender] ?? $role;
                        $this->createRelation((string)$id, $parent, trim(self::PARENTS[$kind][$role] . ' ' . $note));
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

        $marriage = $this->plan->marriages[] = new RecordDraft();
        $marriage->refer('self', 'person', $couple['father']);
        $marriage->refer('spouse', 'person', $couple['mother']);
        $wedding = $family->first('MARR');
        $divorce = $family->first('DIV');
        $marriage->fields['married'] = $wedding !== null || $divorce !== null ? 1 : 0;
        $marriage->fields['divorced'] = $divorce !== null ? 1 : 0;
        if ($wedding === null) {
            // This is how the export writes couples who are not married.
            foreach ($family->all('EVEN') as $event) {
                if ($event->getValue('TYPE') === 'Partnership') {
                    $wedding = $event;
                    $this->take($event, 'TYPE');
                    break;
                }
            }
        }
        foreach (['marriage' => $wedding, 'divorce' => $divorce] as $event => $node) {
            $this->addEvent($marriage, $event, $node);
            if ($node !== null && $node->children === [] && strtoupper(trim($node->value)) === 'Y') {
                $this->use($node);
            }
        }
        foreach (['father' => 'm_marriage_name', 'mother' => 'f_marriage_name'] as $role => $field) {
            $this->addMarriedName($marriage, $field, $family->id, $couple[$role], $marriedNames[$couple[$role]]);
        }
        $this->addNotes($marriage, 'm_comment', $family);
        $this->addRest($marriage, 'm_comment', $family);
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
        foreach ($people === [] ? [] : $this->findMedia($record) as $link) {
            $useTag = $link->getValue('_USE');
            $crop = $link->getValue('_CROP');
            $photo = [
                'field' => ['media' => 'media', 'poster' => 'media_poster'][$useTag] ?? 'image',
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
                foreach ($people as $person) {
                    $keys = array_map(static fn (array $other): string => $other['media'] . '|' . $other['field'], $this->plan->photos[$person] ?? []);
                    if (!in_array($key . '|' . $photo['field'], $keys, true)) {
                        $this->plan->photos[$person][] = ['media' => $key] + $photo;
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
     */
    private function addRest(RecordDraft $draft, string $field, GedcomNode $record): void
    {
        $lines = [];
        $this->collectRest($record, [], $record->tag, $lines);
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
