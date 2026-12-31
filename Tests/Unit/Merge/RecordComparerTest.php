<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tests\Unit\Merge;

use KBM\GyGedcom\Gedcom\DateFormatter;
use KBM\GyGedcom\Merge\Change;
use KBM\GyGedcom\Merge\EventMatcher;
use KBM\GyGedcom\Merge\MatchResult;
use KBM\GyGedcom\Merge\NameComparer;
use KBM\GyGedcom\Merge\PersonDescriber;
use KBM\GyGedcom\Merge\PersonMatch;
use KBM\GyGedcom\Merge\RecordComparer;
use KBM\GyGedcom\Tests\Unit\TestEnvironment;
use KBM\GyGedcom\Tree\EventTypes;
use KBM\GyGedcom\Tree\FamilyTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RecordComparerTest extends TestCase
{
    public function testPerson(): void
    {
        $result = $this->compare(<<<'GED'
            0 @A@ INDI
            1 NAME Anna Maria /Eisen/
            2 NICK Anni
            2 _RUFNAME Maria
            1 SEX F
            1 BIRT
            2 DATE 12 MAR 1850
            2 PLAC Wadern, Saarland, Germany
            1 DEAT
            2 DATE 1901
            2 PLAC Trier
            1 BURI
            2 DATE ABT 1900
            1 OCCU Magd
            1 OCCU Köchin
            1 NOTE known line
            2 CONT new line
            1 FAMC @F1@
            0 @B@ INDI
            1 NAME Jakob /Eisen/
            0 @F1@ FAM
            1 HUSB @B@
            1 CHIL @A@
            GED, ['B']);

        self::assertSame([
            'first_name moreExact: Anna > Anna Maria',
            'birth moreExact: 1850 > 12 MAR 1850',
            'death difference: 1900 > 1901',
            'death_location addition:  > Trier',
            'profession addition: Köchin > Magd',
            'call_name addition:  > Maria',
            'nickname addition:  > Anni',
            'comment addition:  > new line',
            'father addition:  > Jakob Eisen (+)',
        ], $result['changes']);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('events')]
    public function testEvents(string $lines, array $expected): void
    {
        self::assertSame($expected, $this->compare("0 @A@ INDI\n1 NAME Anna /Eisen/\n" . $lines)['changes']);
    }

    /**
     * The person already emigrated by ship in 1880, with the comment "Known line."
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function events(): iterable
    {
        yield 'same' => ["1 EMIG\n2 TYPE by ship\n2 DATE 1880\n2 NOTE Known line.", []];
        yield 'less exact' => ["1 EMIG\n2 DATE ABT 1880", []];
        yield 'place of the current address' => ["1 RESI\n2 PLAC Wadern", []];
        yield 'residence in a country without a city' => ["1 RESI\n2 PLAC Deutschland\n3 _LOC @L@\n0 @L@ _LOC\n1 NAME Deutschland\n1 _COUNTRY Deutschland", []];
        yield 'other residence' => ["1 RESI\n2 PLAC Trier\n1 RESI\n2 PLAC Wadern\n2 DATE 1880", ['newEvent addition:  > Residence, Trier', 'newEvent addition:  > Residence, 1880, Wadern']];
        yield 'more exact' => ["1 EMIG\n2 TYPE by ship from Bremen\n2 DATE MAY 1880\n2 PLAC Trier\n2 SOUR List\n2 NOTE new line", [
            'event moreExact: 1880 > MAY 1880', 'event_location addition:  > Trier', 'event_source addition:  > List',
            'event_text moreExact: By ship > by ship from Bremen', 'comment addition:  > new line',
        ]];
        yield 'another time' => ["1 EMIG\n2 DATE 1890\n2 PLAC Trier", ['newEvent addition:  > Emigration, 1890, Trier']];
        yield 'another type' => ["1 EVEN\n2 TYPE Arrival\n2 DATE 1880", ['newEvent addition:  > Arrival, 1880']];
        yield 'one year later' => ["1 EMIG\n2 DATE 1881", ['similarEvent difference: Emigration, By ship, 1880 > Emigration, 1881']];
        yield 'another text' => ["1 EMIG\n2 TYPE on foot\n2 DATE 1880", ['similarEvent difference: Emigration, By ship, 1880 > Emigration, on foot, 1880']];
        yield 'nothing in common' => ["1 EMIG\n2 PLAC Trier", ['similarEvent difference: Emigration, By ship, 1880 > Emigration, Trier']];
        yield 'a timespan is no day' => ["1 EMIG\n2 DATE FROM 1880 TO 1881", ['similarEvent difference: Emigration, By ship, 1880 > Emigration, FROM 1880 TO 1881']];
        yield 'only the best one is the same' => ["1 EMIG\n2 DATE 1880\n1 EMIG\n2 TYPE by ship\n2 DATE 1880", ['similarEvent difference: Emigration, By ship, 1880 > Emigration, 1880']];
    }

    public function testEventsOfCouples(): void
    {
        $changes = $this->compare("0 @A@ INDI\n1 NAME Anna /Eisen/\n0 @B@ INDI\n1 NAME Peter /Selmer/\n0 @F@ FAM\n1 HUSB @B@\n1 WIFE @A@\n1 MARR Y\n1 ENGA\n2 DATE 3 MAY 1869\n1 EVEN\n2 TYPE Separation\n2 DATE 1880", [], ['B' => 2]);

        self::assertSame(['event moreExact: 1869 > 3 MAY 1869', 'newEvent addition:  > Separation, 1880'], $changes['otherChanges']);
    }

    /**
     * The person has the further names "Anna Hof" (other name, source "Book", comment "Known line.") and "Annchen".
     *
     * @param list<string> $expected
     */
    #[DataProvider('furtherNames')]
    public function testFurtherNames(string $lines, array $expected): void
    {
        self::assertSame($expected, $this->compare("0 @A@ INDI\n1 NAME Anna /Eisen/\n" . $lines)['changes']);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function furtherNames(): iterable
    {
        yield 'same' => ["1 NAME ANNA /HOF/\n2 TYPE Something else\n2 SOUR Book", ['comment addition:  > Name, TYPE: Something else (GEDCOM: NAME.TYPE)']];
        yield 'more details' => ["1 NAME Anna /Hof/\n2 TYPE estate\n2 SOUR List\n2 NOTE new line", [
            'name_type moreExact: Other name > Hofname', 'name_source addition: Book > List', 'comment addition:  > new line',
        ]];
        yield 'new names' => ["1 NAME Anna /Test/\n2 TYPE aka\n1 NAME anna /test/", ['newName addition:  > Auch bekannt als: Anna Test']];
        yield 'nickname is a further name' => ["1 NAME Annchen\n2 TYPE aka", []];
        yield 'call name' => ["2 _RUFNAME Anna", ['call_name addition:  > Anna']];
        yield 'data without a field from an import in another language' => ["1 NAME ANNA /HOF/\n2 NOTE Name, Stand: legal (GEDCOM: NAME.STAT)\n3 CONT Feuerbestattung (GEDCOM: CREM)\n3 CONT Name, Stand: new (GEDCOM: NAME.STAT)\n2 SOUR Book", ['name_type moreExact: Other name > Auch bekannt als', 'comment addition:  > Name, Stand: new (GEDCOM: NAME.STAT)']];
        yield 'main name' => ["1 NAME anna /Eisen/", []];
    }

    public function testDeceasedIsOnlyAddedWithoutYear(): void
    {
        // The year of death of the person is already known.
        self::assertSame([], $this->compare("0 @A@ INDI\n1 NAME Anna /Eisen/\n1 DEAT Y")['changes']);
        $file = "0 @A@ INDI\n1 NAME Anna /Eisen/\n0 @B@ INDI\n1 NAME Peter /Selmer/\n1 DEAT Y";
        self::assertSame(['deceased addition:  > Y'], $this->compare($file, [], ['B' => 2])['otherChanges']);
    }

    public function testMissingAndEqualDataIsNoChange(): void
    {
        self::assertSame([], $this->compare("0 @A@ INDI\n1 NAME ANNA /EISEN/\n1 DEAT\n2 DATE ABT 1900\n1 OCCU Koechin")['changes']);
    }

    public function testPlaces(): void
    {
        foreach (['Wadern', 'Wadern, Kreis Merzig, Germany', 'wadern.'] as $place) {
            self::assertSame([], $this->compare("0 @A@ INDI\n1 NAME Anna /Eisen/\n1 BIRT\n2 PLAC " . $place)['changes'], $place);
        }
        self::assertSame(['birth_location difference: Wadern > Trier'], $this->compare("0 @A@ INDI\n1 NAME Anna /Eisen/\n1 BIRT\n2 PLAC Trier")['changes']);
    }

    /**
     * The first person has the address "Weg 1" in Wadern with the zip code of the place, 66687. The second one has no city,
     * but the own zip code 54290 and coordinates.
     *
     * @param list<string> $expected
     */
    #[DataProvider('addresses')]
    public function testAddress(string $person, string $lines, array $expected): void
    {
        $address = "\n1 ADDR " . $lines;
        $file = "0 @A@ INDI\n1 NAME Anna /Eisen/" . ($person === 'A' ? $address : '') . "\n0 @B@ INDI\n1 NAME Peter /Selmer/" . ($person === 'B' ? $address : '');

        self::assertSame($expected, $this->compare($file, [], ['B' => 2])[$person === 'A' ? 'changes' : 'otherChanges']);
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function addresses(): iterable
    {
        yield 'same' => ['A', "Weg 1\n2 CITY Wadern\n2 POST 66687", []];
        yield 'without zip code' => ['A', "Weg 1\n2 CITY Wadern", []];
        yield 'other zip code' => ['A', "Weg 1\n2 CITY Wadern\n2 POST 66688", ['address_zip difference: 66687 > 66688']];
        yield 'coordinates' => ['A', "Weg 1\n2 CITY Wadern\n2 _MAP\n3 LATI N49.5\n3 LONG E6.5", ['address_latitude addition:  > 49.5, 6.5']];
        yield 'new city has its zip code' => ['A', "Weg 1\n2 CITY Trier\n2 POST 54290\n2 _MAP\n3 LATI N49.5\n3 LONG E6.5", ['city difference: Wadern > Trier']];
        yield 'new street has its coordinates' => ['A', "Weg 2\n2 CITY Wadern\n2 _MAP\n3 LATI N49.5\n3 LONG E6.5", ['address difference: Weg 1 > Weg 2']];
        yield 'same details' => ['B', "Weg 1\n2 POST 54290\n2 _MAP\n3 LATI N49.50\n3 LONG E6.5", []];
        yield 'other coordinates' => ['B', "Weg 1\n2 _MAP\n3 LATI N49.6\n3 LONG E6.5", ['address_latitude difference: 49.5, 6.5 > 49.6, 6.5']];
    }

    public function testSourcesAreComparedOnce(): void
    {
        $file = "0 @A@ INDI\n1 NAME Anna /Eisen/\n1 NAME Anna /Hof/\n2 SOUR @S@\n1 EMIG\n2 DATE 1880\n2 SOUR @S@\n0 @S@ SOUR\n1 TITL book\n1 AUTH Peter\n1 PUBL 1880\n1 REPO @R@\n2 CALN 5\n0 @R@ REPO\n1 NAME trier";

        self::assertSame(
            ['event_source addition:  > book', 'name_type moreExact: Other name > Auch bekannt als', 'author difference: Anna > Peter', 'publication addition:  > 1880', 'call_number addition:  > 5'],
            $this->compare($file)['changes']
        );
    }

    /**
     * The person has these details of the source "Book": at the baptism page 174/67 and a link, one without any at the name
     * and one at the further name "Anna Hof".
     *
     * @param list<string> $expected
     */
    #[DataProvider('sourceDetails')]
    public function testSourceDetails(string $lines, array $expected): void
    {
        $changes = $this->compare("0 @A@ INDI\n1 NAME Anna /Eisen/\n" . $lines)['changes'];

        // The list of sources is not the subject of this test.
        self::assertSame($expected, array_values(array_filter($changes, static fn (string $change): bool => !str_contains($change, '_source '))));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function sourceDetails(): iterable
    {
        yield 'same page' => ["1 CHR\n2 SOUR BOOK\n3 PAGE 174/67\n3 NOTE Known line.", []];
        yield 'same link' => ["1 CHR\n2 SOUR Book\n3 _LINK https://example.org/1", []];
        yield 'only the source' => ["1 CHR\n2 SOUR Book", []];
        yield 'more about the same page' => [
            "1 CHR\n2 SOUR Book\n3 PAGE 174/67\n3 DATA\n4 TEXT Quote\n3 _LINK https://example.org/2\n3 NOTE new",
            ['quote addition:  > Quote', 'source_link addition:  > https://example.org/2', 'comment addition:  > new'],
        ];
        yield 'page for the link' => ["1 CHR\n2 SOUR Book\n3 PAGE 5\n3 _LINK https://example.org/1", ['page addition:  > 5']];
        yield 'other page' => ["1 CHR\n2 SOUR Book\n3 PAGE 180\n3 _LINK https://example.org/3", ['detail_baptism addition:  > Book, 180, https://example.org/3']];
        yield 'other source' => ["1 CHR\n2 SOUR List\n3 PAGE 174/67", ['detail_baptism addition:  > List, 174/67']];
        yield 'two pages' => [
            "1 CHR\n2 SOUR Book\n3 PAGE 2\n2 SOUR Book\n3 PAGE 174/67\n2 SOUR Book\n3 PAGE 3\n3 _LINK https://example.org/1",
            ['detail_baptism addition:  > Book, 2', 'page addition:  > 3'],
        ];
        yield 'name' => ["2 SOUR Book\n3 PAGE 1", ['page addition:  > 1']];
        yield 'other source of the name' => ["2 SOUR List\n3 PAGE 1", ['detail_name addition:  > List, 1']];
        yield 'only another source of the name' => ["2 SOUR List", []];
        yield 'birth' => ["1 BIRT\n2 SOUR Book\n3 PAGE 1", ['detail_birth addition:  > Book, 1']];
        yield 'event' => ["1 EMIG\n2 DATE 1880\n2 SOUR Book\n3 PAGE 1", ['detail_event addition:  > Book, 1']];
        yield 'further name' => ["1 NAME Anna /Hof/\n2 TYPE other\n2 SOUR Book\n3 PAGE 9\n3 DATA\n4 TEXT Other", ['quote difference: Text > Other']];
    }

    public function testMarriages(): void
    {
        $file = "0 @A@ INDI\n1 NAME Anna /Eisen/\n1 SEX F\n0 @B@ INDI\n1 NAME Peter /Selmer/\n1 SEX M\n0 @F1@ FAM\n1 HUSB @B@\n1 WIFE @A@\n1 MARR\n2 DATE 1870";

        $result = $this->compare($file, ['B']);
        self::assertSame(1, $result['newMarriages']);
        self::assertSame(['partner addition:  > Peter Selmer (+)'], $result['changes']);

        $result = $this->compare($file, [], ['B' => 2]);
        self::assertSame(0, $result['newMarriages']);
        self::assertSame(['marriage addition:  > 1870'], $result['otherChanges']);
    }

    /**
     * @param array<string, mixed> $marriage
     * @param array<string, int> $weddings
     * @param list<string> $expected
     */
    #[DataProvider('weddings')]
    public function testWeddings(array $marriage, array $weddings, string $lines, array $expected): void
    {
        $file = "0 @A@ INDI\n1 NAME Anna /Eisen/\n1 SEX F\n0 @B@ INDI\n1 NAME Peter /Selmer/\n1 SEX M\n0 @F1@ FAM\n1 HUSB @B@\n1 WIFE @A@\n" . $lines;

        self::assertSame($expected, $this->compare($file, [], ['B' => 2], $marriage, $weddings)['otherChanges']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, int>, string, list<string>}>
     */
    public static function weddings(): iterable
    {
        $civil = ['marriage_type' => 'civil', 'marriage_year' => 1870];
        $both = "1 MARR\n2 TYPE RELI\n2 DATE 1872\n1 MARR\n2 TYPE CIVIL\n2 DATE 1870";
        yield 'new type' => [['marriage_year' => 1870], [], "1 MARR\n2 TYPE RELI\n2 DATE 1870", ['marriage_type addition:  > Church wedding']];
        yield 'new date and type' => [[], [], "1 MARR\n2 TYPE CIVIL\n2 DATE 1870", ['marriage addition:  > 1870', 'marriage_type addition:  > Standesamt']];
        yield 'other date' => [['marriage_year' => 1870], [], "1 MARR\n2 TYPE RELI\n2 DATE 1872", ['marriage difference: 1870 > 1872', 'marriage_type difference:  > Church wedding']];
        yield 'same weddings in another order' => [$civil, ['church_wedding' => 1872], $both, []];
        yield 'new church wedding' => [$civil, [], "1 MARR\n2 TYPE RELI\n2 DATE 1872", ['newEvent addition:  > Church wedding, 1872']];
        yield 'one of them is new' => [$civil, [], $both, ['newEvent addition:  > Church wedding, 1872']];
        yield 'main wedding of the tree without type' => [['marriage_year' => 1870], ['church_wedding' => 1872], "1 MARR\n2 TYPE RELI\n2 DATE 1872", []];
        yield 'file without type' => [$civil, [], "1 MARR\n2 DATE 1870", []];
    }

    /**
     * @param list<string> $new
     * @param array<string, int> $matches
     * @param array<string, mixed> $marriage Values of the marriage in the family tree
     * @param array<string, int> $weddings Years of further weddings in the family tree by type
     * @return array{changes:list<string>, otherChanges:list<string>, newMarriages:int}
     */
    private function compare(string $records, array $new = [], array $matches = [], array $marriage = [], array $weddings = []): array
    {
        $events = [];
        foreach (['birth', 'baptism', 'death', 'burial', 'marriage', 'divorce'] as $event) {
            foreach (['day', 'month', 'year', 'day_two', 'month_two', 'year_two', 'precision', 'location', 'source'] as $part) {
                $events[$event . '_' . $part] = 0;
            }
        }
        $event = ['event_name' => ''] + array_fill_keys(array_map(static fn (string $part): string => 'event_' . $part, ['day', 'month', 'year', 'day_two', 'month_two', 'year_two', 'precision']), 0) + ['event_location' => '', 'event_source' => ''];
        $person = $events + array_fill_keys(['title', 'call_name', 'nickname', 'city', 'denomination', 'death_reason', 'address', 'address_zip', 'address_latitude', 'address_longitude', 'phone', 'mobile', 'email', 'education', 'source_general', 'father', 'mother', 'address_in_use'], '');
        $tree = new FamilyTree(
            [
                1 => ['uid' => 1, 'gender' => 'f', 'birth_name' => '1', 'birth_year' => 1850, 'birth_location' => '5', 'death_year' => 1900, 'burial_year' => 1900, 'profession' => '1', 'comment' => 'Known line.', 'address' => 'Weg 1', 'address_in_use' => 1, 'city' => '5'] + $person,
                2 => ['uid' => 2, 'gender' => 'm', 'birth_name' => '2', 'profession' => '', 'comment' => '', 'address' => 'Weg 1', 'address_zip' => '54290', 'address_latitude' => '49.5', 'address_longitude' => '6,5'] + $person,
            ],
            [9 => $marriage + ['uid' => 9, 'self' => '2', 'spouse' => '1', 'm_marriage_name' => '', 'f_marriage_name' => '', 'm_comment' => '', 'married' => 1, 'divorced' => 0] + $events],
            [],
            [
                5 => ['uid' => 5, 'city' => 'Wadern', 'zip' => 66687, 'region_name' => 'Saarland', 'country_name' => 'Deutschland'],
                7 => ['uid' => 7, 'city' => '', 'zip' => 0, 'region' => 0, 'country' => 54, 'region_name' => '', 'country_name' => 'Deutschland'],
            ],
            [6 => ['uid' => 6, 'source' => 'Book', 'author' => 'Anna', 'archive' => 'Trier']],
            ['surnames' => [1 => 'Eisen', 2 => 'Selmer'], 'givennames' => [1 => 'Anna', 2 => 'Peter'], 'profession' => [1 => 'Köchin']],
            ['first_name' => [1 => [1], 2 => [2]]],
            events: [
                EventTypes::PERSON => [1 => [
                    ['uid' => 20, 'event_type' => 'emigration', 'event_text' => 'By ship', 'event_year' => 1880, 'comment' => 'Known line.'] + $event,
                    ['uid' => 22, 'event_type' => 'residence', 'event_text' => '', 'comment' => '', 'event_location' => '7'] + $event,
                ]],
                EventTypes::COUPLE => [9 => [
                    ['uid' => 21, 'event_type' => 'engagement', 'event_text' => '', 'event_year' => 1869, 'comment' => ''] + $event,
                    ...array_map(static fn (string $type, int $year): array => ['uid' => 23, 'event_type' => $type, 'event_text' => '', 'event_year' => $year, 'comment' => ''] + $event, array_keys($weddings), $weddings),
                ]],
            ],
            eventTypes: TestEnvironment::eventTypes(),
            furtherNames: [1 => [
                ['uid' => 30, 'name_type' => 'other', 'given_names' => 'Anna', 'surname' => 'Hof', 'name_source' => '6', 'comment' => "Known line.\nName, Status: legal (GEDCOM: NAME.STAT)\nCremation (GEDCOM: CREM)"],
                ['uid' => 31, 'name_type' => 'aka', 'given_names' => 'Annchen', 'surname' => '', 'name_source' => '', 'comment' => ''],
            ]],
            nameTypes: TestEnvironment::nameTypes(),
            sourceDetails: [
                'person' => [1 => [
                    ['uid' => 40, 'fact' => 'baptism', 'source' => 6, 'page' => '174/67', 'quote' => '', 'source_link' => '', 'comment' => 'Known line.'],
                    ['uid' => 41, 'fact' => 'baptism', 'source' => 6, 'page' => '', 'quote' => '', 'source_link' => 'https://example.org/1', 'comment' => ''],
                    ['uid' => 42, 'fact' => 'name', 'source' => 6, 'page' => '', 'quote' => '', 'source_link' => '', 'comment' => ''],
                ]],
                'furthername' => [30 => [['uid' => 43, 'fact' => '', 'source' => 6, 'page' => '9', 'quote' => 'Text', 'source_link' => '', 'comment' => '']]],
            ]
        );
        $certain = array_map(static fn (int $uid): PersonMatch => new PersonMatch('A', $uid, 20.0, [], []), ['A' => 1] + $matches);
        $comparer = new RecordComparer(new NameComparer(), new PersonDescriber(new DateFormatter()), new EventMatcher(new NameComparer(), new PersonDescriber(new DateFormatter())));
        $result = $comparer->compare(TestEnvironment::plan(TestEnvironment::parseRecords($records)), $tree, new MatchResult($certain, [], $new, []));
        $toText = static fn (array $changes): array => array_map(
            static fn (Change $change): string => $change->field . ' ' . $change->kind->value . ': ' . $change->treeValue . ' > ' . $change->fileValue,
            $changes
        );

        return ['changes' => $toText($result->changes['A']), 'otherChanges' => $toText($result->changes['B'] ?? []), 'newMarriages' => count($result->newMarriages)];
    }
}
