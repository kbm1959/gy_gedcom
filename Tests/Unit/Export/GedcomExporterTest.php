<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tests\Unit\Export;

use KBM\GyGedcom\Export\ExportOptions;
use KBM\GyGedcom\Export\ExportResult;
use KBM\GyGedcom\Export\FamilyBuilder;
use KBM\GyGedcom\Export\GedcomExporter;
use KBM\GyGedcom\Export\LivingPeople;
use KBM\GyGedcom\Export\LivingPeopleFinder;
use KBM\GyGedcom\Gedcom\DateFormatter;
use KBM\GyGedcom\Gedcom\GedcomVersion;
use KBM\GyGedcom\Gedcom\GedcomWriter;
use KBM\GyGedcom\Tests\Unit\TestEnvironment;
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
            1 NAME Anna Maria /Eisen/
            2 TYPE married
            2 GIVN Anna Maria
            2 SURN Eisen
            1 SEX F
            1 BIRT
            2 DATE ABT 1850
            2 PLAC Wadern, Saarland, Deutschland
            3 MAP
            4 LATI N49.5
            4 LONG W6.25
            3 _POST 66687
            3 _REGION Saarland
            3 _COUNTRY Deutschland
            3 NOTE Ortsteil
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
            2 TYPE current address
            2 ADDR Weg 1
            3 CONT 66687 Wadern
            3 CITY Wadern
            3 STAE Saarland
            3 POST 66687
            3 CTRY Deutschland
            2 PHON 0123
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

    public function testPhotos(): void
    {
        $photo = static fn (int $file, array $values = []): array => [...['file' => $file, 'field' => 'image', 'title' => null, 'description' => null, 'alternative' => null, 'crop' => ''], ...$values];
        $file = static fn (string $name, array $values = []): array => [...['name' => $name, 'extension' => strtolower(pathinfo($name, PATHINFO_EXTENSION)), 'size' => 10, 'isAvailable' => true, 'title' => '', 'description' => '', 'alternative' => '', 'date' => ''], ...$values];
        $whole = '{"default":{"cropArea":{"x":0,"y":0,"width":1,"height":1},"selectedRatio":"NaN","focusArea":null}}';
        $part = '{"default":{"cropArea":{"x":0.1,"y":0,"width":0.5,"height":1}}}';
        $tree = new FamilyTree(
            [1 => $this->person(1, ['death_year' => 1900]), 2 => $this->person(2, ['birth_year' => 2000]), 3 => $this->person(3, ['death_year' => 1901])],
            photos: [
                1 => [$photo(10, ['crop' => $whole]), $photo(11, ['title' => 'Own', 'description' => '', 'crop' => $part]), $photo(12), $photo(13), $photo(14, ['field' => 'media'])],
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
        self::assertSame(['protectedFiles' => 1, 'missingFiles' => 1], array_intersect_key(array_map(static fn (array $remark): int => $remark['count'], $result->remarks), ['protectedFiles' => 1, 'missingFiles' => 1, 'files' => 1]));
        $this->assertLines("1 OBJE @O10@\n1 OBJE @O11@\n2 _TITLE Own\n2 _CAPTION\n2 _CROP " . $part . "\n1 OBJE @O14@\n2 _USE media\n0 @I2@", $result->content);
        $this->assertLines("0 @O10@ OBJE\n1 FILE media/Anna.jpg\n2 FORM jpg\n3 TYPE photo\n2 TITL Anna\n1 NOTE Hof\n2 CONT Trier\n1 _ALT Hof\n1 _TAKEN ABT 1895\n0 @O11@", $result->content);
        $this->assertLines("1 NOTE Kirche\n1 _TAKEN 24 DEC 1899\n", $result->content);

        $result = $this->export($tree, new ExportOptions());
        self::assertStringNotContainsString('OBJE', $result->content);
        self::assertSame(6, $result->remarks['files']['count']);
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

    private function export(FamilyTree $tree, ExportOptions $options): ExportResult
    {
        $exporter = new GedcomExporter(new FamilyBuilder(), new LivingPeopleFinder(), new DateFormatter(), new GedcomWriter());

        return $exporter->export($tree, $options, new \DateTimeImmutable('2026-12-27 10:00:00'), 'test.ged');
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
                    'gender' => 'f', 'birth_name' => '1', 'nickname' => 'Anni', 'birth_year' => 1850, 'birth_precision' => 3, 'birth_location' => '4',
                    'birth_source' => 'tx_genealogy_domain_model_source_7', 'death_reason' => 'Fieber', 'profession' => '1', 'denomination' => '1',
                    'life_location' => '4', 'city' => '4', 'address' => 'Weg 1', 'address_in_use' => 1, 'phone' => '0123',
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
        $texts = ['birth_name', 'nickname', 'death_reason', 'profession', 'denomination', 'education', 'life_location', 'city', 'address', 'phone', 'mobile', 'email', 'source_general', 'comment'];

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
