<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tests\Unit\Merge;

use KBM\GyGedcom\Gedcom\DateFormatter;
use KBM\GyGedcom\Gedcom\Message;
use KBM\GyGedcom\Merge\Change;
use KBM\GyGedcom\Merge\MatchResult;
use KBM\GyGedcom\Merge\NameComparer;
use KBM\GyGedcom\Merge\PersonDescriber;
use KBM\GyGedcom\Merge\PersonMatch;
use KBM\GyGedcom\Merge\RecordComparer;
use KBM\GyGedcom\Tests\Unit\TestEnvironment;
use KBM\GyGedcom\Tree\EventTypes;
use KBM\GyGedcom\Tree\FamilyTree;
use PHPUnit\Framework\TestCase;

final class RecordComparerTest extends TestCase
{
    public function testPerson(): void
    {
        $result = $this->compare(<<<'GED'
            0 @A@ INDI
            1 NAME Anna Maria /Eisen/
            2 NICK Anni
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
            'nickname addition:  > Anni',
            'comment addition:  > new line',
            'father addition:  > Jakob Eisen (+)',
        ], $result['changes']);
    }

    public function testNewEventsAreReported(): void
    {
        $result = $this->compare("0 @A@ INDI\n1 NAME Anna /Eisen/\n1 EMIG\n2 TYPE by ship\n2 DATE 1880\n1 EMIG\n2 DATE 1890\n2 PLAC Trier\n1 EVEN\n2 TYPE Arrival\n2 DATE 1891");

        self::assertSame([], $result['changes']);
        self::assertSame(['eventNotMerged Anna Eisen: Emigration – 1890, Trier', 'eventNotMerged Anna Eisen: Arrival – 1891'], $result['messages']);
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
     * @param list<string> $new
     * @param array<string, int> $matches
     * @return array{messages:list<string>, changes:list<string>, otherChanges:list<string>, newMarriages:int}
     */
    private function compare(string $records, array $new = [], array $matches = []): array
    {
        $events = [];
        foreach (['birth', 'baptism', 'death', 'burial', 'marriage', 'divorce'] as $event) {
            foreach (['day', 'month', 'year', 'day_two', 'month_two', 'year_two', 'precision', 'location', 'source'] as $part) {
                $events[$event . '_' . $part] = 0;
            }
        }
        $person = $events + array_fill_keys(['title', 'nickname', 'life_location', 'city', 'denomination', 'death_reason', 'address', 'phone', 'mobile', 'email', 'education', 'source_general', 'father', 'mother'], '');
        $tree = new FamilyTree(
            [
                1 => ['uid' => 1, 'gender' => 'f', 'birth_name' => '1', 'birth_year' => 1850, 'birth_location' => '5', 'death_year' => 1900, 'burial_year' => 1900, 'profession' => '1', 'comment' => 'Known line.'] + $person,
                2 => ['uid' => 2, 'gender' => 'm', 'birth_name' => '2', 'profession' => '', 'comment' => ''] + $person,
            ],
            [9 => ['uid' => 9, 'self' => '2', 'spouse' => '1', 'm_marriage_name' => '', 'f_marriage_name' => '', 'm_comment' => '', 'married' => 1, 'divorced' => 0] + $events],
            [],
            [5 => ['uid' => 5, 'city' => 'Wadern', 'region_name' => 'Saarland', 'country_name' => 'Deutschland']],
            [],
            ['surnames' => [1 => 'Eisen', 2 => 'Selmer'], 'givennames' => [1 => 'Anna', 2 => 'Peter'], 'profession' => [1 => 'Köchin']],
            ['first_name' => [1 => [1], 2 => [2]]],
            events: [EventTypes::PERSON => [1 => [['event_type' => 'emigration', 'event_name' => '', 'event_text' => 'By ship', 'event_year' => 1880]]]],
            eventTypes: TestEnvironment::eventTypes()
        );
        $certain = array_map(static fn (int $uid): PersonMatch => new PersonMatch('A', $uid, 20.0, [], []), ['A' => 1] + $matches);
        $comparer = new RecordComparer(new NameComparer(), new PersonDescriber(new DateFormatter()));
        $result = $comparer->compare(TestEnvironment::plan(TestEnvironment::parseRecords($records)), $tree, new MatchResult($certain, [], $new, []));
        $toText = static fn (array $changes): array => array_map(
            static fn (Change $change): string => $change->field . ' ' . $change->kind->value . ': ' . $change->treeValue . ' > ' . $change->fileValue,
            $changes
        );

        return ['messages' => array_map(static fn (Message $message): string => $message->key . ' ' . $message->detail, $result->messages), 'changes' => $toText($result->changes['A']), 'otherChanges' => $toText($result->changes['B'] ?? []), 'newMarriages' => count($result->newMarriages)];
    }
}
