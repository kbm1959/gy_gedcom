<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Export;

use KBM\GyGedcom\Gedcom\DateFormatter;
use KBM\GyGedcom\Gedcom\DatePrecision;
use KBM\GyGedcom\Gedcom\GedcomDate;
use KBM\GyGedcom\Gedcom\GedcomNode;
use KBM\GyGedcom\Gedcom\GedcomVersion;
use KBM\GyGedcom\Gedcom\GedcomWriter;
use KBM\GyGedcom\Tree\FamilyTree;

/**
 * Converts a family tree to a GEDCOM file
 *
 * Tags with a leading underscore are own extensions, which the standard allows and other programs ignore:
 * _COUNTRY and _REGION are the last parts of the name of a place, because GEDCOM has no fields for them there.
 * _POST is the zip code of a place, as in other German programs. Version 5.5.5 does not allow this tag, because POST exists.
 * Therefore, it is _ZIP there. _FAMILY is the family a married name belongs to.
 * _ALT is the alternative text of a photo and _TAKEN its date. Below the link from a person to a photo, _USE tells that the
 * file is not in the field for photos. _TITLE, _CAPTION, _ALT and _CROP are only there if they differ for this person.
 */
final class GedcomExporter
{
    public const PROGRAM = 'GY_GEDCOM';
    /** Reference number of a person: key of the family tree and uid. Most programs keep it, so the person can be recognized later. */
    public const REFERENCE_PATTERN = '/^GY([0-9a-f]{8})-(\d{1,10})$/';
    private const PROGRAM_VERSION = '0.7.0';
    private const MAX_EXAMPLES = 10;
    private const MAX_RELATION_LENGTH = 25;
    private const PHOTO_FOLDER = 'media/';
    private const IMAGE_FORMATS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'tif', 'tiff', 'svg'];

    private FamilyTree $tree;
    private ExportOptions $options;
    /** @var array<string, Family> */
    private array $families = [];
    /** @var array<int, bool> */
    private array $living = [];
    /** @var array<string, GedcomNode> Records of the used sources by identifier */
    private array $sources = [];
    /** @var array<string, string> Identifiers of sources that exist only as text */
    private array $sourceTexts = [];
    /** @var array<int, true> */
    private array $usedLocations = [];
    /** @var array<int, GedcomNode> Records of the used files by uid */
    private array $photoRecords = [];
    /** @var array<string, int> Uids of the used files by path */
    private array $files = [];
    /** @var array<int, true> Files that also belong to somebody whose data is not exported completely */
    private array $protectedFiles = [];
    /** @var array<string, array{count:int, examples:list<string>}> */
    private array $remarks = [];

    public function __construct(
        private readonly FamilyBuilder $familyBuilder,
        private readonly LivingPeopleFinder $livingPeopleFinder,
        private readonly DateFormatter $dateFormatter,
        private readonly GedcomWriter $gedcomWriter
    ) {
    }

    public function export(FamilyTree $tree, ExportOptions $options, \DateTimeImmutable $now, string $fileName): ExportResult
    {
        $this->tree = $tree;
        $this->options = $options;
        $this->sources = $this->sourceTexts = $this->usedLocations = $this->remarks = $this->photoRecords = $this->files = $this->protectedFiles = [];
        $this->living = $this->livingPeopleFinder->find($tree, $options->livingAge, (int)$now->format('Y'));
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
        foreach ($tree->photos as $uid => $photos) {
            if (!isset($tree->people[$uid]) || !$this->isComplete($uid)) {
                $this->protectedFiles += array_fill_keys(array_column($photos, 'file'), true);
            }
        }
        $personRecords = $this->buildPeople($relations);

        $records = [
            $this->buildHeader($now, $fileName),
            $this->buildSubmitter(),
            ...$personRecords,
            ...array_values($familyRecords),
            ...array_values($this->sources),
            ...array_values($this->photoRecords),
        ];
        if ($tree->hiddenPeople > 0) {
            $this->remarks['hidden'] = ['count' => $tree->hiddenPeople, 'examples' => []];
        }

        return new ExportResult(
            $this->gedcomWriter->write($records, $options->version),
            [
                'people' => count($personRecords),
                'families' => count($familyRecords),
                'places' => count($this->usedLocations),
                'sources' => count($this->sources),
                'media' => count($this->files),
            ],
            $this->remarks,
            $this->files,
            array_sum(array_map(static fn (int $uid): int => $tree->files[$uid]['size'], $this->files))
        );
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
            $record->add('SEX', $this->getSex((string)$person['gender'], $uid));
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
            }
            foreach ($ownFamilies[$uid] ?? [] as $family) {
                $record->add('FAMS', '', $family->id);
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
        $given = $this->cleanName($this->tree->getLinkedNames('first_name', 'givennames', $uid));
        $surname = $this->cleanName($this->tree->getName('surnames', $person['birth_name']));
        $prefix = $this->tree->getLinkedNames('title', 'titles', $uid);
        $suffix = trim($this->tree->getLinkedNames('name_suffix', 'namesuffixes', $uid) . ' ' . $this->tree->getLinkedNames('title_suffix', 'titlesuffixes', $uid));

        $fullName = $this->join(' ', $prefix, $given, $surname === '' ? '' : '/' . $surname . '/', $suffix);
        $nickname = trim((string)$person['nickname']);
        if ($fullName !== '' || $nickname !== '') {
            $name = $record->add('NAME', $fullName);
            // Several titles are separated by commas here, but not in the full name.
            $prefix = $this->tree->getLinkedNames('title', 'titles', $uid, ', ');
            $suffix = $this->join(', ', $this->tree->getLinkedNames('name_suffix', 'namesuffixes', $uid, ', '), $this->tree->getLinkedNames('title_suffix', 'titlesuffixes', $uid, ', '));
            foreach (['NPFX' => $prefix, 'GIVN' => $given, 'SURN' => $surname, 'NSFX' => $suffix, 'NICK' => $nickname] as $tag => $part) {
                $this->addText($name, $tag, $part);
            }
        }

        $marriages = array_values(array_filter($families, static fn (Family $family): bool => $family->marriage !== null));
        foreach ($marriages as $family) {
            $field = $family->husband === $uid ? 'm_marriage_name' : 'f_marriage_name';
            $marriedName = $this->cleanName($this->tree->getName('surnames', $family->marriage[$field] ?? ''));
            if ($marriedName === '' || $marriedName === $surname) {
                continue;
            }
            $name = $record->add('NAME', $this->join(' ', $given, '/' . $marriedName . '/'));
            $name->add('TYPE', 'married');
            $this->addText($name, 'GIVN', $given);
            $name->add('SURN', $marriedName);
            if (count($marriages) > 1) {
                $name->add('_FAMILY', $family->id);
            }
        }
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
            }
            if ($node->children !== []) {
                $record->children[] = $node;
            }
        }
        foreach (FamilyTree::getUids($person['profession']) as $uid) {
            $this->addText($record, 'OCCU', $this->tree->names['profession'][$uid] ?? '');
        }
        $this->addText($record, 'RELI', $this->tree->getName('denomination', $person['denomination']));
        $this->addText($record, 'EDUC', $person['education']);
        $this->addResidences($record, $person);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function buildEvent(string $tag, array $row, string $event, string $label): GedcomNode
    {
        $node = new GedcomNode($tag);
        $value = static fn (string $part): int => (int)$row[$event . '_' . $part];
        $precision = DatePrecision::tryFrom($value('precision')) ?? DatePrecision::Exactly;
        $date = $this->dateFormatter->format(new GedcomDate(
            $precision,
            $value('day'),
            $value('month'),
            $value('year'),
            $value('day_two'),
            $value('month_two'),
            $value('year_two')
        ));
        if ($date !== '') {
            $node->add('DATE', $date);
            if ($precision === DatePrecision::Between && $value('year') > 0 && $value('year_two') === 0) {
                $this->addRemark('between', $label . ': ' . $date);
            }
        }
        $this->addPlace($node, FamilyTree::getUid($row[$event . '_location']));
        foreach (FamilyTree::getUids($row[$event . '_source']) as $uid) {
            $this->addSource($node, $uid);
        }

        return $node;
    }

    private function addPlace(GedcomNode $node, int $uid): void
    {
        $location = $this->tree->locations[$uid] ?? null;
        // A place may be only a country.
        $name = $location === null ? '' : $this->join(', ', $location['city'], $location['region_name'], $location['city'] === $location['country_name'] ? '' : $location['country_name']);
        if ($name === '') {
            return;
        }
        $this->usedLocations[$uid] = true;
        $place = $node->add('PLAC', $name);
        $latitude = str_replace(',', '.', trim((string)$location['latitude']));
        $longitude = str_replace(',', '.', trim((string)$location['longitude']));
        if (is_numeric($latitude) && is_numeric($longitude)) {
            $map = $place->add('MAP');
            $map->add('LATI', ((float)$latitude < 0 ? 'S' : 'N') . ltrim($latitude, '+-'));
            $map->add('LONG', ((float)$longitude < 0 ? 'W' : 'E') . ltrim($longitude, '+-'));
        }
        $this->addText($place, $this->options->version === GedcomVersion::V555 ? '_ZIP' : '_POST', $this->getZip($location));
        $this->addText($place, '_REGION', $location['region_name']);
        $this->addText($place, '_COUNTRY', $location['country_name']);
        $this->addText($place, 'NOTE', $this->join("\n", $location['lo_comment'], $location['location_link']));
    }

    private function addSource(GedcomNode $node, int $uid): void
    {
        $source = $this->tree->sources[$uid] ?? null;
        if ($source === null) {
            return;
        }
        $id = 'S' . $uid;
        if (!isset($this->sources[$id])) {
            $this->sources[$id] = new GedcomNode('SOUR', '', $id);
            $this->addText($this->sources[$id], 'TITL', $source['source']);
            $this->addText($this->sources[$id], 'NOTE', $this->join("\n", $source['s_comment'], $source['source_link']));
        }
        $node->add('SOUR', '', $id);
    }

    private function addPhotos(GedcomNode $record, int $uid): void
    {
        $photos = $this->tree->photos[$uid] ?? [];
        if ($photos !== [] && !$this->options->withPhotos) {
            $this->addRemark('files', $this->getLabel($uid), count($photos));
            return;
        }
        foreach ($photos as $photo) {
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
                $link->add('_USE', $photo['field'] === 'media' ? 'media' : 'poster');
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
        }
        $record->add('SOUR', '', $id);
    }

    /**
     * Places where a person lived, and the address
     *
     * @param array<string, mixed> $person
     */
    private function addResidences(GedcomNode $record, array $person): void
    {
        $uid = (int)$person['uid'];
        $residences = [];
        foreach (FamilyTree::getUids($person['life_location']) as $location) {
            $residences[$location] = new GedcomNode('RESI');
            $this->addPlace($residences[$location], $location);
        }

        $cityUid = FamilyTree::getUid($person['city']);
        $city = $this->tree->locations[$cityUid] ?? null;
        $contact = new GedcomNode('RESI');
        $zip = $city === null ? '' : $this->getZip($city);
        $text = $this->join("\n", $person['address'], $city === null ? '' : $this->join(' ', $zip, trim((string)$city['city']) ?: trim((string)$city['region_name']) ?: $city['country_name']));
        if ($text !== '') {
            if ($this->options->withContacts || !isset($this->living[$uid])) {
                if ((int)$person['address_in_use'] === 1) {
                    $contact->add('TYPE', 'current address');
                }
                $address = $contact->add('ADDR', $text);
                if ($city !== null) {
                    $this->addText($address, 'CITY', $city['city']);
                    $this->addText($address, 'STAE', $city['region_name']);
                    $this->addText($address, 'POST', $zip);
                    $this->addText($address, 'CTRY', $city['country_name']);
                }
            } else {
                $this->addRemark('contacts');
            }
        }
        foreach (['phone' => 'PHON', 'mobile' => 'PHON', 'email' => 'EMAIL'] as $field => $tag) {
            if (trim((string)$person[$field]) === '') {
                continue;
            }
            if ($this->options->withContacts) {
                $this->addText($contact, $tag, $person[$field]);
            } else {
                $this->addRemark('contacts');
            }
        }

        if ($contact->children !== [] && isset($residences[$cityUid])) {
            // Other programs show the place and the address as one entry then.
            array_unshift($contact->children, ...$residences[$cityUid]->children);
            $residences[$cityUid] = $contact;
        } else {
            $residences[] = $contact;
        }
        foreach ($residences as $residence) {
            if ($residence->children !== []) {
                $record->children[] = $residence;
            }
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
            if ($node !== null) {
                $record->children[] = $node;
            }
        }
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
        return trim(preg_replace('/\s+/u', ' ', str_replace('/', '-', $name)) ?? '');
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
