<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tests\Unit\Merge;

use KBM\GyGedcom\Import\ImportPlan;
use KBM\GyGedcom\Merge\Change;
use KBM\GyGedcom\Merge\ChangeKind;
use KBM\GyGedcom\Merge\Comparison;
use KBM\GyGedcom\Merge\MatchResult;
use KBM\GyGedcom\Merge\MergePlan;
use KBM\GyGedcom\Merge\MergePlanner;
use KBM\GyGedcom\Merge\PersonMatch;
use KBM\GyGedcom\Tests\Unit\TestEnvironment;
use KBM\GyGedcom\Tree\EventTypes;
use KBM\GyGedcom\Tree\FamilyTree;
use PHPUnit\Framework\TestCase;

final class MergePlannerTest extends TestCase
{
    /** B is the child of A and C */
    private const FILE = "0 @A@ INDI\n1 NAME Peter /Selmer/\n1 OCCU Bauer\n0 @B@ INDI\n1 NAME Karl /Selmer/\n1 BIRT\n2 PLAC Trier\n1 FAMC @F1@\n"
        . "0 @C@ INDI\n1 NAME Anna /Eisen/\n0 @F1@ FAM\n1 HUSB @A@\n1 WIFE @C@\n1 CHIL @B@";

    public function testOnlyUsedRecordsAreSaved(): void
    {
        $file = $this->createFile();
        $plan = $this->plan($file, ['A' => 1], ['B'], ['C'], []);

        self::assertSame(['B'], array_keys($plan->additions->people));
        self::assertSame('A', $plan->additions->people['B']->getKey('father'));
        // The mother is left out.
        self::assertSame('', $plan->additions->people['B']->getKey('mother'));
        self::assertSame('C', $file->people['B']->getKey('mother'));
        self::assertSame(['Selmer'], array_keys($plan->additions->names['surnames']));
        self::assertArrayNotHasKey('profession', $plan->additions->names);
        self::assertCount(1, $plan->additions->places);
        self::assertSame(['A' => 1], $plan->knownPeople);
        self::assertSame(['A' => 3], $plan->positions['marriage']);
    }

    public function testNewPeopleKeepTheirEvents(): void
    {
        $file = TestEnvironment::plan(TestEnvironment::parseRecords("0 @N@ INDI\n1 NAME Eva /Neu/\n1 EMIG\n2 DATE 1880\n2 PLAC Boston\n2 SOUR List"));
        $additions = $this->plan($file, [], ['N'], [], [])->additions;

        self::assertCount(1, $additions->people['N']->events);
        self::assertSame(['Boston'], array_column(array_column($additions->places, 'fields'), 'city'));
        self::assertSame(['List'], array_column(array_column($additions->sources, 'fields'), 'source'));
    }

    public function testEventsOfKnownPeople(): void
    {
        $file = TestEnvironment::plan(TestEnvironment::parseRecords("0 @A@ INDI\n1 EMIG\n2 PLAC Boston\n1 EMIG\n2 PLAC Trier\n1 EMIG\n2 PLAC Wadern"));
        $changes = [];
        foreach ($file->people['A']->events as $index => $event) {
            $kind = $index === 2 ? ChangeKind::Difference : ChangeKind::Addition;
            $changes[] = new Change('v' . $index, $index === 2 ? 'similarEvent' : 'newEvent', $kind, '', 'x', uid: 1, draft: $event);
        }
        $plan = $this->plan($file, ['A' => 1], [], [], ['A' => $changes]);

        self::assertSame([['person', 1, 8], ['person', 1, 9]], array_map(static fn (array $event): array => [$event['table'], $event['uid'], $event['sorting']], $plan->additions->events));
        self::assertSame(['Boston', 'Trier'], array_column(array_column($plan->additions->places, 'fields'), 'city'));
        self::assertSame([], $plan->updates);
        self::assertSame(2, $plan->getCounts()['newEvents']);
    }

    public function testFurtherNames(): void
    {
        $file = TestEnvironment::plan(TestEnvironment::parseRecords("0 @A@ INDI\n1 NAME Eva /Alt/\n1 NAME Eva /Eins/\n2 SOUR List\n1 NAME Eva /Zwei/\n2 SOUR Unused\n0 @N@ INDI\n1 NAME Eva /Neu/\n1 NAME Eva /Drei/\n2 SOUR Book"));
        $changes = [];
        foreach ($file->people['A']->furtherNames as $index => $name) {
            $changes[] = $change = new Change('w' . $index, 'newName', ChangeKind::Addition, '', 'x', uid: 1, draft: $name);
            $change->isTaken = $index === 0;
        }
        $plan = $this->plan($file, ['A' => 1], ['N'], [], ['A' => $changes]);

        self::assertCount(1, $plan->additions->people['N']->furtherNames);
        self::assertSame([[1, 5]], array_map(static fn (array $name): array => [$name['uid'], $name['sorting']], $plan->additions->furtherNames));
        self::assertEqualsCanonicalizing(['List', 'Book'], array_column(array_column($plan->additions->sources, 'fields'), 'source'));
        self::assertSame([], $plan->updates);
        self::assertSame(1, $plan->getCounts()['newNames']);
    }

