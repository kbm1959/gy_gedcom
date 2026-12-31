<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tests\Unit\Import;

use KBM\GyGedcom\Import\ImportPlan;
use KBM\GyGedcom\Import\RecordDraft;
use KBM\GyGedcom\Tests\Unit\TestEnvironment;
use KBM\GyGedcom\Tree\EventTypes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImportPlanBuilderTest extends TestCase
{
    public function testPerson(): void
    {
        $plan = $this->plan(<<<'GED'
            0 @I1@ INDI
            1 NAME Dr. Anna Maria /von Selmer/ Jr.
            2 NPFX Dr., Dipl.-Ing.
            2 GIVN Anna Maria
            2 SPFX von
            2 SURN Selmer
            2 NSFX Jr.
            2 NICK Anni
            1 SEX F
            1 BIRT
            2 DATE BET 1 JAN 1850 AND 1855
            2 PLAC Wadern, Saarland, Germany
            3 MAP
            4 LATI N49.5
            4 LONG W6.25
            3 _POST 66687
            3 NOTE Ortsteil
            4 CONT https://example.org/x
            2 SOUR @S1@
            3 PAGE 12
            1 OCCU Magd
            1 OCCU Köchin
            1 RELI ev.
            1 EMIG
            2 DATE 1880
            2 PLAC New York
            1 DEAT Y
            1 NOTE first
            1 NOTE @N1@
            1 CHAN
            2 DATE 1 JAN 2020
            0 @N1@ NOTE shared
            0 @S1@ SOUR
            1 TITL Kirchenbuch
            1 AUTH Pfarrer
            GED);
        $person = $plan->people['I1'];

        self::assertSame(['Dr.', 'Dipl.-Ing.'], $person->references['title']['keys']);
        self::assertSame(['Anna', 'Maria'], $person->references['first_name']['keys']);
        self::assertSame('von Selmer', $person->getKey('birth_name'));
        self::assertSame('Jr.', $person->getKey('name_suffix'));
        self::assertSame('Anni', $person->fields['nickname']);
        self::assertSame(['Magd', 'Köchin'], $person->references['profession']['keys']);
        self::assertSame('ev.', $person->getKey('denomination'));
        self::assertSame('f', $person->fields['gender']);
        self::assertSame([3, 1, 1, 1850, 0, 0, 1855], array_map(
            static fn (string $part): int|string => $person->fields['birth_' . $part],
            ['precision', 'day', 'month', 'year', 'day_two', 'month_two', 'year_two']
        ));
        self::assertSame('S1', $person->getKey('birth_source'));
        self::assertSame(['birth S1 page=12'], $this->describeSourceDetails($person));
        self::assertSame(
            ['city' => 'Wadern', 'zip' => 66687, 'country' => 54, 'region' => 88, 'latitude' => '49.5', 'longitude' => '-6.25', 'lo_comment' => 'Ortsteil', 'location_link' => 'https://example.org/x'],
            $plan->places[$person->getKey('birth_location')]->fields
        );
        self::assertSame(
            "first\n\nshared",
            $person->fields['comment']
        );
        self::assertCount(1, $person->events);
        self::assertSame('emigration', $person->events[0]->fields['event_type']);
        self::assertSame(1880, $person->events[0]->fields['event_year']);
        self::assertSame('New York|0|220|0', $person->events[0]->getKey('event_location'));
        self::assertSame(1, $person->fields['deceased']);
        self::assertSame('Pfarrer', $plan->sources['S1']->fields['author']);
        self::assertSame([], array_column($plan->withoutField, 'path'));
    }

    public function testNicknames(): void
    {
        $long = str_repeat('x', 101);
        $people = $this->plan(<<<GED
            0 @I1@ INDI
            1 NAME John /Kennedy/
            2 NICK "Jack"
            2 NICK Johnny
            0 @I2@ INDI
            1 NAME John /Kennedy/
            2 NICK $long
            0 @I3@ INDI
            1 NAME Rose /Kennedy/
            2 TYPE married
            2 NICK Rosie
            GED)->people;

        self::assertSame('Jack', $people['I1']->fields['nickname']);
        self::assertSame('Name, Nickname: Johnny (GEDCOM: NAME.NICK)', $people['I1']->fields['comment']);
        self::assertArrayNotHasKey('nickname', $people['I2']->fields);
        self::assertStringContainsString('NAME.NICK', (string)$people['I2']->fields['comment']);
        self::assertSame('Rosie', $people['I3']->fields['nickname']);
    }

    #[DataProvider('callNames')]
    public function testCallName(string $lines, string $callName, string $comment): void
    {
        $person = $this->plan("0 @1@ INDI\n" . $lines)->people['1'];

        self::assertSame($callName, $person->fields['call_name'] ?? '');
        self::assertSame($comment, $person->fields['comment'] ?? '');
        self::assertCount(0, $person->furtherNames);
    }

    /**
     * @return iterable<string, array{string, string, string}> Lines, call name and comment
     */
    public static function callNames(): iterable
    {
        yield 'example of GEDCOM-L' => ["1 NAME Maria Elisabeth Johanna /Alt/\n2 _RUFNAME Elisabeth", 'Elisabeth', ''];
        yield 'other spelling' => ["1 NAME Maria Elisabeth /Alt/\n2 GIVN Maria Elisabeth\n2 RUFNAME ELISABETH", 'Elisabeth', ''];
        yield 'given name with a space' => ["1 NAME Anna Maria Rosa /Alt/\n2 GIVN Anna Maria Rosa\n2 _GIVN Anna Maria\n2 _GIVN Rosa\n2 _RUFNAME Anna Maria", 'Anna Maria', ''];
        yield 'no given name' => ["1 NAME Maria Elisabeth /Alt/\n2 _RUFNAME Lisa", '', 'Name, _RUFNAME: Lisa (GEDCOM: NAME._RUFNAME)'];
        yield 'empty' => ["1 NAME Maria Elisabeth /Alt/\n2 _RUFNAME", '', ''];
        yield 'only the married name' => ["1 NAME Maria Elisabeth /Alt/\n2 TYPE married\n2 _RUFNAME Elisabeth", 'Elisabeth', 'Name: Maria Elisabeth /Alt/, married (GEDCOM: NAME)'];
    }

    /**
     * @param list<string> $names
     */
    #[DataProvider('furtherNames')]
    public function testFurtherNames(string $lines, string $nickname, string $comment, array $names = []): void
    {
        $person = $this->plan("0 @1@ INDI\n1 NAME Elizabeth Ann /Ford/\n" . $lines)->people['1'];

        self::assertSame(['Elizabeth', 'Ann'], $person->references['first_name']['keys']);
        self::assertSame($nickname, $person->fields['nickname'] ?? '');
        self::assertSame($comment, $person->fields['comment'] ?? '');
        self::assertSame($names, array_map(static fn (RecordDraft $name): string => implode('|', $name->fields), $person->furtherNames));
    }

    /**
     * @return iterable<string, array{0:string, 1:string, 2:string, 3?:list<string>}> Type, given names, surname and comment of the further names
     */
    public static function furtherNames(): iterable
    {
        yield 'empty' => ["1 NAME //\n2 TYPE birth", '', ''];
        yield 'empty with a note' => ["1 NAME //\n2 NOTE unknown", '', 'Name: //, unknown (GEDCOM: NAME)'];
        yield 'nickname' => ["1 NAME Betty\n2 TYPE aka\n2 GIVN Betty", 'Betty', ''];
        yield 'nickname without surname' => ["1 NAME Betty //\n2 TYPE aka", 'Betty', ''];
        yield 'two words' => ["1 NAME Lady bird\n2 TYPE aka", 'Lady bird', ''];
        yield 'source' => ["1 NAME Betty\n2 TYPE aka\n2 SOUR List", 'Betty', 'Name, Source: List (GEDCOM: NAME.SOUR)'];
        yield 'only one fits' => ["1 NAME Betty\n2 TYPE aka\n1 NAME Lizzy\n2 TYPE aka", 'Betty', '', ['aka|Lizzy|']];
        yield 'nickname already known' => ["2 NICK Beth\n1 NAME Betty\n2 TYPE aka", 'Beth', '', ['aka|Betty|']];
        yield 'complete name' => ["1 NAME Frances /Grant/\n2 TYPE aka", '', '', ['aka|Frances|Grant']];
        yield 'complete name without slashes' => ["1 NAME Elizabeth Winklmayr\n2 TYPE aka", '', '', ['aka|Elizabeth Winklmayr|']];
        yield 'another type' => ["1 NAME Betty\n2 TYPE immigrant", '', '', ['immigration|Betty|']];
        yield 'surname without slashes' => ["1 NAME Elizabeth Winklmayr\n2 TYPE aka\n2 SURN Winklmayr", '', '', ['aka|Elizabeth|Winklmayr']];
        yield 'only parts' => ["1 NAME\n2 GIVN Eliza\n2 SPFX van\n2 SURN Grant\n2 NSFX Jr.", '', '', ['aka|Eliza|van Grant Jr.']];
        yield 'title and addition' => ["1 NAME Dr. Eliza /Grant/ Jr.\n2 NPFX Dr.\n2 GIVN Eliza\n2 SURN Grant\n2 NSFX Jr.", '', '', ['aka|Dr. Eliza|Grant Jr.']];
        yield 'too many slashes' => ["1 NAME Eliza R/Jr/Ford/\n2 TYPE aka", '', '', ['aka|Eliza R Jr Ford|']];
        yield 'unknown type' => ["1 NAME Eliza /Grant/\n2 TYPE soldier name", '', '', ['other|Eliza|Grant|Name, TYPE: soldier name (GEDCOM: NAME.TYPE)']];
        yield 'own type' => ["1 NAME Eliza /Grant/\n2 TYPE pen NAME", '', '', ['pen_name|Eliza|Grant']];
        yield 'note and other data' => ["1 NAME Eliza /Grant/\n2 TYPE aka\n2 NOTE at school\n2 NICK Li", '', '', ["aka|Eliza|Grant|at school\n\nName, Nickname: Li (GEDCOM: NAME.NICK)"]];
        yield 'the same name again' => ["1 NAME Elizabeth Ann /Ford/\n2 TYPE birth\n2 GIVN Elizabeth Ann", '', ''];
        yield 'written by this extension' => ["1 NAME Betty\n2 TYPE aka\n2 _TYPE aka\n1 NAME X\n2 TYPE Gone\n2 _TYPE gone", '', '', ['aka|Betty|', 'other|X||Name, TYPE: Gone (GEDCOM: NAME.TYPE)']];
    }

    public function testEmptyNameBeforeTheRealOne(): void
    {
        $person = $this->plan("0 @1@ INDI\n1 NAME //\n2 TYPE birth\n1 NAME Anna /Muster/")->people['1'];

        self::assertSame('Muster', $person->getKey('birth_name'));
        self::assertArrayNotHasKey('comment', $person->fields);
    }

    public function testRedundantTypesAreNoComment(): void
    {
        $plan = $this->plan("0 @I1@ INDI\n1 NAME Anna /Muster/\n2 TYPE birth\n1 NOTE text\n2 _NSTY Y\n0 @I2@ INDI\n1 NAME Eva /Muster/\n2 TYPE immigrant");

        self::assertSame('text', $plan->people['I1']->fields['comment']);
        self::assertStringContainsString('immigrant', (string)$plan->people['I2']->fields['comment']);
    }

    public function testFurtherNameKeepsItsSource(): void
    {
        $plan = $this->plan("0 @1@ INDI\n1 NAME Anna /Muster/\n1 NAME Anna /Test/\n2 SOUR @S@\n3 PAGE 5\n0 @S@ SOUR\n1 TITL Church book");
        $name = $plan->people['1']->furtherNames[0];

        self::assertSame('S', $name->getKey('name_source'));
        self::assertSame([' S page=5'], $this->describeSourceDetails($name));
        self::assertArrayNotHasKey('comment', $name->fields);
        self::assertArrayNotHasKey('comment', $plan->people['1']->fields);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('sourceDetails')]
    public function testSourceDetails(string $lines, array $expected, string $comment = ''): void
    {
        $person = $this->plan("0 @1@ INDI\n" . $lines . "\n0 @S@ SOUR\n1 TITL Church book")->people['1'];

        self::assertSame($expected, $this->describeSourceDetails($person));
        self::assertSame($comment, (string)($person->fields['comment'] ?? ''));
    }

    /**
     * @return iterable<string, array{0:string, 1:list<string>, 2?:string}>
     */
    public static function sourceDetails(): iterable
    {
        yield 'only the source' => ["1 BIRT\n2 SOUR @S@", []];
        yield 'everything' => [
            "1 BIRT\n2 SOUR @S@\n3 PAGE 174/67\n3 DATA\n4 TEXT born\n5 CONT here\n3 NOTE seen\n4 CONT https://example.org/a\n3 _LINK https://example.org/a",
            ["birth S page=174/67 quote=born\nhere comment=seen source_link=https://example.org/a"],
        ];
        yield 'name' => ["1 NAME Anna\n2 SOUR @S@\n2 SOUR @S@\n3 PAGE 1", ['name S page=1']];
        yield 'text of Ancestry' => ["1 DEAT\n2 SOUR @S@\n3 DATA\n4 TEXT Record for Anna Muster", []];
        yield 'text of Ancestry with a link' => ["1 DEAT\n2 SOUR @S@\n3 DATA\n4 TEXT Record for Anna\n3 _LINK https://example.org/?a=1&b=2", ['death S source_link=https://example.org/?a=1&b=2']];
        yield 'the same twice' => ["1 BURI\n2 SOUR @S@\n3 PAGE 1\n2 SOUR @S@\n3 PAGE 1\n2 SOUR @S@\n3 PAGE 2", ['burial S page=1', 'burial S page=2']];
        yield 'rest with a page' => ["1 CHR\n2 SOUR @S@\n3 PAGE 1\n3 QUAY 2", ['baptism S page=1 comment=CHR, Source, QUAY: 2 (GEDCOM: CHR.SOUR.QUAY)']];
        yield 'rest without details' => ["1 BIRT\n2 SOUR @S@\n3 QUAY 2", [], 'Birth, Source, QUAY: 2 (GEDCOM: BIRT.SOUR.QUAY)'];
        yield 'source as text' => ["1 BIRT\n2 SOUR Book\n3 TEXT line", ['birth :Book quote=line']];
        yield 'no address' => ["1 BIRT\n2 SOUR @S@\n3 PAGE 1\n3 _LINK file.htm", ['birth S page=1 comment=Birth, Source, _LINK: file.htm (GEDCOM: BIRT.SOUR._LINK)']];
    }

    public function testSourcesOfTheNameAtBirth(): void
    {
        $person = $this->plan("0 @1@ INDI\n1 NAME Anna /Muster/\n2 SOUR @S@\n2 SOUR @T@\n3 PAGE 1\n2 SOUR @S@\n0 @S@ SOUR\n1 TITL Church book\n0 @T@ SOUR\n1 TITL List")->people['1'];

        self::assertSame(['S', 'T'], $person->references['birth_name_source']['keys']);
        self::assertSame(['name T page=1'], $this->describeSourceDetails($person));
    }

    public function testSourceDetailsOfEventsAndMarriages(): void
    {
        $plan = $this->plan("0 @1@ INDI\n1 SEX M\n1 EMIG\n2 SOUR @S@\n3 PAGE 1\n0 @2@ INDI\n1 SEX F\n0 @F@ FAM\n1 HUSB @1@\n1 WIFE @2@\n1 MARR\n2 SOUR @S@\n3 PAGE 2\n3 QUAY 1\n1 ENGA\n2 SOUR @S@\n3 PAGE 3\n0 @S@ SOUR\n1 TITL Church book");

        self::assertSame([' S page=1'], $this->describeSourceDetails($plan->people['1']->events[0]));
        self::assertSame([], $plan->people['1']->sourceDetails);
        self::assertSame(['marriage S page=2 comment=MARR, Source, QUAY: 1 (GEDCOM: MARR.SOUR.QUAY)'], $this->describeSourceDetails($plan->marriages[0]));
        self::assertSame([' S page=3'], $this->describeSourceDetails($plan->marriages[0]->events[0]));
        self::assertArrayHasKey('FAM.MARR.SOUR.QUAY', $plan->withoutField);
    }

    public function testLongPageIsAlsoInTheComment(): void
    {
        $page = str_repeat('Seite ', 60);
        $detail = $this->plan("0 @1@ INDI\n1 BIRT\n2 SOUR Book\n3 PAGE " . $page)->people['1']->sourceDetails[0];

        self::assertSame(255, mb_strlen((string)$detail->fields['page']));
        self::assertSame(trim($page), $detail->fields['comment']);
    }

    /**
     * @return list<string> For example "birth S1 page=12"
     */
    private function describeSourceDetails(RecordDraft $draft): array
    {
        return array_map(static function (RecordDraft $detail): string {
            $fields = array_diff_key($detail->fields, ['fact' => true]);
            ksort($fields);
            $order = array_intersect(['page', 'quote', 'comment', 'source_link'], array_keys($fields));

            return implode(' ', [$detail->fields['fact'] ?? '', $detail->getKey('source'), ...array_map(static fn (string $field): string => $field . '=' . $fields[$field], $order)]);
        }, $draft->sourceDetails);
    }

    public function testFurtherNameIsNoNameAtBirth(): void
    {
        $person = $this->plan("0 @1@ INDI\n1 NAME /Hof/\n2 TYPE estate\n2 _TYPE house_name")->people['1'];

        self::assertSame('', $person->getKey('birth_name'));
        self::assertCount(1, $person->furtherNames);
    }

    #[DataProvider('titles')]
    public function testTitleIsNotAFirstName(string $name, string $title, string $expected): void
    {
        $person = $this->plan("0 @I1@ INDI\n1 NAME " . $name . "\n2 NPFX " . $title)->people['I1'];

        self::assertSame($expected, implode(' ', $person->references['first_name']['keys'] ?? []));
        self::assertSame('Muster', $person->getKey('birth_name'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function titles(): iterable
    {
        yield 'only title' => ['Dr. /Muster/', 'Dr.', ''];
        yield 'title and name' => ['Dr. Anna /Muster/', 'Dr.', 'Anna'];
        yield 'two titles' => ['Prof. Dr. Anna /Muster/', 'Prof., Dr.', 'Anna'];
        yield 'title not in the name' => ['Anna /Muster/', 'Dr.', 'Anna'];
        yield 'name begins like the title' => ['Drusilla /Muster/', 'Dr', 'Drusilla'];
    }

    public function testDatesWithoutFieldAreKeptInTheComment(): void
    {
        $plan = $this->plan("0 @I1@ INDI\n1 BIRT\n2 DATE @#DJULIAN@ 1 JAN 1700\n1 DEAT\n2 DATE vor langer Zeit\n1 BIRT\n2 DATE 1701");

        self::assertSame(1700, $plan->people['I1']->fields['birth_year']);
        self::assertSame(
            "Birth, Date: @#DJULIAN@ 1 JAN 1700 (GEDCOM: BIRT.DATE)\nDeath, Date: vor langer Zeit (GEDCOM: DEAT.DATE)\nBirth: 1701 (GEDCOM: BIRT)",
            $plan->people['I1']->fields['comment']
        );
    }

    /**
     * @param array<string, string> $parents
     * @param list<array{string, string, string}> $relations
     */
    #[DataProvider('parents')]
    public function testParents(string $link, string $family, array $parents, array $relations = []): void
    {
        $plan = $this->plan("0 @1@ INDI\n1 SEX M\n0 @2@ INDI\n1 SEX F\n0 @5@ INDI\n1 SEX M\n0 @3@ INDI\n" . $link . "0 @F@ FAM\n" . $family);

        self::assertSame($parents, array_filter(['father' => $plan->people['3']->getKey('father'), 'mother' => $plan->people['3']->getKey('mother')]));
        self::assertSame($relations, array_map(
            static fn (RecordDraft $relation): array => [$relation->getKey('rself'), $relation->getKey('relation'), $relation->fields['r_comment']],
            $plan->relations
        ));
    }

    /**
     * @return iterable<string, array{0:string, 1:string, 2:array<string, string>, 3?:list<array{string, string, string}>}>
     */
    public static function parents(): iterable
    {
        yield 'both links' => ["1 FAMC @F@\n", "1 HUSB @1@\n1 WIFE @2@\n1 CHIL @3@", ['father' => '1', 'mother' => '2']];
        yield 'link of the family only' => ['', "1 WIFE @2@\n1 CHIL @3@", ['mother' => '2']];
        yield 'link of the child only' => ["1 FAMC @F@\n", '1 HUSB @1@', ['father' => '1']];
        yield 'two husbands' => ["1 FAMC @F@\n", "1 HUSB @1@\n1 HUSB @5@\n1 CHIL @3@", ['father' => '1', 'mother' => '5']];
        yield 'foster child' => ["1 FAMC @F@\n2 PEDI foster\n", "1 HUSB @1@\n1 WIFE @2@\n1 CHIL @3@", [], [['3', '1', 'Pflegevater'], ['3', '2', 'Pflegemutter']]];
        yield 'adopted by two men' => ["1 ADOP\n2 FAMC @F@\n1 FAMC @F@\n2 NOTE 1990\n", "1 HUSB @1@\n1 WIFE @5@", [], [['3', '1', 'Adoptivvater 1990'], ['3', '5', 'Adoptivvater 1990']]];
        yield 'missing parent' => ["1 FAMC @F@\n", "1 HUSB @9@\n1 WIFE @2@\n1 CHIL @3@", ['mother' => '2']];
    }

    public function testMarriages(): void
    {
        $plan = $this->plan(<<<'GED'
            0 @1@ INDI
            1 NAME Karl /Eisen/
            0 @2@ INDI
            1 NAME Anna /Selmer/
            2 _MARNM Eisen
            1 NAME Anna /Schmitt/
            2 TYPE married
            1 NAME Anna /Rest/
            2 TYPE married
            0 @3@ INDI
            0 @F1@ FAM
            1 HUSB @1@
            1 WIFE @2@
            1 MARR
            2 DATE 1870
            1 DIV Y
            1 ENGA
            2 DATE 1869
            1 NOTE kirchlich
            0 @F2@ FAM
            1 HUSB @3@
            1 WIFE @2@
            1 EVEN
            2 TYPE Partnership
            2 DATE 1880
            0 @F3@ FAM
            1 HUSB @3@
            1 MARR
            2 DATE 1890
            GED);

        self::assertCount(2, $plan->marriages);
        [$first, $second] = $plan->marriages;
        self::assertSame(['1', '2', 1, 1, 1870], [$first->getKey('self'), $first->getKey('spouse'), $first->fields['married'], $first->fields['divorced'], $first->fields['marriage_year']]);
        self::assertSame('kirchlich', $first->fields['m_comment']);
        self::assertSame(['engagement 1869'], $this->describeEvents($first));
        self::assertSame([0, 0, 1880], [$second->fields['married'], $second->fields['divorced'], $second->fields['marriage_year']]);
        // Names without a marriage of their own are not lost.
        self::assertSame(['Schmitt', 'Rest'], [$first->getKey('f_marriage_name'), $second->getKey('f_marriage_name')]);
        self::assertSame('Name, _MARNM: Eisen (GEDCOM: NAME._MARNM)', $plan->people['2']->fields['comment']);
        self::assertSame('MARR: 1890 (GEDCOM: MARR)', $plan->people['3']->fields['comment']);
    }

    public function testAddressAndContacts(): void
    {
        $plan = $this->plan(<<<'GED'
            0 @1@ INDI
            1 RESI
            2 TYPE current address
            2 PLAC Wadern, Saarland, Deutschland
            3 _POST 66687
            2 ADDR Weg 1
            3 CONT 66687 Wadern
            3 CITY Wadern
            3 STAE Saarland
            3 POST 66687
            3 CTRY Deutschland
            2 PHON 0651 123
            2 PHON +49 176 555
            2 EMAIL a@@b.de
            1 RESI
            2 PLAC Trier
            1 RESI
            2 ADDR Other 2
            2 PHON 0651 999
            0 @2@ INDI
            1 ADDR
            2 ADR1 High Street 1
            2 CITY London
            2 POST SW1A 1AA
            2 CTRY Atlantis
            GED);
        $person = $plan->people['1'];

        self::assertSame(['Weg 1', 1, '0651 123', '+49 176 555', 'a@b.de'], array_map(static fn (string $field): int|string => $person->fields[$field], ['address', 'address_in_use', 'phone', 'mobile', 'email']));
        self::assertSame('Wadern|66687|54|88', $person->getKey('city'));
        self::assertSame(['residence @Trier|0|0|0', 'residence Other 2 # RESI, PHON: 0651 999 (GEDCOM: RESI.PHON)'], $this->describeEvents($person));
        self::assertArrayNotHasKey('comment', $person->fields);
        self::assertSame(["High Street 1\nAtlantis", 'SW1A 1AA'], [$plan->people['2']->fields['address'], $plan->people['2']->fields['address_zip']]);
    }

    /**
     * @param list<string> $zips Zip codes of addresses in Trier
     * @param list<string> $expected Place and own zip code of each address
     */
    #[DataProvider('cities')]
    public function testCityWithSeveralZipCodesIsOnePlace(string $lines, array $zips, array $expected, int $places): void
    {
        foreach ($zips as $index => $zip) {
            $lines .= "\n0 @" . $index . "@ INDI\n1 RESI\n2 TYPE current address\n2 ADDR Weg " . $index . "\n3 CONT " . $zip . " Trier\n3 CITY Trier" . ($zip === '' ? '' : "\n3 POST " . $zip);
        }
        $plan = $this->plan(ltrim($lines));

        $addresses = [];
        foreach (array_keys($zips) as $index) {
            $person = $plan->people[$index];
            self::assertSame('Weg ' . $index, $person->fields['address']);
            $addresses[] = trim($person->getKey('city') . ' ' . ($person->fields['address_zip'] ?? ''));
        }
        self::assertSame($expected, $addresses);
        self::assertCount($places, $plan->places);
        self::assertSame([], $plan->withoutField);
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>, int}>
     */
    public static function cities(): iterable
    {
        $birth = "0 @B@ INDI\n1 BIRT\n2 PLAC Trier";
        yield 'one zip code' => ['', ['54290', '54290'], ['Trier|54290|0|0', 'Trier|54290|0|0'], 1];
        yield 'several zip codes' => ['', ['54290', '54292'], ['Trier|0|0|0 54290', 'Trier|0|0|0 54292'], 1];
        yield 'one is unknown' => ['', ['54290', ''], ['Trier|0|0|0 54290', 'Trier|0|0|0'], 1];
        yield 'leading zero' => ['', ['01067'], ['Trier|0|0|0 01067'], 1];
        yield 'known without zip code' => [$birth, ['54290'], ['Trier|0|0|0 54290'], 1];
        yield 'known with zip code' => [$birth . "\n3 _POST 54290", ['54290', '54292'], ['Trier|54290|0|0', 'Trier|0|0|0 54292'], 2];
    }

    public function testCoordinatesOfAnAddress(): void
    {
        $plan = $this->plan("0 @1@ INDI\n1 ADDR Weg 1\n2 _MAP\n3 LATI N49.5\n3 LONG W6.25\n0 @2@ INDI\n1 ADDR 54290 Trier\n2 POST 54290\n2 _MAP\n3 LATI ?\n3 LONG E6");

        self::assertSame(['address' => 'Weg 1', 'address_latitude' => '49.5', 'address_longitude' => '-6.25'], array_intersect_key($plan->people['1']->fields, array_flip(['address', 'address_zip', 'address_latitude', 'address_longitude'])));
        // The zip code is already part of the text.
        self::assertSame(['address' => '54290 Trier'], array_intersect_key($plan->people['2']->fields, array_flip(['address', 'address_zip', 'address_latitude', 'address_longitude'])));
    }

    #[DataProvider('places')]
    public function testPlaces(string $text, string $expected): void
    {
        self::assertSame([$expected], array_keys($this->plan("0 @1@ INDI\n1 BIRT\n2 PLAC " . $text)->places));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function places(): iterable
    {
        yield 'complete' => ['Trier, Saarland, Germany', 'Trier|0|54|88'];
        yield 'without region' => ['Trier, Deutschland', 'Trier|0|54|0'];
        yield 'commas in the name' => ['Johnstown, Cambria Co. ,PA, United States of America', 'Johnstown, Cambria Co.|0|220|38'];
        yield 'county' => ['Philadelphia, Philadelphia, Pennsylvania, United States of America', 'Philadelphia, Philadelphia|0|220|38'];
        yield 'unknown country' => ['Trier, Kurtrier', 'Trier, Kurtrier|0|0|0'];
        yield 'country only' => ['Deutschland', 'Deutschland|0|54|0'];
        yield 'region only' => ['Saarland, Deutschland', 'Saarland|0|54|0'];
        yield 'region without country' => ['Wadern, Saarland', 'Wadern|0|54|88'];
        yield 'state and short country' => ['Greenwich, New York, U.S.', 'Greenwich|0|220|43'];
        yield 'city that is called like a state' => ['New York', 'New York|0|220|0'];
        yield 'county and part of the United Kingdom' => ['Ipswich, Suffolk, England', 'Ipswich|0|74|414'];
        yield 'code that may be a country' => ['Berlin, DE', 'Berlin, DE|0|0|0'];
        yield 'empty levels' => ['Trier, , , Deutschland', 'Trier|0|54|0'];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('stateCodes')]
    public function testStateCodesDependOnTheOtherPlaces(array $names, array $expected): void
    {
        $lines = '';
        foreach ($names as $index => $name) {
            $lines .= '0 @' . $index . "@ INDI\n1 BIRT\n2 PLAC " . $name . "\n";
        }

        self::assertSame($expected, array_keys($this->plan(trim($lines))->places));
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function stateCodes(): iterable
    {
        yield 'states' => [['Albany, NY', 'Los Angeles, CA', 'Erie, Penn.', 'Dover, D.E.'], ['Albany|0|220|43', 'Los Angeles|0|220|12', 'Erie|0|220|38', 'Dover|0|220|15']];
        yield 'same place in two spellings' => [['Los Angeles, CA', 'Los Angeles, California'], ['Los Angeles|0|220|12']];
        yield 'state that is called like a country' => [['Albany, NY', 'Atlanta, Georgia'], ['Albany|0|220|43', 'Atlanta|0|220|19']];
        yield 'country that is called like a state' => [['Tbilisi, Georgia'], ['Tbilisi|0|77|0']];
        yield 'codes of countries' => [['Berlin, DE', 'Paris, FR', 'Albany, NY'], ['Berlin, DE|0|0|0', 'Paris, FR|0|0|0', 'Albany, NY|0|0|0']];
        yield 'not clear' => [['Berlin, DE', 'Toronto, CA'], ['Berlin, DE|0|0|0', 'Toronto, CA|0|0|0']];
    }

    public function testEnglandIsKeptAsComment(): void
    {
        $plan = $this->plan("0 @1@ INDI\n1 BIRT\n2 PLAC London, England");

        self::assertSame(['London|0|74|0'], array_keys($plan->places));
        self::assertSame('England', $plan->places['London|0|74|0']->fields['lo_comment']);
    }

    #[DataProvider('deniedEvents')]
    public function testDeniedEventsDidNotTakePlace(string $events, int $married, int $divorced): void
    {
        $marriage = $this->plan("0 @1@ INDI\n1 SEX M\n0 @2@ INDI\n1 SEX F\n0 @3@ FAM\n1 HUSB @1@\n1 WIFE @2@\n" . $events)->marriages[0];

        self::assertSame([$married, $divorced], [$marriage->fields['married'], $marriage->fields['divorced']]);
        self::assertSame('', $marriage->fields['m_comment'] ?? '');
    }

    /**
     * @return iterable<string, array{string, int, int}>
     */
    public static function deniedEvents(): iterable
    {
        yield 'not divorced' => ["1 DIV N\n1 MARR\n2 DATE 1900", 1, 0];
        yield 'not divorced, wedding unknown' => ['1 DIV N', 0, 0];
        yield 'not married' => ['1 MARR N', 0, 0];
        yield 'divorced' => ['1 DIV Y', 1, 1];
    }

    /**
     * @param list<string> $eventTexts
     */
    #[DataProvider('weddings')]
    public function testCivilAndChurchWeddings(string $events, int $married, string $type, int $year, array $eventTexts, string $comment = ''): void
    {
        $marriage = $this->plan("0 @1@ INDI\n1 SEX M\n0 @2@ INDI\n1 SEX F\n0 @3@ FAM\n1 HUSB @1@\n1 WIFE @2@\n" . $events)->marriages[0];

        self::assertSame(
            [$married, $type, $year, $eventTexts, $comment],
            [$marriage->fields['married'], $marriage->fields['marriage_type'] ?? '', $marriage->fields['marriage_year'] ?? 0, $this->describeEvents($marriage), $marriage->fields['m_comment'] ?? '']
        );
    }

    /**
     * @return iterable<string, array{0:string, 1:int, 2:string, 3:int, 4:list<string>, 5?:string}>
     */
    public static function weddings(): iterable
    {
        yield 'both' => ["1 MARR\n2 TYPE CIVIL\n2 DATE 1900\n1 MARR\n2 TYPE RELI\n2 DATE 1901\n2 NOTE in Trier", 1, 'civil', 1900, ['church_wedding 1901 # in Trier']];
        yield 'only the church wedding' => ["1 MARR\n2 TYPE Religious\n2 DATE 1901", 1, 'church', 1901, []];
        yield 'German words' => ["1 MARR\n2 TYPE kirchliche Trauung\n2 DATE 1901\n1 MARR\n2 TYPE Standesamtlich\n2 DATE 1900", 1, 'church', 1901, ['civil_wedding 1900']];
        yield 'without details' => ["1 MARR Y\n2 TYPE CIVIL\n1 MARR Y\n2 TYPE RELI", 1, 'civil', 0, ['church_wedding']];
        yield 'general event' => ["1 MARR\n2 DATE 1900\n1 EVEN\n2 TYPE Religious wedding\n2 DATE 1901", 1, '', 1900, ['church_wedding 1901']];
        yield 'general event with a word only' => ["1 MARR\n2 DATE 1900\n1 EVEN\n2 TYPE Religious\n2 DATE 1901", 1, '', 1900, ['other Religious 1901']];
        yield 'unknown type' => ["1 MARR\n2 TYPE Common law\n2 DATE 1900", 1, '', 1900, [], 'MARR, TYPE: Common law (GEDCOM: MARR.TYPE)'];
        yield 'second wedding without type' => ["1 MARR\n2 TYPE CIVIL\n2 DATE 1900\n1 MARR\n2 DATE 1901", 1, 'civil', 1900, [], 'MARR: 1901 (GEDCOM: MARR)'];
        yield 'further wedding of the export' => ["1 _STAT NOT MARRIED\n1 MARR\n2 TYPE RELI\n2 _TEXT small\n2 _TYPE church_wedding\n2 DATE 1901", 0, '', 0, ['church_wedding small 1901']];
    }

    public function testCremationFillsMissingBurial(): void
    {
        $cremation = "1 CREM\n2 DATE 1970\n2 PLAC Trier\n2 AGE 80y";
        $withoutTypes = new EventTypes();
        $person = $this->plan("0 @1@ INDI\n" . $cremation, $withoutTypes)->people['1'];
        self::assertSame(1970, $person->fields['burial_year']);
        self::assertSame('Trier|0|0|0', $person->getKey('burial_location'));
        self::assertStringContainsString('CREM (GEDCOM: CREM)', $person->fields['comment']);
        self::assertStringContainsString('80y (GEDCOM: CREM.AGE)', $person->fields['comment']);

        $person = $this->plan("0 @1@ INDI\n1 BURI\n2 DATE 1971\n" . $cremation, $withoutTypes)->people['1'];
        self::assertSame(1971, $person->fields['burial_year']);
        self::assertSame(['other CREM 1970 # CREM, AGE: 80y (GEDCOM: CREM.AGE)'], $this->describeEvents($person));

        // Usually there is a type for it.
        $person = $this->plan("0 @1@ INDI\n" . $cremation)->people['1'];
        self::assertArrayNotHasKey('burial_year', $person->fields);
        self::assertArrayNotHasKey('comment', $person->fields);
        self::assertSame(['cremation 1970 # CREM, AGE: 80y (GEDCOM: CREM.AGE)'], $this->describeEvents($person));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('events')]
    public function testEvents(string $lines, array $expected, string $comment = '', string $field = '', string $value = ''): void
    {
        $person = $this->plan("0 @1@ INDI\n" . $lines)->people['1'];

        self::assertSame($expected, $this->describeEvents($person));
        self::assertSame($comment, $person->fields['comment'] ?? '');
        if ($field !== '') {
            self::assertSame($value, implode(',', $person->references[$field]['keys'] ?? [$person->fields[$field] ?? '']));
        }
    }

    /**
     * @return iterable<string, array{0:string, 1:list<string>, 2?:string, 3?:string, 4?:string}>
     */
    public static function events(): iterable
    {
        $long = str_repeat('x', 300);
        yield 'only a letter' => ['1 EMIG Y', [], 'Emigration: Y (GEDCOM: EMIG)'];
        yield 'two of a kind' => ["1 EMIG Y\n2 DATE 1880\n2 NOTE by ship\n1 EMIG\n2 DATE 1890", ['emigration 1880 # by ship', 'emigration 1890']];
        yield 'text in the type' => ["1 GRAD\n2 TYPE Abitur\n2 DATE 1901", ['graduation Abitur 1901']];
        yield 'text and type' => ["1 OCCU Farmer\n2 TYPE own farm\n2 DATE 1901", ['profession Farmer 1901 # OCCU, TYPE: own farm (GEDCOM: OCCU.TYPE)'], '', 'profession', 'Farmer'];
        yield 'no type with this tag' => ["1 BARM\n2 DATE 1901", ['other BARM 1901']];
        yield 'general event' => ["1 EVEN\n2 TYPE Arrival\n2 DATE 1901", ['other Arrival 1901']];
        yield 'general event with a known label' => ["1 EVEN Infantry\n2 TYPE militärdienst\n2 DATE 1901", ['military_service Infantry 1901']];
        yield 'general event with a label in the language of the user' => ["1 EVEN Infantry\n2 TYPE Wehrdienst\n2 DATE 1901", ['military_service Infantry 1901']];
        yield 'general event with a known key' => ["1 FACT Infantry\n2 TYPE Military Service\n2 DATE 1901", ['military_service Infantry 1901']];
        yield 'general event without details' => ["1 EVEN White\n2 TYPE Race", [], 'EVEN: White, Race (GEDCOM: EVEN)'];
        yield 'profession without details' => ['1 OCCU Farmer', [], '', 'profession', 'Farmer'];
        yield 'profession with date' => ["1 OCCU Farmer\n2 DATE FROM 1901 TO 1905", ['profession Farmer 1901'], '', 'profession', 'Farmer'];
        yield 'education with date' => ["1 EDUC School\n2 DATE 1901", ['education School 1901'], '', 'education', 'School'];
        yield 'residence without date' => ["1 RESI\n2 PLAC Trier", ['residence @Trier|0|0|0']];
        yield 'residence with date' => ["1 RESI\n2 DATE 1901\n2 PLAC Trier", ['residence 1901 @Trier|0|0|0']];
        yield 'the same residence without date' => ["1 RESI\n2 PLAC Trier\n1 RESI\n2 DATE 1901\n2 PLAC Trier\n1 RESI\n2 PLAC Trier", ['residence 1901 @Trier|0|0|0']];
        yield 'residence with text' => ["1 RESI Age: 5\n2 PLAC Trier", ['residence Age: 5 @Trier|0|0|0']];
        yield 'residence with only a text' => ['1 RESI Age: 5', [], 'RESI: Age: 5 (GEDCOM: RESI)'];
        yield 'residence with address' => ["1 RESI\n2 DATE 1901\n2 ADDR Weg 1", ['residence Weg 1 1901']];
        yield 'residence with city' => ["1 RESI\n2 ADDR Weg 1\n3 CITY Trier\n3 POST 01067", ['residence Weg 1, 01067 @Trier|0|0|0']];
        yield 'residence with the zip code of the place' => ["1 RESI\n2 ADDR Weg 1\n3 CITY Trier\n3 POST 54290", ['residence Weg 1 @Trier|54290|0|0']];
        yield 'residence with place and city' => ["1 RESI\n2 PLAC Trier, Deutschland\n2 ADDR Weg 1\n3 CITY Trier\n3 POST 54290", ['residence Weg 1, 54290 @Trier|0|54|0']];
        yield 'residence with place and another city' => ["1 RESI\n2 PLAC Wadern\n2 ADDR Weg 1\n3 CITY Trier\n2 PHON 1", ['residence Weg 1, Trier @Wadern|0|0|0'], '', 'phone', '1'];
        yield 'coordinates of a residence' => ["1 RESI\n2 ADDR Weg 1\n3 MAP\n4 LATI N49.5\n4 LONG W6.5", ['residence Weg 1 # 49.5, -6.5']];
        yield 'current address and its place' => ["1 RESI\n2 PLAC Trier\n1 RESI\n2 TYPE current address\n2 PLAC Trier\n2 ADDR Weg 1", [], '', 'address', 'Weg 1'];
        yield 'address that is not in use' => ["1 RESI\n2 _INUSE N\n2 PLAC Trier\n2 ADDR Weg 1\n3 CITY Trier", [], '', 'address', 'Weg 1'];
        yield 'long text' => ["1 GRAD " . $long . "\n2 DATE 1901", ['graduation 1901 # ' . $long]];
        yield 'unknown date' => ["1 EMIG\n2 DATE long ago", ['emigration # Emigration, Date: long ago (GEDCOM: EMIG.DATE)']];
        yield 'source' => ["1 EMIG\n2 SOUR List\n3 PAGE 5", ['emigration']];
        yield 'second phone number' => ["1 PHON 1\n1 PHON 2\n2 _TYPE x", [], 'PHON: 2, x (GEDCOM: PHON)'];
    }

    public function testEventsOfCouples(): void
    {
        $plan = $this->plan(<<<'GED'
            0 @1@ INDI
            0 @2@ INDI
            0 @F@ FAM
            1 HUSB @1@
            1 WIFE @2@
            1 ENGA
            2 DATE 1900
            1 EVEN
            2 TYPE Partnership
            2 DATE 1901
            1 EVEN
            2 TYPE separation
            2 DATE 1910
            1 CENS
            2 DATE 1905
            GED);

        self::assertSame(1901, $plan->marriages[0]->fields['marriage_year']);
        self::assertSame(['engagement 1900', 'separation 1910', 'other CENS 1905'], $this->describeEvents($plan->marriages[0]));
        self::assertArrayNotHasKey('m_comment', $plan->marriages[0]->fields);
    }

    /**
     * @return list<string> Type, name, text, year, place and comment
     */
    private function describeEvents(RecordDraft $draft): array
    {
        return array_map(static function (RecordDraft $event): string {
            $year = (string)($event->fields['event_year'] ?? '');
            $parts = [$event->fields['event_type'], $event->fields['event_name'] ?? '', $event->fields['event_text'], $year];
            $place = $event->getKey('event_location');
            $comment = $event->fields['comment'] ?? '';

            return implode(' ', array_filter($parts, static fn (string $part): bool => $part !== ''))
                . ($place === '' || $event->fields['event_type'] !== 'residence' ? '' : ' @' . $place)
                . ($comment === '' ? '' : ' # ' . $comment);
        }, $draft->events);
    }

    public function testStateOfMarriageAndCauseAtBirth(): void
    {
        $plan = $this->plan(<<<'GED'
            0 @1@ INDI
            1 SEX M
            1 BIRT
            2 CAUS Cholera
            1 DEAT
            2 DATE 1855
            0 @2@ INDI
            1 SEX F
            0 @3@ INDI
            1 SEX F
            0 @4@ FAM
            1 HUSB @1@
            1 WIFE @2@
            1 MARR
            2 DATE 1840
            1 _MSTAT current
            0 @5@ FAM
            1 HUSB @1@
            1 WIFE @3@
            1 _MSTAT divorced
            GED);

        self::assertSame('Cholera', $plan->people['1']->fields['death_reason']);
        self::assertSame('', $plan->people['1']->fields['comment'] ?? '');
        self::assertSame([0, 1], array_map(static fn ($marriage): int => $marriage->fields['divorced'], $plan->marriages));
        self::assertSame(['', ''], array_map(static fn ($marriage): string => $marriage->fields['m_comment'] ?? '', $plan->marriages));
    }

    #[DataProvider('separatePlaces')]
    public function testRegionAndCountryOfOwnFiles(string $name, string $region, string $country, string $expected): void
    {
        $lines = "0 @1@ INDI\n1 BIRT\n2 PLAC " . $name . ($region === '' ? '' : "\n3 _REGION " . $region) . "\n3 _COUNTRY " . $country . "\n3 _ZIP 7";
        $plan = $this->plan($lines);

        self::assertSame([$expected], array_keys($plan->places));
        self::assertSame('', $plan->people['1']->fields['comment'] ?? '');
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function separatePlaces(): iterable
    {
        yield 'complete' => ['Wadern, Saarland, Deutschland', 'Saarland', 'Deutschland', 'Wadern|7|54|88'];
        yield 'no region, but the city ends like one' => ['Wadern, Saarland, Deutschland', '', 'Deutschland', 'Wadern, Saarland|7|54|0'];
        yield 'city is called like the region' => ['Saarland, Saarland, Deutschland', 'Saarland', 'Deutschland', 'Saarland|7|54|88'];
        yield 'only region' => ['Saarland, Deutschland', 'Saarland', 'Deutschland', '|7|54|88'];
        yield 'only country' => ['Deutschland', '', 'Deutschland', 'Deutschland|7|54|0'];
        yield 'name in another language' => ['Trier, Kurtrier', '', 'Germany', 'Trier, Kurtrier|7|54|0'];
    }

    public function testRelationsAndSources(): void
    {
        $plan = $this->plan("0 @1@ INDI\n1 ASSO @2@\n2 RELA Taufpate\n2 NOTE am Sonntag\n1 ASSO @9@\n2 RELA Freund\n1 SOUR @S1@\n2 PAGE 3\n1 SOUR Tante\n1 BIRT\n2 SOUR Hebamme\n0 @2@ INDI\n1 ASSO @1@\n2 RELA related\n0 @S1@ SOUR\n1 TITL " . str_repeat('a', 300));

        self::assertSame(["Taufpate\nam Sonntag", ''], array_map(static fn (RecordDraft $relation): int|string => $relation->fields['r_comment'], $plan->relations));
        self::assertSame(str_repeat('a', 300) . ", 3\nTante", $plan->people['1']->fields['source_general']);
        self::assertSame('Hebamme', $plan->sources[$plan->people['1']->getKey('birth_source')]->fields['source']);
        self::assertSame(255, mb_strlen((string)$plan->sources['S1']->fields['source']));
        self::assertSame(str_repeat('a', 300), $plan->sources['S1']->fields['s_comment']);
        self::assertStringContainsString('ASSO: @9@, Freund (GEDCOM: ASSO)', (string)$plan->people['1']->fields['comment']);
    }

    /**
     * @param array<string, string> $expected
     */
    #[DataProvider('sources')]
    public function testSources(string $lines, array $expected): void
    {
        $repositories = "\n0 @R1@ REPO\n1 NAME State Archive\n1 ADDR Main Street 1\n1 PHON\n0 @R2@ REPO\n1 NAME [no name]\n0 @R3@ REPO\n1 NAME Source repository";
        $plan = $this->plan("0 @S1@ SOUR\n1 TITL Book\n" . $lines . "\n0 @S2@ SOUR\n1 TITL Other\n1 REPO @R1@" . $repositories);

        self::assertSame(['source' => 'Book'] + $expected, array_filter($plan->sources['S1']->fields));
        // The address belongs to every source of the archive.
        self::assertSame(['source' => 'Other', 'archive' => 'State Archive', 's_comment' => 'REPO, ADDR: Main Street 1 (GEDCOM: REPO.ADDR)'], $plan->sources['S2']->fields);
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function sources(): iterable
    {
        yield 'author and publication' => ["1 AUTH Anna\n2 CONT Eisen\n1 PUBL Trier\n2 CONT 1880", ['author' => 'Anna Eisen', 'publication' => "Trier\n1880"]];
        yield 'archive' => ["1 REPO @R1@\n2 CALN 12/3\n3 MEDI book", ['archive' => 'State Archive', 'call_number' => '12/3', 's_comment' => "REPO, CALN, MEDI: book (GEDCOM: REPO.CALN.MEDI)\n\nREPO, ADDR: Main Street 1 (GEDCOM: REPO.ADDR)"]];
        yield 'archive as text' => ['1 REPO Parish', ['archive' => 'Parish']];
        yield 'names without meaning' => ["1 REPO @R2@\n2 CALN 5", ['call_number' => '5']];
        yield 'standard name of a program' => ['1 REPO @R3@', []];
        yield 'missing record' => ['1 REPO @R9@', ['s_comment' => 'REPO: @R9@ (GEDCOM: REPO)']];
        yield 'two archives' => ["1 REPO @R3@\n1 REPO @R1@", ['s_comment' => 'REPO: State Archive (GEDCOM: REPO)']];
        yield 'long author' => ['1 AUTH ' . str_repeat('a', 300), ['author' => str_repeat('a', 254) . '…', 's_comment' => str_repeat('a', 300)]];
    }

    public function testTextSourcesOfOwnFiles(): void
    {
        $source = "0 @ST1@ SOUR\n1 TITL Tante\n1 _USE text";
        self::assertSame([], $this->plan("0 @1@ INDI\n1 SOUR @ST1@\n" . $source)->sources);

        // Another program used it for an event.
        $plan = $this->plan("0 @1@ INDI\n1 BIRT\n2 SOUR @ST1@\n" . $source);
        self::assertSame('ST1', $plan->people['1']->getKey('birth_source'));
        self::assertSame(['source' => 'Tante'], $plan->sources['ST1']->fields);

        // Another program added a comment.
        self::assertSame('neu', $this->plan("0 @1@ INDI\n1 SOUR @ST1@\n" . $source . "\n1 NOTE neu")->sources['ST1']->fields['s_comment']);
    }

    private function plan(string $records, ?EventTypes $eventTypes = null): ImportPlan
    {
        return TestEnvironment::plan(TestEnvironment::parseRecords($records), $eventTypes);
    }
}
