<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tests\Unit\Export;

use KBM\GyGedcom\Export\ExportOptions;
use KBM\GyGedcom\Export\ExportResult;
use KBM\GyGedcom\Export\FamilyBuilder;
use KBM\GyGedcom\Export\GedcomExporter;
use KBM\GyGedcom\Export\LivingPeople;
use KBM\GyGedcom\Export\LivingPeopleFinder;
use KBM\GyGedcom\Export\OrphanFinder;
use KBM\GyGedcom\Gedcom\DateFormatter;
use KBM\GyGedcom\Gedcom\DateParser;
use KBM\GyGedcom\Gedcom\GedcomVersion;
use KBM\GyGedcom\Gedcom\GedcomWriter;
use KBM\GyGedcom\Import\ImportPlan;
use KBM\GyGedcom\Import\RecordDraft;
use KBM\GyGedcom\Tests\Unit\TestEnvironment;
use KBM\GyGedcom\Tree\EventTypes;
use KBM\GyGedcom\Tree\FamilyTree;
use PHPUnit\Framework\TestCase;

final class GedcomExporterTest extends TestCase
{
    public function testReferenceNumbersAreReadAgain(): void
    {
        $text = $this->export($this->buildTree(), new ExportOptions(treeKey: '0a1b2c3d'))->content;
        $plan = TestEnvironment::plan(TestEnvironment::parse($text));

        self::assertStringContainsString("1 REFN GY0a1b2c3d-1\r\n2 TYPE GY_GEDCOM", str_replace(["\r\n", "\n"], ["\n", "\r\n"], $text));
        self::assertSame([['tree' => '0a1b2c3d', 'uid' => 1]], $plan->references['I1']);
        self::assertStringNotContainsString('REFN', (string)($plan->people['I1']->fields['comment'] ?? ''));
    }

    public function testPersonWithAllData(): void
    {
        $text = $this->export($this->buildTree(), new ExportOptions(livingPeople: LivingPeople::Complete, withContacts: true))->content;

        $this->assertLines(<<<'GED'
            0 @I1@ INDI
            1 NAME Dr. Anna Maria /Selmer/ Jr.
            2 NPFX Dr.
            2 GIVN Anna Maria
            2 SURN Selmer
            2 NSFX Jr.
            2 NICK Anni
            2 _RUFNAME Maria
            1 NAME Anna Maria /Eisen/
            2 TYPE married
            2 GIVN Anna Maria
            2 SURN Eisen
            1 SEX F
            1 BIRT
            2 DATE ABT 1850
            3 _DATE 3 0.0.1850 0.0.0
            2 PLAC Wadern, Saarland, Deutschland
            3 MAP
            4 LATI N49.5
            4 LONG W6.25
            3 _POST 66687
            3 _REGION Saarland
            3 _COUNTRY Deutschland
            3 NOTE Ortsteil
            3 _LOC @P4@
            2 SOUR @S7@
            1 DEAT
            2 CAUS Fieber
            1 OCCU Magd
            1 RELI katholisch
            1 RESI
            2 PLAC Wadern, Saarland, Deutschland
            3 MAP
            4 LATI N49.5
            4 LONG W6.25
            3 _POST 66687
            3 _REGION Saarland
            3 _COUNTRY Deutschland
            3 NOTE Ortsteil
            3 _LOC @P4@
            2 TYPE current address
            2 ADDR Weg 1
            3 CONT 66687 Wadern
            3 CITY Wadern
            3 STAE Saarland
            3 POST 66687
            3 CTRY Deutschland
            3 _LOC @P4@
            2 PHON 0123
            3 _TYPE phone
            2 EMAIL a@@b.de
            1 FAMS @F1@
            1 SOUR @ST1@
            1 NOTE one
            2 CONT two
            GED, $text);
        $this->assertLines("0 @S7@ SOUR\n1 TITL Kirchenbuch", $text);
        $this->assertLines("0 @ST1@ SOUR\n1 TITL Tante", $text);
    }

    public function testFamiliesAndFosterParents(): void
    {
        $text = $this->export($this->buildTree(), new ExportOptions(livingPeople: LivingPeople::Complete))->content;

        $this->assertLines(<<<'GED'
            0 @F1@ FAM
            1 HUSB @I2@
            1 WIFE @I1@
            1 CHIL @I3@
            1 CHIL @I4@
            1 MARR
            2 DATE 1870
            1 DIV Y
            1 NOTE kirchlich
            GED, $text);
        $this->assertLines("1 FAMC @F1@\n2 PEDI foster\n2 NOTE seit 1990", $text);
        $this->assertLines("1 ASSO @I2@\n2 RELA Taufpate", $text);
    }

    public function testFosterParentsWhoAreNoCouple(): void
    {
        $tree = $this->buildTree();
        $relations = [
            1 => ['uid' => 1, 'rself' => '4', 'relation' => '3', 'r_comment' => 'Pflegevater'],
            2 => ['uid' => 2, 'rself' => '3', 'relation' => '1', 'r_comment' => 'Adoptivmutter'],
            3 => ['uid' => 3, 'rself' => '3', 'relation' => '2', 'r_comment' => 'Adoptivvater'],
        ];
        $text = $this->export(
            new FamilyTree($tree->people, $tree->marriages, $relations, $tree->locations, $tree->sources, $tree->names, $tree->links),
            new ExportOptions(livingPeople: LivingPeople::Complete)
        )->content;

        $this->assertLines("0 @F2@ FAM\n1 HUSB @I3@\n1 CHIL @I4@", $text);
        $this->assertLines("1 FAMC @F2@\n2 PEDI foster", $text);
        // The child is already connected with this family.
        $this->assertLines("1 ASSO @I1@\n2 RELA Adoptivmutter\n1 ASSO @I2@\n2 RELA Adoptivvater", $text);
    }

    public function testAddressWithItsOwnDetails(): void
    {
        $tree = $this->buildTree();
        $people = $tree->people;
        $people[1] = [...$people[1], 'address_zip' => 'SW1A 1AA', 'address_latitude' => '49.25', 'address_longitude' => '-6.5'];
        $people[2] = [...$people[2], 'city' => '4', 'address' => 'Weg 2'];
        $people[3] = [...$people[3], 'address' => 'Weg 3', 'address_zip' => '01067'];
        $people[4] = [...$people[4], 'address_zip' => '12345', 'address_latitude' => '50.75', 'address_longitude' => '6'];
        $tree = new FamilyTree($people, $tree->marriages, [], $tree->locations, $tree->sources, $tree->names, $tree->links);

        $text = $this->export($tree, new ExportOptions(livingPeople: LivingPeople::Complete, withContacts: true))->content;
        $this->assertLines("2 ADDR Weg 1\n3 CONT SW1A 1AA Wadern\n3 CITY Wadern\n3 STAE Saarland\n3 POST SW1A 1AA\n3 CTRY Deutschland\n3 _LOC @P4@\n3 _MAP\n4 LATI N49.25\n4 LONG W6.5", $text);
        $private = $this->export($tree, new ExportOptions(livingPeople: LivingPeople::Complete))->content;
        // Person 4 is alive.
        self::assertStringNotContainsString('50.75', $private);
        self::assertStringNotContainsString('12345', $private);

        foreach (GedcomVersion::cases() as $version) {
            $plan = $this->exportAndRead($tree, $version);
            $getAddress = static fn (string $id): array => array_map(
                static fn (string $field): string => (string)($plan->people[$id]->fields[$field] ?? ''),
                ['address', 'address_zip', 'address_latitude', 'address_longitude']
            );
            self::assertSame(['Weg 1', 'SW1A 1AA', '49.25', '-6.5'], $getAddress('I1'));
            self::assertSame(['Weg 2', '', '', ''], $getAddress('I2'));
            self::assertSame(['Weg 3', '01067', '', ''], $getAddress('I3'));
            self::assertSame(['', '12345', '50.75', '6'], $getAddress('I4'));
            self::assertSame($plan->people['I1']->getKey('city'), $plan->people['I2']->getKey('city'));
            self::assertCount(1, $plan->places);
        }
    }