    public function testSourceDetails(): void
    {
        $file = TestEnvironment::plan(TestEnvironment::parseRecords("0 @A@ INDI\n1 NAME Eva /Alt/\n2 SOUR Name\n3 PAGE 4\n1 BIRT\n2 SOUR Taken\n3 PAGE 1\n1 DEAT\n2 SOUR Refused\n3 PAGE 2\n1 CHR\n2 SOUR Known\n3 PAGE 3\n0 @N@ INDI\n1 NAME Eva /Neu/\n2 SOUR New"));
        $person = $file->people['A'];
        $build = static fn (int $index, string $fact, int $source = 0): Change
            => new Change('d' . $index, 'detail_' . $fact, ChangeKind::Addition, '', 'x', uid: 1, draft: $person->sourceDetails[$index], source: $source);
        self::assertSame(['name', 'birth', 'baptism', 'death'], array_column(array_column($person->sourceDetails, 'fields'), 'fact'));
        $changes = [
            new Change('birth_source', 'birth_source', ChangeKind::Addition, '', 'x', uid: 1, draft: $person),
            $build(1, 'birth'),
            new Change('birth_name_source', 'birth_name_source', ChangeKind::Addition, '', 'x', uid: 1, draft: $person),
            $refused = new Change('death_source', 'death_source', ChangeKind::Addition, '', 'x', uid: 1, draft: $person),
            $build(3, 'death'),
            $build(0, 'name'),
            $build(2, 'baptism', 8),
        ];
        $refused->isTaken = false;
        $plan = $this->plan($file, ['A' => 1], ['N'], [], ['A' => $changes]);

        // The details of a refused source are refused, too.
        self::assertSame(
            [['birth', ['person', 1], 0], ['name', ['person', 1], 0], ['baptism', ['person', 1], 8]],
            array_map(static fn (array $detail): array => [$detail['draft']->fields['fact'], $detail['owner'], $detail['source']], $plan->additions->sourceDetails)
        );
        self::assertEqualsCanonicalizing(['New', 'Taken', 'Name'], array_column(array_column($plan->additions->sources, 'fields'), 'source'));
        self::assertSame([$changes[0], $changes[2]], $plan->updates);
        self::assertSame(3, $plan->getCounts()['newSourceDetails']);
    }

    public function testOwners(): void
    {
        $tree = new FamilyTree(
            [],
            [],
            events: ['person' => [1 => [['uid' => 5]]], 'couple' => [9 => [['uid' => 6], ['uid' => '7']]]],
            furtherNames: [2 => [['uid' => 5]]]
        );

        self::assertSame(['person', 1], $tree->findOwner('event', 5));
        self::assertSame(['marriage', 9], $tree->findOwner('event', 7));
        self::assertSame(['person', 2], $tree->findOwner('furthername', 5));
        self::assertSame(['marriage', 9], $tree->findOwner('marriage', 9));
    }

    public function testChanges(): void
    {
        $file = $this->createFile();
        $profession = new Change('profession', 'profession', ChangeKind::Addition, '', 'Bauer', uid: 1, draft: $file->people['A'], items: ['Bauer']);
        $partner = new Change('n0', 'partner', ChangeKind::Addition, '', 'Anna Eisen', draft: $file->marriages[0]);

        $plan = $this->plan($file, ['A' => 1], ['B', 'C'], [], ['A' => [$profession, $partner]], [0]);
        self::assertSame(['Bauer'], array_keys($plan->additions->names['profession']));
        self::assertCount(1, $plan->additions->marriages);
        self::assertSame([$profession], $plan->updates);

        $profession->isTaken = $partner->isTaken = false;
        $plan = $this->plan($file, ['A' => 1], ['B', 'C'], [], ['A' => [$profession, $partner]], [0]);
        self::assertArrayNotHasKey('profession', $plan->additions->names);
        self::assertSame([], $plan->additions->marriages);
        self::assertSame([], $plan->updates);
    }

    public function testNobodyBecomesTheirOwnAncestor(): void
    {
        // In the family tree, person 1 is the child of person 2. In the file, it is the other way round.
        $file = $this->createFile();
        $father = new Change('father', 'father', ChangeKind::Addition, '', 'Peter Selmer', uid: 2, draft: $file->people['B']);

        self::assertSame(['Selmer, Peter', 'Selmer, Karl'], $this->plan($file, ['A' => 1, 'B' => 2], ['C'], [], ['B' => [$father]])->loop);

        $father->isTaken = false;
        self::assertSame([], $this->plan($file, ['A' => 1, 'B' => 2], ['C'], [], ['B' => [$father]])->loop);
    }

    private function createFile(): ImportPlan
    {
        return TestEnvironment::plan(TestEnvironment::parseRecords(self::FILE));
    }

    /**
     * @param array<string, int> $certain
     * @param list<string> $new
     * @param list<string> $skipped
     * @param array<string, list<Change>> $changes
     * @param list<int> $newMarriages
     */
    private function plan(ImportPlan $file, array $certain, array $new, array $skipped, array $changes, array $newMarriages = []): MergePlan
    {
        $tree = new FamilyTree(
            [1 => ['uid' => 1, 'label_name' => 'Selmer, Peter', 'father' => '2', 'mother' => ''], 2 => ['uid' => 2, 'label_name' => 'Selmer, Karl', 'father' => '', 'mother' => '']],
            [5 => ['uid' => 5, 'self' => '8', 'spouse' => '1', 'sorting_self' => 7, 'sorting_spouse' => 3]],
            events: [EventTypes::PERSON => [1 => [['uid' => 3, 'sorting' => 7]]]],
            furtherNames: [1 => [['uid' => 6, 'sorting' => 4]]],
            sourceDetails: ['person' => [1 => [['uid' => 9, 'sorting' => 5]]]]
        );
        $matches = [];
        foreach ($certain as $id => $uid) {
            $matches[$id] = new PersonMatch($id, $uid, 20.0, [], []);
        }

        return (new MergePlanner())->build($file, $tree, new MatchResult($matches, [], $new, [], $skipped), new Comparison($changes, $newMarriages, []));
    }
}
