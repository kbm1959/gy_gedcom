<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tests\Unit\Merge;

use KBM\GyGedcom\Gedcom\DateFormatter;
use KBM\GyGedcom\Merge\Branch;
use KBM\GyGedcom\Merge\EventMatcher;
use KBM\GyGedcom\Merge\MatchResult;
use KBM\GyGedcom\Merge\NameComparer;
use KBM\GyGedcom\Merge\PersonDescriber;
use KBM\GyGedcom\Merge\PersonMatch;
use KBM\GyGedcom\Merge\ProfileBuilder;
use KBM\GyGedcom\Merge\RecordComparer;
use KBM\GyGedcom\Tests\Unit\TestEnvironment;
use KBM\GyGedcom\Tree\FamilyTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BranchTest extends TestCase
{
    /** 1 and 2 are the parents of 3 and 4. 3 and 5 are the parents of 6, 7 is the father of 5. */
    private const FILE = "0 @1@ INDI\n1 NAME A /A/\n0 @2@ INDI\n1 NAME B /B/\n0 @3@ INDI\n1 NAME C /A/\n0 @4@ INDI\n1 NAME D /A/\n0 @5@ INDI\n1 NAME E /E/\n0 @6@ INDI\n1 NAME F /A/\n"
        . "0 @7@ INDI\n1 NAME G /E/\n0 @F1@ FAM\n1 HUSB @1@\n1 WIFE @2@\n1 CHIL @3@\n1 CHIL @4@\n0 @F2@ FAM\n1 HUSB @3@\n1 WIFE @5@\n1 CHIL @6@\n0 @F3@ FAM\n1 HUSB @7@\n1 CHIL @5@";

    /**
     * @param list<int> $expected
     */
    #[DataProvider('provideBranches')]
    public function testFind(int $start, string $scope, array $expected): void
    {
        $people = (new ProfileBuilder(new NameComparer()))->buildFromPlan(TestEnvironment::plan(TestEnvironment::parseRecords(self::FILE)));
        $branch = array_keys((new Branch())->find($people, $start, $scope));
        sort($branch);

        self::assertSame($expected, $branch);
    }

    /**
     * @return list<array{int, string, list<int>}>
     */
    public static function provideBranches(): array
    {
        return [
            [3, Branch::ANCESTORS, [1, 2, 3]],
            [6, Branch::ANCESTORS, [1, 2, 3, 5, 6, 7]],
            [1, Branch::DESCENDANTS, [1, 2, 3, 4, 5, 6]],
            [3, Branch::BOTH, [1, 2, 3, 5, 6]],
        ];
    }

    public function testLimit(): void
    {
        $match = new PersonMatch('1', 11, 20.0, [], []);
        $result = (new Branch())->limit(new MatchResult([1 => $match, 2 => $match], [3 => [$match], 4 => [$match]], [5, 6], [7], [8]), [1 => true, 3 => true, 5 => true]);

        self::assertSame([[1], [3], [5], [], []], [array_keys($result->certain), array_keys($result->uncertain), $result->new, $result->empty, $result->skipped]);
        self::assertSame([2 => $match, 4 => null, 6 => null, 7 => null, 8 => null], $result->outside);
        self::assertSame([1 => 11, 2 => 11], $result->getKnownPeople());
    }

    public function testConnectionsToTheRestOfTheTree(): void
    {
        $plan = TestEnvironment::plan(TestEnvironment::parseRecords(self::FILE));
        $match = static fn (int $id, int $uid): PersonMatch => new PersonMatch((string)$id, $uid, 20.0, [], []);
        // Only 3 is merged and new. Both parents are known, 5 is not.
        $result = (new RecordComparer(new NameComparer(), new PersonDescriber(new DateFormatter()), new EventMatcher(new NameComparer(), new PersonDescriber(new DateFormatter()))))->compare(
            $plan,
            new FamilyTree([11 => ['uid' => 11], 12 => ['uid' => 12]]),
            new MatchResult([], [], [3], [], [], [1 => $match(1, 11), 2 => $match(2, 12), 4 => null, 5 => null, 6 => null, 7 => null])
        );

        // The marriage of the parents is not part of the branch, and the one with the unknown wife is not possible.
        self::assertSame([], $result->newMarriages);
        self::assertSame([], $result->changes);
    }
}