    public function testResidences(): void
    {
        $tree = $this->buildTree();
        $residence = ['event_type' => 'residence', 'event_name' => '', 'comment' => ''] + $this->event('event');
        $events = [EventTypes::PERSON => [
            4 => [['uid' => 1, 'event_text' => 'Weg 9, 01067', 'event_location' => '4'] + $residence, ['uid' => 2, 'event_text' => '', 'event_location' => '4', 'event_year' => 1995] + $residence],
            2 => [['uid' => 3, 'event_text' => '', 'event_location' => '4'] + $residence],
        ]];
        $tree = new FamilyTree($tree->people, [], [], $tree->locations, $tree->sources, $tree->names, $tree->links, events: $events, eventTypes: TestEnvironment::eventTypes());

        // Person 4 is alive, so the street is private.
        $private = $this->export($tree, new ExportOptions(livingPeople: LivingPeople::Complete))->content;
        self::assertStringNotContainsString('Weg 9', $private);
        $this->assertLines("1 RESI\n2 _TYPE residence\n2 PLAC Wadern", $private);

        foreach (GedcomVersion::cases() as $version) {
            $plan = $this->exportAndRead($tree, $version);
            self::assertSame(['Weg 9, 01067', ''], array_map(static fn (RecordDraft $event): string => (string)$event->fields['event_text'], $plan->people['I4']->events));
            self::assertSame(1995, $plan->people['I4']->events[1]->fields['event_year']);
            self::assertCount(1, $plan->people['I2']->events);
            self::assertSame([], $plan->people['I1']->events);
            self::assertCount(1, $plan->places);
        }
    }

    public function testNothingIsLostAfterTheImport(): void
    {
        $tree = $this->buildTree();
        $people = $tree->people;
        $people[2] = [...$people[2], 'address_in_use' => 1, 'phone' => '0178 1234', 'mobile' => '0044 77', 'source_general' => str_repeat('Tante Anna ', 30)];
        $marriage = [...$tree->marriages[5], 'f_marriage_name' => '1'];
        $sources = [7 => ['uid' => 7, 'source' => 'Wikipedia', 's_comment' => "one\nhttps://a.de/1", 'source_link' => 'https://a.de/2']];
        foreach (GedcomVersion::cases() as $version) {
            $text = $this->export(
                new FamilyTree($people, [5 => $marriage], [], $tree->locations, $sources, $tree->names, $tree->links),
                new ExportOptions($version, LivingPeople::Complete, withContacts: true)
            )->content;
            $plan = TestEnvironment::plan(TestEnvironment::parse($text));

            self::assertSame(1, $plan->people['I2']->fields['address_in_use']);
            self::assertSame('0178 1234', $plan->people['I2']->fields['phone']);
            self::assertSame('0044 77', $plan->people['I2']->fields['mobile']);
            self::assertSame(trim($people[2]['source_general']), $plan->people['I2']->fields['source_general']);
            self::assertSame('Selmer', $plan->marriages[0]->getKey('f_marriage_name'));
            // Texts of people are no sources of their own.
            self::assertSame(['S7'], array_keys($plan->sources));
            self::assertSame(['source' => 'Wikipedia', 's_comment' => "one\nhttps://a.de/1", 'source_link' => 'https://a.de/2'], $plan->sources['S7']->fields);
            self::assertSame([], $plan->withoutField);
        }
    }

    public function testDetailsOfSources(): void
    {
        $tree = $this->buildTree();
        $details = [
            7 => ['author' => 'Anna Eisen', 'publication' => "Trier\n1880", 'archive' => 'Pfarramt Wadern', 'call_number' => '12/3'],
            8 => ['author' => '', 'publication' => '', 'archive' => 'Pfarramt Wadern', 'call_number' => ''],
            9 => ['author' => '', 'publication' => '', 'archive' => '', 'call_number' => '5'],
        ];
        $sources = [];
        foreach ($details as $uid => $fields) {
            $sources[$uid] = ['uid' => $uid, 'source' => 'Book ' . $uid, 's_comment' => '', 'source_link' => ''] + $fields;
        }
        $people = $tree->people;
        $people[2] = [...$people[2], 'birth_source' => '7,8,9'];
        foreach (GedcomVersion::cases() as $version) {
            $text = $this->export(new FamilyTree($people, [], [], $tree->locations, $sources, $tree->names, $tree->links), new ExportOptions($version, LivingPeople::Complete))->content;
            $this->assertLines("0 @S7@ SOUR\n1 TITL Book 7\n1 AUTH Anna Eisen\n1 PUBL Trier\n2 CONT 1880\n1 REPO @R1@\n2 CALN 12/3", $text);
            $this->assertLines("0 @S8@ SOUR\n1 TITL Book 8\n1 REPO @R1@\n0 @S9@ SOUR\n1 TITL Book 9\n1 REPO @R2@\n2 CALN 5\n0 @R1@ REPO\n1 NAME Pfarramt Wadern\n0 @R2@ REPO\n1 NAME [no name]", $text);
            $plan = TestEnvironment::plan(TestEnvironment::parse($text));
            foreach ($details as $uid => $fields) {
                self::assertEquals(['source' => 'Book ' . $uid] + array_filter($fields), array_filter($plan->sources['S' . $uid]->fields));
            }
            self::assertSame([], $plan->withoutField);
        }
    }

    public function testEvents(): void
    {
        $text = $this->export($this->buildTreeWithEvents(), new ExportOptions(livingPeople: LivingPeople::Complete))->content;

        $this->assertLines("1 EMIG\n2 TYPE by ship\n2 DATE FROM 1880 TO 1881\n2 PLAC Wadern", $text);
        $this->assertLines("1 EMIG Y\n2 _TYPE emigration\n1 EMIG\n2 _TYPE move\n2 DATE 1882\n1 EVEN Infantry\n2 TYPE Military Service\n2 _TYPE military_service\n1 OCCU\n2 _TYPE profession", $text);
        $this->assertLines("1 ENGA\n2 DATE 1869\n2 NOTE at home\n1 EVEN\n2 TYPE Partnership\n2 _TYPE other\n2 DATE 1868\n1 NOTE kirchlich", $text);
        self::assertSame(12, $this->export($this->buildTreeWithEvents(), new ExportOptions(livingPeople: LivingPeople::Complete))->counts['events']);
    }

    public function testEventsOfLivingPeopleAreLeftOut(): void
    {
        $tree = $this->buildTree();
        $events = [EventTypes::PERSON => [4 => [$this->buildEventRow('emigration', ['event_year' => 2010])]]];
        $text = $this->export(new FamilyTree($tree->people, $tree->marriages, events: $events, eventTypes: TestEnvironment::eventTypes()), new ExportOptions())->content;

        self::assertStringNotContainsString('EMIG', $text);
    }

    public function testEventsComeBack(): void
    {
        $tree = $this->buildTreeWithEvents();
        foreach (GedcomVersion::cases() as $version) {
            $plan = $this->exportAndRead($tree, $version);
            foreach ([[$tree->events[EventTypes::PERSON][1], $plan->people['I1']], [$tree->events[EventTypes::COUPLE][5], $plan->marriages[0]]] as [$rows, $draft]) {
                self::assertCount(count($rows), $draft->events);
                foreach ($rows as $index => $row) {
                    $event = $draft->events[$index];
                    $expected = $row['event_type'] === 'removed' ? ['event_type' => 'other', 'event_name' => 'removed'] + $row : $row;
                    foreach (array_diff_key($expected, ['uid' => 0, 'event_location' => '', 'event_source' => '']) as $field => $value) {
                        self::assertSame((string)$value, (string)($event->fields[$field] ?? (is_int($value) ? 0 : '')), $index . ' ' . $field);
                    }
                    self::assertSame($row['event_location'] === '', $event->getKey('event_location') === '');
                    self::assertSame($row['event_source'] === '', $event->getKey('event_source') === '');
                }
            }
            // The fields of the person stay as they were.
            self::assertSame(['Magd'], $plan->people['I1']->references['profession']['keys']);
            self::assertCount(1, $plan->people['I1']->references['city']['keys']);
            self::assertArrayNotHasKey('education', $plan->people['I1']->fields);
            self::assertSame(1870, $plan->marriages[0]->fields['marriage_year']);
        }
    }

    public function testFurtherNames(): void
    {
        $tree = $this->buildTreeWithNames();
        $result = $this->export($tree, new ExportOptions(livingPeople: LivingPeople::Complete));

        $this->assertLines("1 NAME Johann Peter /Muster/\n2 TYPE aka\n2 _TYPE aka\n2 GIVN Johann Peter\n2 SURN Muster\n2 SOUR @S7@\n2 NOTE one\n3 CONT two", $result->content);
        $this->assertLines("1 NAME /Hof-Mühle/\n2 TYPE estate\n2 _TYPE house_name\n2 SURN Hof/Mühle\n1 NAME Hans\n2 TYPE aka\n2 _TYPE old_alias", $result->content);
        self::assertSame(5, $result->counts['furtherNames']);
    }

    public function testCallNameHasToBeAGivenName(): void
    {
        $tree = $this->buildTree();
        $people = $tree->people;
        $people[1]['call_name'] = 'Rosa';
        $text = $this->export(new FamilyTree($people, $tree->marriages, $tree->relations, $tree->locations, $tree->sources, $tree->names, $tree->links), new ExportOptions())->content;

        self::assertStringContainsString('2 NICK Anni', $text);
        self::assertStringNotContainsString('_RUFNAME', $text);
    }

    public function testFurtherNamesOfLivingPeopleHaveNoDetails(): void
    {
        $text = $this->export($this->buildTreeWithNames(), new ExportOptions())->content;

        self::assertStringContainsString('Secret', $text);
        self::assertStringNotContainsString('private', $text);
    }

    public function testFurtherNamesComeBack(): void
    {
        $tree = $this->buildTreeWithNames();
        foreach (GedcomVersion::cases() as $version) {
            $plan = $this->exportAndRead($tree, $version);
            $person = $plan->people['I1'];
            self::assertSame($this->exportAndRead($this->buildTree(), $version)->people['I1']->references['first_name'], $person->references['first_name']);
            self::assertSame('Anni', $person->fields['nickname']);
            self::assertSame('Maria', $person->fields['call_name']);
            self::assertCount(4, $person->furtherNames);
            foreach ($tree->furtherNames[1] as $index => $row) {
                $name = $person->furtherNames[$index];
                foreach (['given_names', 'surname'] as $field) {
                    self::assertSame($row[$field], $name->fields[$field]);
                }
                self::assertSame($row['name_type'], $name->fields['name_type']);
                self::assertSame($row['name_source'] === '', $name->getKey('name_source') === '');
            }
            self::assertSame("one\ntwo", $person->furtherNames[0]->fields['comment']);
        }
    }

    public function testSourceDetails(): void
    {
        $result = $this->export($this->buildTreeWithSourceDetails(), new ExportOptions(livingPeople: LivingPeople::Complete));

        $this->assertLines("2 SOUR @S7@\n3 PAGE 174/67\n3 DATA\n4 TEXT born\n5 CONT here\n3 NOTE seen\n4 CONT https://example.org/a\n3 _LINK https://example.org/a\n2 SOUR @S7@\n3 PAGE 175", $result->content);
        self::assertSame(6, $result->counts['sourceDetails']);
    }

    public function testSourceDetailsOfLivingPeopleAreLeftOut(): void
    {
        self::assertStringNotContainsString('private', $this->export($this->buildTreeWithSourceDetails(), new ExportOptions())->content);
    }

    public function testSourceDetailsComeBack(): void
    {
        $tree = $this->buildTreeWithSourceDetails();
        foreach (GedcomVersion::cases() as $version) {
            $plan = $this->exportAndRead($tree, $version);
            $getDetails = static fn (RecordDraft $draft): array => array_map(
                static fn (RecordDraft $detail): array => array_filter([...$detail->fields, 'source' => substr($detail->getKey('source'), 1)], static fn (int|string $value): bool => $value !== ''),
                $draft->sourceDetails
            );
            self::assertSame(['S7'], $plan->people['I1']->references['birth_name_source']['keys']);
            foreach (['person' => $plan->people['I1'], 'marriage' => $plan->marriages[0]] as $table => $draft) {
                $rows = array_map(
                    static fn (array $row): array => array_filter(array_diff_key($row, ['uid' => true]), static fn (string $value): bool => $value !== ''),
                    array_values($tree->sourceDetails[$table])[0]
                );
                self::assertEquals($rows, $getDetails($draft));
            }
        }
    }

    private function buildTreeWithSourceDetails(): FamilyTree
    {
        $tree = $this->buildTree();
        $people = $tree->people;
        $people[1]['birth_name_source'] = $people[4]['birth_name_source'] = '7';
        $build = static fn (string $fact, string $page, string $quote = '', string $link = '', string $comment = ''): array
            => ['uid' => 1, 'fact' => $fact, 'source' => '7', 'page' => $page, 'quote' => $quote, 'source_link' => $link, 'comment' => $comment];

        return new FamilyTree(
            $people,
            $tree->marriages,
            $tree->relations,
            $tree->locations,
            $tree->sources,
            $tree->names,
            $tree->links,
            sourceDetails: [
                'person' => [
                    1 => [$build('name', '9'), $build('birth', '174/67', "born\nhere", 'https://example.org/a', 'seen'), $build('birth', '175')],
                    4 => [$build('name', 'private'), $build('birth', 'private')],
                ],
                'marriage' => [5 => [$build('marriage', '3', '', 'https://example.org/b')]],
            ]
        );
    }

    private function buildTreeWithNames(): FamilyTree
    {
        $tree = $this->buildTree();
        $build = static fn (string $type, string $given, string $surname, string $source = '', string $comment = ''): array
            => ['uid' => crc32($type . $given), 'name_type' => $type, 'given_names' => $given, 'surname' => $surname, 'name_source' => $source, 'comment' => $comment];

        return new FamilyTree(
            $tree->people,
            $tree->marriages,
            $tree->relations,
            $tree->locations,
            $tree->sources,
            $tree->names,
            $tree->links,
            furtherNames: [
                1 => [
                    $build('aka', 'Johann Peter', 'Muster', '7', "one\ntwo"),
                    $build('house_name', '', 'Hof/Mühle'),
                    $build('old_alias', 'Hans', ''),
                    $build('pen_name', 'A. B.', 'von der C'),
                ],
                4 => [$build('aka', '', 'Secret', '', 'private')],
            ],
            nameTypes: TestEnvironment::nameTypes()
        );
    }

    private function buildTreeWithEvents(): FamilyTree
    {
        $tree = $this->buildTree();
        $events = [
            EventTypes::PERSON => [1 => [
                $this->buildEventRow('emigration', ['event_text' => 'by ship', 'event_year' => 1880, 'event_precision' => 7, 'event_year_two' => 1881, 'event_location' => '4', 'event_source' => '7']),
                $this->buildEventRow('emigration'),
                $this->buildEventRow('move', ['event_year' => 1882]),
                $this->buildEventRow('military_service', ['event_text' => 'Infantry']),
                $this->buildEventRow('profession'),
                $this->buildEventRow('education', ['event_text' => 'School', 'event_month' => 5, 'event_day' => 1]),
                $this->buildEventRow('residence', ['event_text' => 'with parents', 'event_location' => '4']),
                $this->buildEventRow('hunt', ['event_text' => 'Deer', 'event_year' => 1890, 'comment' => "one\ntwo"]),
                $this->buildEventRow('wrong', ['event_year' => 1891]),
                $this->buildEventRow('removed', ['event_text' => 'text', 'event_year' => 1892]),
            ]],
            EventTypes::COUPLE => [5 => [
                $this->buildEventRow('engagement', ['event_year' => 1869, 'comment' => 'at home']),
                $this->buildEventRow('other', ['event_name' => 'Partnership', 'event_year' => 1868]),
            ]],
        ];

        return new FamilyTree(
            $tree->people,
            $tree->marriages,
            $tree->relations,
            $tree->locations,
            $tree->sources,
            $tree->names,
            $tree->links,
            events: $events,
            eventTypes: TestEnvironment::eventTypes()
        );
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function buildEventRow(string $type, array $values = []): array
    {
        return [...['uid' => 1, 'event_type' => $type, 'event_name' => '', 'event_text' => '', 'comment' => ''], ...$this->event('event'), ...$values];
    }

    public function testWeddings(): void
    {
        $tree = $this->buildTree();
        $build = fn (array $marriage): FamilyTree => new FamilyTree(
            $tree->people,
            [5 => [...$tree->marriages[5], 'divorced' => 0, 'm_comment' => '', ...$marriage]],
            $tree->relations,
            $tree->locations,
            $tree->sources,
            $tree->names,
            $tree->links,
            events: [EventTypes::COUPLE => [5 => [
                $this->buildEventRow('church_wedding', ['event_text' => 'small', 'event_year' => 1871, 'event_location' => '4', 'comment' => 'in Trier']),
                $this->buildEventRow('civil_wedding'),
            ]]],
            eventTypes: TestEnvironment::eventTypes()
        );

        $result = $this->export($build(['marriage_type' => 'civil']), new ExportOptions(livingPeople: LivingPeople::Complete));
        $this->assertLines("1 MARR\n2 TYPE CIVIL\n2 DATE 1870\n1 MARR\n2 TYPE RELI\n2 _TEXT small\n2 _TYPE church_wedding\n2 DATE 1871\n2 PLAC Wadern, Saarland, Deutschland", $result->content);
        $this->assertLines("1 MARR Y\n2 TYPE CIVIL\n2 _TYPE civil_wedding", $result->content);

        // Everything is the same after the import, also if the couple is not married or the main wedding has no type.
        foreach (['civil' => [1, 'civil', 1870], '' => [1, '', 1870], 'church' => [0, '', 1870]] as $type => [$married, $importedType, $year]) {
            $content = $this->export($build(['marriage_type' => $type, 'married' => $married]), new ExportOptions(livingPeople: LivingPeople::Complete))->content;
            $marriage = TestEnvironment::plan(TestEnvironment::parse($content))->marriages[0];
            self::assertSame([$married, $importedType, $year, ''], [$marriage->fields['married'], $marriage->fields['marriage_type'] ?? '', $marriage->fields['marriage_year'], $marriage->fields['m_comment'] ?? '']);
            self::assertSame(
                [['church_wedding', 'small', 1871, 'in Trier'], ['civil_wedding', '', 0, '']],
                array_map(static fn (RecordDraft $event): array => [$event->fields['event_type'], $event->fields['event_text'], $event->fields['event_year'] ?? 0, $event->fields['comment'] ?? ''], $marriage->events)
            );
        }
    }

    public function testOnlyNamesOfLivingPeople(): void
    {
        $result = $this->export($this->buildTree(), new ExportOptions());

        // Person 4 is living: born in 1990 without any sign of death.
        $this->assertLines("0 @I4@ INDI\n1 NAME Jan /Eisen/\n2 GIVN Jan\n2 SURN Eisen\n1 SEX M\n1 FAMC @F1@\n2 PEDI foster\n1 ASSO @I2@\n2 RELA related\n0 ", $result->content);
        self::assertStringNotContainsString('1990', $result->content);
        self::assertStringNotContainsString('0123', $result->content);
        self::assertStringNotContainsString('a@@b.de', $result->content);
        // The address of a deceased person is no secret.
        self::assertStringContainsString('2 ADDR Weg 1', $result->content);
        self::assertSame(1, $result->remarks['living.names']['count']);
    }

    public function testLivingPeopleAreLeftOut(): void
    {
        $result = $this->export($this->buildTree(), new ExportOptions(livingPeople: LivingPeople::LeaveOut));

        self::assertSame(3, $result->counts['people']);
        self::assertStringNotContainsString('I4@', $result->content);
        self::assertStringNotContainsString('Jan', $result->content);
    }

    public function testFilesAreCorrectInBothVersions(): void
    {
        foreach (GedcomVersion::cases() as $version) {
            $result = $this->export($this->buildTree(), new ExportOptions($version, LivingPeople::Complete, withContacts: true));
            $document = TestEnvironment::parse($result->content);
            $check = TestEnvironment::check($document);

            self::assertSame($version->value, $document->getVersion());
            self::assertSame(['adoptedOrFoster'], array_column($check->messages, 'key'));
            self::assertSame([], $check->withoutField);
            self::assertSame($result->counts['people'], $check->counts['people']);
        }
    }

    public function testMarriedNamesOfSeveralMarriagesAreAssigned(): void
    {
        $tree = new FamilyTree(
            [1 => $this->person(1, ['gender' => 'f']), 2 => $this->person(2, ['gender' => 'm']), 3 => $this->person(3, ['gender' => 'm'])],
            [
                5 => $this->marriage(5, 1, 2, ['marriage_year' => 1880, 'f_marriage_name' => '1']),
                6 => $this->marriage(6, 3, 1, ['marriage_year' => 1870, 'f_marriage_name' => '2']),
            ],
            names: ['surnames' => [1 => 'Late', 2 => 'Early']]
        );
        $text = $this->export($tree, new ExportOptions(livingPeople: LivingPeople::Complete))->content;

        $this->assertLines("1 NAME /Early/\n2 TYPE married\n2 SURN Early\n2 _FAMILY F1\n1 NAME /Late/\n2 TYPE married\n2 SURN Late\n2 _FAMILY F2", $text);
        $this->assertLines("0 @F1@ FAM\n1 HUSB @I3@\n1 WIFE @I1@", $text);
    }

    public function testLivingPeopleAreFoundThroughRelatives(): void
    {
        $people = [
            // Parents of a child born in 1900, without any date
            1 => $this->person(1),
            2 => $this->person(2),
            3 => $this->person(3, ['birth_year' => 1900, 'father' => '1', 'mother' => '2']),
            // Partner of 3, died in 1950
            4 => $this->person(4, ['death_year' => 1950]),
            // Child of 3 may be alive: the mother was born in 1900 and could have children until 1960
            5 => $this->person(5, ['mother' => '3']),
            // Nothing is known at all
            6 => $this->person(6),
            // Baptised in 1980, burial place known
            7 => $this->person(7, ['baptism_year' => 1980]),
            8 => $this->person(8, ['birth_year' => 1980, 'burial_location' => '4']),
            // "After 1800" says nothing about the latest possible year
            9 => $this->person(9, ['birth_year' => 1800, 'birth_precision' => 2]),
        ];
        $tree = new FamilyTree($people, [1 => $this->marriage(1, 3, 4)]);

        self::assertSame([5 => true, 6 => false, 7 => true, 9 => false], (new LivingPeopleFinder())->find($tree, 110, 2026));
    }

    public function testWrongDatesOfRelativesDoNotMakePeopleOlder(): void
    {
        $tree = new FamilyTree([
            1 => $this->person(1, ['birth_year' => 1963, 'mother' => '3']),
            // Born after 1983, but baptised and buried in 1900
            2 => $this->person(2, ['birth_year' => 1983, 'birth_precision' => 2, 'baptism_year' => 1900, 'burial_year' => 1900, 'mother' => '1']),
            3 => $this->person(3, ['birth_year' => 1939]),
            4 => $this->person(4),
        ], [1 => $this->marriage(1, 4, 1)]);

        self::assertSame([1, 3, 4], array_keys((new LivingPeopleFinder())->find($tree, 110, 2026)));
    }

    public function testOwnAncestorDoesNotRunForever(): void
    {
        $tree = new FamilyTree([1 => $this->person(1, ['father' => '2', 'birth_year' => 1990]), 2 => $this->person(2, ['father' => '1'])]);
        (new LivingPeopleFinder())->find($tree, 110, 2026);
        $this->export($tree, new ExportOptions());
        $this->expectNotToPerformAssertions();
    }

    public function testFormValues(): void
    {
        $options = ExportOptions::fromForm(['version' => '9', 'livingPeople' => ['x'], 'livingAge' => '-5', 'withContacts' => 'yes']);

        self::assertEquals(new ExportOptions(), $options);
    }

    public function testVersion555UsesOnlyAllowedTags(): void
    {
        $text = $this->export($this->buildTree(), new ExportOptions(GedcomVersion::V555, LivingPeople::Complete))->content;

        $this->assertLines("3 _ZIP 66687\n3 _REGION Saarland\n3 _COUNTRY Deutschland", $text);
        self::assertStringNotContainsString('_POST', $text);
    }

    public function testPlacesWithTheSameNameStayDifferent(): void
    {
        $place = ['zip' => 0, 'latitude' => '', 'longitude' => '', 'lo_comment' => '', 'location_link' => '', 'country_name' => '', 'region_name' => ''];
        $tree = new FamilyTree(
            [
                1 => $this->person(1, ['death_year' => 1900, 'birth_location' => '1', 'death_location' => '2', 'burial_location' => '3', 'baptism_location' => '4']),
                2 => $this->person(2, ['death_year' => 1900, 'birth_location' => '1', 'city' => '5', 'death_location' => '6']),
            ],
            locations: [
                1 => ['city' => 'Neustadt', 'lo_comment' => 'an der Weinstraße', 'location_link' => 'https://a.example'] + $place,
                2 => ['city' => 'Neustadt', 'lo_comment' => 'im Schwarzwald', 'latitude' => "49° 16' N", 'longitude' => "6° 47' E"] + $place,
                3 => ['city' => '', 'country_name' => 'Deutschland'] + $place,
                4 => ['city' => 'Deutschland', 'country_name' => 'Deutschland'] + $place,
                5 => ['city' => 'Trier', 'zip' => 54290, 'latitude' => '49.75', 'longitude' => '6.6', 'region_name' => '', 'country_name' => 'Deutschland'] + $place,
                6 => ['city' => 'Hof, Saarland', 'region_name' => 'Saarland', 'country_name' => 'Deutschland'] + $place,
            ]
        );

        foreach (GedcomVersion::cases() as $version) {
            $plan = $this->exportAndRead($tree, $version);
            $get = static fn (string $person, string $field): array => $plan->places[$plan->people[$person]->getKey($field)]->fields;

            self::assertCount(6, $plan->places);
            self::assertSame($plan->people['I1']->getKey('birth_location'), $plan->people['I2']->getKey('birth_location'));
            self::assertSame(['an der Weinstraße', 'https://a.example'], [$get('I1', 'birth_location')['lo_comment'], $get('I1', 'birth_location')['location_link']]);
            self::assertSame(["49° 16' N", "6° 47' E", 'im Schwarzwald'], [$get('I1', 'death_location')['latitude'], $get('I1', 'death_location')['longitude'], $get('I1', 'death_location')['lo_comment']]);
            self::assertSame(['', 54], [$get('I1', 'burial_location')['city'], $get('I1', 'burial_location')['country']]);
            self::assertSame(['Deutschland', 54], [$get('I1', 'baptism_location')['city'], $get('I1', 'baptism_location')['country']]);
            self::assertSame(['Trier', 54290, '49.75', '6.6'], [$get('I2', 'city')['city'], $get('I2', 'city')['zip'], $get('I2', 'city')['latitude'], $get('I2', 'city')['longitude']]);
            self::assertSame(['Hof, Saarland', 88], [$get('I2', 'death_location')['city'], $get('I2', 'death_location')['region']]);
        }
    }

    public function testNamesKeepTheirPartsAndDetails(): void
    {
        $details = static fn (string $long, string $short = '', string $comment = '', bool $isNobility = false): array => ['long' => $long, 'short' => $short, 'comment' => $comment, 'isNobility' => $isNobility];
        $tree = new FamilyTree(
            [
                1 => $this->person(1, ['death_year' => 1900, 'birth_name' => '1', 'denomination' => '1', 'profession' => '1']),
                2 => $this->person(2, ['death_year' => 1900, 'gender' => 'm']),
            ],
            [1 => $this->marriage(1, 1, 2, ['f_marriage_name' => '2'])],
            names: [
                'givennames' => [1 => 'Anna Maria', 2 => 'Eva'], 'surnames' => [1 => 'Meyer/Maier', 2 => 'Schmidt/Schmitt'], 'titles' => [1 => 'Dr. med.', 2 => 'Baron, Lord', 3 => 'Marquess'],
                'namesuffixes' => [1 => 'Jr.', 2 => 'M.A., B.A.'], 'denomination' => [1 => 'rk'], 'profession' => [1 => 'Magd'],
            ],
            links: ['first_name' => [1 => [1, 2]], 'title' => [1 => [1, 2, 3]], 'name_suffix' => [1 => [1, 2]]],
            nameDetails: [
                'titles' => [1 => $details('Doctor medicinae', 'Dr. med.', "one\ntwo"), 2 => $details('Baron, Lord', 'Baron, Lord'), 3 => $details('Marquess', 'Marquess', '', true)],
                'denomination' => [1 => $details('', 'rk')],
                'profession' => [1 => $details('Magd')],
                'surnames' => [1 => $details('Meyer/Maier', '', 'two spellings')],
            ]
        );
        $plan = $this->exportAndRead($tree);
        $person = $plan->people['I1'];
        $keys = static fn (string $field): array => $person->references[$field]['keys'];

        self::assertSame(['Anna Maria', 'Eva'], $keys('first_name'));
        self::assertSame(['Dr. med.', 'Baron, Lord', 'Marquess'], $keys('title'));
        self::assertSame(['Jr.', 'M.A., B.A.'], $keys('name_suffix'));
        self::assertSame(['Meyer/Maier'], $keys('birth_name'));
        self::assertSame('Schmidt/Schmitt', $plan->marriages[0]->getKey('f_marriage_name'));
        self::assertSame(['long' => 'Doctor medicinae', 'short' => 'Dr. med.', 'comment' => "one\ntwo"], $plan->nameDetails['titles']['Dr. med.']);
        self::assertSame(['isNobility' => true], $plan->nameDetails['titles']['Marquess']);
        self::assertSame(['long' => '', 'short' => 'rk', 'comment' => ''], $plan->nameDetails['denomination']['rk']);
        self::assertSame('two spellings', $plan->nameDetails['surnames']['Meyer/Maier']['comment']);
        self::assertArrayNotHasKey('profession', $plan->nameDetails);
        self::assertSame('', $person->fields['comment'] ?? '');
    }

    public function testNamesAndPlacesKeepTheirSource(): void
    {
        $tree = new FamilyTree(
            [1 => $this->person(1, ['death_year' => 1900, 'birth_name' => '1', 'birth_location' => '7'])],
            [],
            locations: [7 => ['uid' => 7, 'city' => 'Trier', 'zip' => 0, 'latitude' => '', 'longitude' => '', 'lo_comment' => '', 'location_link' => '', 'country_name' => 'Deutschland', 'region_name' => '', 'lo_source' => '4']],
            sources: [
                3 => ['uid' => 3, 'source' => 'Explanation of a name', 's_comment' => 'Long text', 'source_link' => ''],
                4 => ['uid' => 4, 'source' => 'Explanation of a place', 's_comment' => '', 'source_link' => 'https://example.org/'],
                5 => ['uid' => 5, 'source' => 'Not used', 's_comment' => '', 'source_link' => ''],
            ],
            names: ['surnames' => [1 => 'Eisen'], 'givennames' => [1 => 'Anna', 2 => 'Eva']],
            links: ['first_name' => [1 => [1, 2]]],
            nameDetails: [
                'surnames' => [1 => ['long' => 'Eisen', 'short' => '', 'comment' => 'From Ida', 'isNobility' => false, 'source' => 3]],
                // Only the source, and a source that does not exist any more
                'givennames' => [
                    1 => ['long' => 'Anna', 'short' => '', 'comment' => '', 'isNobility' => false, 'source' => 3],
                    2 => ['long' => 'Eva', 'short' => '', 'comment' => '', 'isNobility' => false, 'source' => 99],
                ],
            ]
        );
        $plan = $this->exportAndRead($tree);
        $place = $plan->places[$plan->people['I1']->getKey('birth_location')];

        self::assertEqualsCanonicalizing(['S3', 'S4'], array_keys($plan->sources));
        self::assertSame(['From Ida', 'S3'], [$plan->nameDetails['surnames']['Eisen']['comment'], $plan->nameDetails['surnames']['Eisen']['source']]);
        self::assertSame('S3', $plan->nameDetails['givennames']['Anna']['source']);
        self::assertArrayNotHasKey('source', $plan->nameDetails['givennames']['Eva'] ?? []);
        self::assertSame('S4', $place->getKey('lo_source'));
        self::assertSame('', $place->fields['lo_comment'] ?? '');
        self::assertSame('Long text', $plan->sources['S3']->fields['s_comment']);
        self::assertSame([], $plan->withoutField);
    }

    public function testUnusualValuesComeBack(): void
    {
        $dates = [
            ['birth_precision' => 3, 'birth_year' => 1900],
            ['birth_precision' => 0, 'birth_day' => 5, 'birth_month' => 5],
            ['birth_precision' => 0, 'birth_day' => 5, 'birth_year' => 1900, 'birth_year_two' => 1902],
        ];
        $tree = new FamilyTree(array_map(fn (int $uid): array => $this->person($uid, ['gender' => 'd', 'death_year' => 1950, ...$dates[$uid - 1]]), [1 => 1, 2 => 2, 3 => 3]));

        foreach (GedcomVersion::cases() as $version) {
            $plan = $this->exportAndRead($tree, $version);
            foreach ($dates as $index => $date) {
                $fields = $plan->people['I' . ($index + 1)]->fields;
                self::assertEquals(array_filter($date), array_filter(array_intersect_key($fields, $this->event('birth'))));
                self::assertSame('d', $fields['gender']);
                self::assertSame('', $fields['comment'] ?? '');
            }
        }
    }

    public function testDeceasedWithoutYear(): void
    {
        $tree = new FamilyTree([
            1 => $this->person(1, ['birth_year' => 2000, 'deceased' => 1, 'address_in_use' => 1]),
            2 => $this->person(2, ['birth_year' => 2000, 'deceased' => 1, 'death_day' => 5, 'death_month' => 6, 'death_reason' => 'Fieber']),
            3 => $this->person(3, ['birth_year' => 1900, 'deceased' => 1, 'death_year' => 1950]),
        ]);

        self::assertSame([], (new LivingPeopleFinder())->find($tree, 110, 2026));
        $this->assertLines("1 DEAT Y\n1 ", $this->export($tree, new ExportOptions(withContacts: true))->content);
        $plan = $this->exportAndRead($tree);
        self::assertSame([1, 1, 0], array_map(static fn ($person): int => $person->fields['deceased'] ?? 0, array_values($plan->people)));
        self::assertSame([5, 'Fieber'], [$plan->people['I2']->fields['death_day'], $plan->people['I2']->fields['death_reason']]);
        self::assertSame(['', ''], [$plan->people['I1']->fields['comment'] ?? '', $plan->people['I2']->fields['comment'] ?? '']);
    }

    public function testChangedDateOfAnotherProgramWins(): void
    {
        $plan = TestEnvironment::plan(TestEnvironment::parseRecords("0 @I1@ INDI\n1 SEX M\n2 _SEX X\n1 BIRT\n2 DATE 1860\n3 _DATE 3 0.0.1850 0.0.0"));

        self::assertSame(1860, $plan->people['I1']->fields['birth_year']);
        self::assertSame('m', $plan->people['I1']->fields['gender']);
    }

    public function testCouplesKeepStateAndOrder(): void
    {
        $dead = ['death_year' => 1900];
        $tree = new FamilyTree(
            [
                1 => $this->person(1, [...$dead, 'gender' => 'm']), 2 => $this->person(2, $dead), 3 => $this->person(3, $dead), 4 => $this->person(4, $dead),
                5 => $this->person(5, [...$dead, 'father' => '1', 'mother' => '4']),
            ],
            [
                1 => $this->marriage(1, 1, 2, ['marriage_year' => 1850, 'sorting_self' => 2, 'sorting_spouse' => 1]),
                2 => $this->marriage(2, 1, 3, ['marriage_year' => 1860, 'married' => 0, 'divorced' => 1, 'sorting_self' => 1, 'sorting_spouse' => 1]),
            ]
        );
        $plan = $this->exportAndRead($tree);

        // The parents of the child have no marriage record.
        self::assertCount(2, $plan->marriages);
        $marriages = array_column(array_map(static fn ($marriage): array => [$marriage->getKey('spouse'), $marriage], $plan->marriages), 1, 0);
        self::assertSame([1, 0, 2], [$marriages['I2']->fields['married'], $marriages['I2']->fields['divorced'], $marriages['I2']->positions['self']]);
        self::assertSame([0, 1, 1], [$marriages['I3']->fields['married'], $marriages['I3']->fields['divorced'], $marriages['I3']->positions['self']]);
        self::assertSame('I4', $plan->people['I5']->getKey('mother'));
    }

    public function testFosterParentsKeepTheirOwnComments(): void
    {
        $comments = ['I1' => 'Foster mother since 1960', 'I2' => 'Pflegevater bis 1950'];
        $tree = $this->buildTree();
        $relations = [];
        foreach ($comments as $id => $comment) {
            $relations[] = ['uid' => count($relations) + 1, 'rself' => '4', 'relation' => substr($id, 1), 'r_comment' => $comment];
        }
        $plan = $this->exportAndRead(new FamilyTree($tree->people, $tree->marriages, array_combine([1, 2], $relations)));

        self::assertSame($comments['I2'], $plan->relations[0]->getKey('relation') === 'I2' ? $plan->relations[0]->fields['r_comment'] : $plan->relations[1]->fields['r_comment']);
        self::assertEqualsCanonicalizing($comments, array_map(static fn ($relation): string => $relation->fields['r_comment'], $plan->relations));
    }

    public function testPhotos(): void
    {
        $photo = static fn (int $file, array $values = []): array => [...['uid' => $file, 'file' => $file, 'field' => 'image', 'title' => null, 'description' => null, 'alternative' => null, 'crop' => ''], ...$values];
        $file = static fn (string $name, array $values = []): array => [...['name' => $name, 'extension' => strtolower(pathinfo($name, PATHINFO_EXTENSION)), 'size' => 10, 'isAvailable' => true, 'title' => '', 'description' => '', 'alternative' => '', 'date' => ''], ...$values];
        $whole = '{"default":{"cropArea":{"x":0,"y":0,"width":1,"height":1},"selectedRatio":"NaN","focusArea":null}}';
        $part = '{"default":{"cropArea":{"x":0.1,"y":0,"width":0.5,"height":1}}}';
        $tree = new FamilyTree(
            [1 => $this->person(1, ['death_year' => 1900]), 2 => $this->person(2, ['birth_year' => 2000]), 3 => $this->person(3, ['death_year' => 1901])],
            photos: [
                1 => [$photo(10, ['crop' => $whole]), $photo(11, ['title' => 'Own', 'description' => '', 'crop' => $part]), $photo(12), $photo(13), $photo(14, ['field' => 'media']), $photo(10, ['uid' => 20, 'field' => 'poster', 'posterOf' => 14]), $photo(12, ['uid' => 21, 'field' => 'media']), $photo(10, ['uid' => 22, 'field' => 'poster', 'posterOf' => 21])],
                2 => [$photo(12)],
                3 => [$photo(10)],
                9 => [$photo(15)],
            ],
            files: [
                10 => $file('Anna.jpg', ['title' => 'Anna', 'description' => "Hof\nTrier", 'alternative' => 'Hof', 'date' => 'ca. 1895']),
                11 => $file('anna.JPG', ['date' => '24.12.1899', 'description' => 'Kirche']), 12 => $file('group.jpg'), 13 => $file('lost.jpg', ['isAvailable' => false]), 14 => $file('a.pdf'), 15 => $file('hidden.jpg'),
            ]
        );
        $result = $this->export($tree, new ExportOptions(withPhotos: true));

        self::assertSame(['media/Anna.jpg' => 10, 'media/anna-2.JPG' => 11, 'media/a.pdf' => 14], $result->files);
        self::assertSame(30, $result->fileSize);
        self::assertSame(['protectedFiles' => 2, 'missingFiles' => 1], array_intersect_key(array_map(static fn (array $remark): int => $remark['count'], $result->remarks), ['protectedFiles' => 1, 'missingFiles' => 1, 'files' => 1]));
        $this->assertLines("1 OBJE @O10@\n1 OBJE @O11@\n2 _TITLE Own\n2 _CAPTION\n2 _CROP " . $part . "\n1 OBJE @O14@\n2 _USE media\n1 OBJE @O10@\n2 _USE poster\n0 @I2@", $result->content);
        $this->assertLines("0 @O10@ OBJE\n1 FILE media/Anna.jpg\n2 FORM jpg\n3 TYPE photo\n2 TITL Anna\n1 NOTE Hof\n2 CONT Trier\n1 _ALT Hof\n1 _TAKEN ABT 1895\n0 @O11@", $result->content);
        $this->assertLines("1 NOTE Kirche\n1 _TAKEN 24 DEC 1899\n", $result->content);

        $result = $this->export($tree, new ExportOptions());
        self::assertStringNotContainsString('OBJE', $result->content);
        self::assertSame(9, $result->remarks['files']['count']);
    }

    public function testMaximumAge(): void
    {
        $tree = new FamilyTree([
            1 => $this->person(1, ['birth_year' => 1926]),
            2 => $this->person(2, ['birth_year' => 1925]),
            3 => $this->person(3, ['birth_year' => 1900, 'address_in_use' => 1]),
        ]);

        self::assertSame([1 => true, 3 => true], (new LivingPeopleFinder())->find($tree, 100, 2026));
        self::assertSame(90, ExportOptions::fromForm([], 90)->livingAge);
    }

    public function testOrphansAreExportedByDefault(): void
    {
        $tree = $this->buildTreeWithOrphans();
        $result = $this->export($tree, new ExportOptions(livingPeople: LivingPeople::Complete));

        self::assertSame(['person', 'denomination', 'titles'], array_column($result->orphans, 'table'));
        self::assertSame([4, 11, 12], array_column($result->orphans[0]['items'], 'uid'));
        self::assertSame(['', 'Person 12', 'Person 11'], array_column($result->orphans[0]['items'], 'info'));
        self::assertSame(['Dr. med. / Doktor'], array_column($result->orphans[2]['items'], 'title'));
        self::assertSame(6, $result->counts['people']);
        self::assertSame(3, $result->counts['unusedNames']);

        $plan = TestEnvironment::plan(TestEnvironment::parse($result->content));
        self::assertSame(['katholisch', 'lutherisch', 'mennonitisch'], array_keys($plan->names['denomination']));
        self::assertTrue($plan->names['titles']['Dr. med.']);
        self::assertSame(['isNobility' => true, 'long' => 'Doktor', 'short' => 'Dr. med.', 'comment' => 'Arzt'], $plan->nameDetails['titles']['Dr. med.']);
        self::assertSame('lu', $plan->nameDetails['denomination']['lutherisch']['short']);
    }

    public function testOrphansCanBeSkipped(): void
    {
        // The second person is no orphan, so nobody can skip them.
        $skipped = ['person' => [2, 4, 11], 'denomination' => [8], 'titles' => [9]];
        $result = $this->export($this->buildTreeWithOrphans(), new ExportOptions(livingPeople: LivingPeople::Complete, skipped: $skipped));

        self::assertSame([true, true, false], array_column($result->orphans[0]['items'], 'isSkipped'));
        self::assertSame([1, 1, 0], array_column($result->orphans, 'exported'));
        self::assertSame(4, $result->counts['people']);
        self::assertStringContainsString('@I12@ INDI', $result->content);
        self::assertStringNotContainsString('@I11@', $result->content);
        self::assertStringNotContainsString('@I4@', $result->content);
        self::assertStringNotContainsString('mennonitisch', $result->content);
        self::assertStringNotContainsString('Dr. med.', $result->content);
    }

    public function testSkippedPeopleDoNotRevealPhotos(): void
    {
        $tree = $this->buildTree();
        $photo = ['uid' => 1, 'file' => 5, 'field' => 'image', 'title' => null, 'description' => null, 'alternative' => null, 'crop' => ''];
        $file = ['name' => 'a.jpg', 'extension' => 'jpg', 'size' => 1, 'sha1' => '', 'isAvailable' => true, 'title' => '', 'description' => '', 'alternative' => '', 'date' => ''];
        // Person 4 is living and unconnected, person 2 is dead.
        $tree = new FamilyTree($tree->people, $tree->marriages, [], $tree->locations, $tree->sources, $tree->names, $tree->links, photos: [2 => [$photo], 4 => [$photo]], files: [5 => $file]);
        $skipped = ['person' => [4]];

        self::assertSame([], $this->export($tree, new ExportOptions(withPhotos: true, skipped: $skipped))->files);
        self::assertSame([5], array_values($this->export($tree, new ExportOptions(livingPeople: LivingPeople::Complete, withPhotos: true, skipped: $skipped))->files));
    }

    public function testLivingOrphansAreNotListedIfTheyAreLeftOut(): void
    {
        $result = $this->export($this->buildTreeWithOrphans(), new ExportOptions(livingPeople: LivingPeople::LeaveOut));
        $uids = array_column(array_column($result->orphans, null, 'table')['person']['items'] ?? [], 'uid');

        self::assertNotContains(4, $uids);
    }

    public function testFormWithOrphans(): void
    {
        $options = ExportOptions::fromForm(['orphans' => ['person' => '4,11,12', 'titles' => '9', 'profession' => 'x', 'source' => '7'], 'exported' => ['person' => ['11'], 'titles' => [['9']]]]);

        self::assertSame(['person' => [4, 12], 'titles' => [9]], $options->skipped);
        self::assertSame([], ExportOptions::fromForm(['orphans' => 'x', 'exported' => 'y'])->skipped);
    }

    /**
     * Person 4 is alone, 11 and 12 are a couple. Two denominations and a title are unused, two more belong to another tree.
     */
    private function buildTreeWithOrphans(): FamilyTree
    {
        $tree = $this->buildTree();
        $people = $tree->people + [11 => $this->person(11, ['death_year' => 1900]), 12 => $this->person(12, ['gender' => 'm', 'death_year' => 1900])];
        $details = static fn (string $long, string $short, string $comment = '', bool $isOwn = true, bool $isNobility = false): array
            => ['long' => $long, 'short' => $short, 'comment' => $comment, 'isNobility' => $isNobility, 'isOwn' => $isOwn];
        $names = $tree->names;
        $names['denomination'] = ($names['denomination'] ?? []) + [7 => 'lutherisch', 8 => 'mennonitisch', 10 => 'fremd'];
        $names['titles'] = ($names['titles'] ?? []) + [9 => 'Dr. med.', 10 => 'Fremder'];

        return new FamilyTree(
            $people,
            $tree->marriages + [6 => $this->marriage(6, 11, 12)],
            [],
            $tree->locations,
            $tree->sources,
            $names,
            $tree->links,
            nameDetails: [
                'denomination' => [7 => $details('lutherisch', 'lu'), 8 => $details('mennonitisch', ''), 10 => $details('fremd', '', '', false)],
                'titles' => [9 => $details('Doktor', 'Dr. med.', 'Arzt', true, true), 10 => $details('Fremder', 'Fremder', '', false)],
            ]
        );
    }

    private function export(FamilyTree $tree, ExportOptions $options): ExportResult
    {
        $exporter = new GedcomExporter(new FamilyBuilder(), new LivingPeopleFinder(), new DateFormatter(), new GedcomWriter(), new DateParser(), new OrphanFinder());

        return $exporter->export($tree, $options, new \DateTimeImmutable('2026-12-27 10:00:00'), 'test.ged');
    }

    /**
     * Exports a tree and reads the file again. The own file must not contain anything the import does not know.
     */
    private function exportAndRead(FamilyTree $tree, GedcomVersion $version = GedcomVersion::V551): ImportPlan
    {
        $document = TestEnvironment::parse($this->export($tree, new ExportOptions($version, LivingPeople::Complete, withContacts: true))->content);
        $check = TestEnvironment::check($document);
        self::assertSame([], $check->withoutField);
        self::assertNotContains('unknownRecord', array_column($check->messages, 'key'));

        return TestEnvironment::plan($document);
    }

    private function assertLines(string $expected, string $text): void
    {
        self::assertStringContainsString("\n" . $expected, str_replace("\r\n", "\n", $text));
    }

    private function buildTree(): FamilyTree
    {
        return new FamilyTree(
            [
                1 => $this->person(1, [
                    'gender' => 'f', 'birth_name' => '1', 'nickname' => 'Anni', 'call_name' => 'Maria', 'birth_year' => 1850, 'birth_precision' => 3, 'birth_location' => '4',
                    'birth_source' => 'tx_genealogy_domain_model_source_7', 'death_reason' => 'Fieber', 'profession' => '1', 'denomination' => '1',
                    'city' => '4', 'address' => 'Weg 1', 'address_in_use' => 1, 'phone' => '0123',
                    'email' => 'a@b.de', 'source_general' => "Tante\r\n", 'comment' => "one\r\ntwo",
                ]),
                2 => $this->person(2, ['gender' => 'm', 'birth_name' => '2', 'death_year' => 1900]),
                3 => $this->person(3, ['birth_year' => 1880, 'father' => '2', 'mother' => '1', 'gender' => 'u']),
                4 => $this->person(4, ['birth_year' => 1990, 'gender' => 'm', 'birth_name' => '2', 'comment' => 'geboren 1990']),
            ],
            [5 => $this->marriage(5, 1, 2, ['marriage_year' => 1870, 'divorced' => 1, 'f_marriage_name' => '2', 'm_marriage_name' => '2', 'm_comment' => 'kirchlich'])],
            [
                1 => ['uid' => 1, 'rself' => '4', 'relation' => '2', 'r_comment' => 'Pflegevater'],
                2 => ['uid' => 2, 'rself' => '4', 'relation' => '1', 'r_comment' => 'Pflegemutter seit 1990'],
                3 => ['uid' => 3, 'rself' => '4', 'relation' => '2', 'r_comment' => 'Taufpate'],
            ],
            [4 => ['uid' => 4, 'city' => 'Wadern', 'zip' => 66687, 'latitude' => ' 49.5', 'longitude' => '-6.25', 'lo_comment' => 'Ortsteil', 'location_link' => '', 'country_name' => 'Deutschland', 'region_name' => 'Saarland']],
            [7 => ['uid' => 7, 'source' => 'Kirchenbuch', 's_comment' => '', 'source_link' => '']],
            [
                'surnames' => [1 => 'Selmer', 2 => 'Eisen'], 'givennames' => [1 => 'Anna', 2 => 'Maria', 3 => 'Jan'], 'titles' => [1 => 'Dr.'],
                'namesuffixes' => [1 => 'Jr.'], 'profession' => [1 => 'Magd'], 'denomination' => [1 => 'katholisch'],
            ],
            ['first_name' => [1 => [1, 2], 4 => [3]], 'title' => [1 => [1]], 'name_suffix' => [1 => [1]]]
        );
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function person(int $uid, array $values = []): array
    {
        $person = ['uid' => $uid, 'label_name' => 'Person ' . $uid, 'gender' => 'f', 'mother' => '', 'father' => '', 'image' => 0, 'media' => 0, 'address_in_use' => 0];
        $texts = ['birth_name', 'call_name', 'nickname', 'death_reason', 'profession', 'denomination', 'education', 'city', 'address', 'address_zip', 'address_latitude', 'address_longitude', 'phone', 'mobile', 'email', 'source_general', 'comment'];

        return [...$person, ...array_fill_keys($texts, ''), ...$this->event('birth'), ...$this->event('baptism'), ...$this->event('death'), ...$this->event('burial'), ...$values];
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function marriage(int $uid, int $self, int $spouse, array $values = []): array
    {
        return [
            'uid' => $uid, 'self' => (string)$self, 'spouse' => (string)$spouse, 'married' => 1, 'divorced' => 0, 'm_comment' => '', 'm_marriage_name' => '', 'f_marriage_name' => '',
            ...$this->event('marriage'), ...$this->event('divorce'), ...$values,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function event(string $event): array
    {
        $values = array_fill_keys(['day', 'month', 'year', 'precision', 'day_two', 'month_two', 'year_two'], 0) + ['location' => '', 'source' => ''];

        return array_combine(array_map(static fn (string $key): string => $event . '_' . $key, array_keys($values)), $values);
    }
}
