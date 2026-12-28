<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tests\Unit\Merge;

use KBM\GyGedcom\Merge\HintFinder;
use KBM\GyGedcom\Merge\MatchResult;
use KBM\GyGedcom\Merge\NameComparer;
use KBM\GyGedcom\Merge\PersonMatcher;
use KBM\GyGedcom\Merge\PersonProfile;
use KBM\GyGedcom\Merge\ProfileBuilder;
use KBM\GyGedcom\Tests\Unit\TestEnvironment;
use PHPUnit\Framework\TestCase;

/**
 * Both sides are written as GEDCOM here. The number of an identifier is the uid in the family tree.
 */
final class PersonMatcherTest extends TestCase
{
    private const FAMILY = <<<'GED'
        0 @I1@ INDI
        1 NAME Johann /Selmer/
        1 SEX M
        1 BIRT
        2 DATE 12 MAR 1850
        2 PLAC Wadern
        1 FAMS @F1@
        0 @I2@ INDI
        1 NAME Anna /Eisen/
        1 SEX F
        1 FAMS @F1@
        0 @I3@ INDI
        1 NAME Peter /Selmer/
        1 SEX M
        1 FAMC @F1@
        0 @F1@ FAM
        1 HUSB @I1@
        1 WIFE @I2@
        1 CHIL @I3@
        GED;

    public function testRelativesAreRecognizedWithoutDates(): void
    {
        $file = strtr(self::FAMILY, ['@I1@' => '@A@', '@I2@' => '@B@', '@I3@' => '@C@', 'Eisen' => 'Eysen', 'Johann' => 'Johannes']);

        self::assertSame(['A' => 1, 'B' => 2, 'C' => 3], $this->getCertain($this->match($file, self::FAMILY)));
    }

    public function testNumericIdentifiers(): void
    {
        $file = strtr(self::FAMILY, ['@I1@' => '@7@', '@I2@' => '@8@', '@I3@' => '@9@']);

        self::assertSame([7 => 1, 8 => 2, 9 => 3], $this->getCertain($this->match($file, self::FAMILY)));
    }

    public function testNameAloneIsNotEnough(): void
    {
        $result = $this->match("0 @A@ INDI\n1 NAME Peter /Selmer/", "0 @I3@ INDI\n1 NAME Peter /Selmer/");

        self::assertSame([], $result->certain);
        self::assertSame([3], array_column($result->uncertain['A'], 'uid'));
    }

    public function testTwoSimilarPeopleNeedADecision(): void
    {
        $person = "\n1 NAME Peter /Selmer/\n1 BIRT\n2 DATE 1850\n2 PLAC Wadern\n1 DEAT\n2 DATE 1900";
        $result = $this->match('0 @A@ INDI' . $person, '0 @I3@ INDI' . $person . "\n0 @I4@ INDI" . $person);

        self::assertSame([], $result->certain);
        self::assertSame([3, 4], array_column($result->uncertain['A'], 'uid'));
    }

    public function testTwinsAreDifferentPeople(): void
    {
        $twins = self::FAMILY . "\n0 @I4@ INDI\n1 NAME Paul /Selmer/\n1 SEX M\n1 BIRT\n2 DATE 1 JAN 1880\n1 FAMC @F1@";
        $file = strtr($twins, ['Paul' => 'Jakob', '@I4@' => '@A@']);
        $result = $this->match($file, $twins);

        self::assertArrayNotHasKey('A', $result->certain);
    }

    public function testContradictionsPreventAMatch(): void
    {
        $person = "\n1 NAME Peter /Selmer/\n1 SEX M\n1 BIRT\n2 DATE 1850";
        foreach ([['1 SEX M', '1 SEX F'], ['1850', '1890'], ['Peter', 'Heribert']] as [$search, $replace]) {
            $result = $this->match('0 @A@ INDI' . str_replace($search, $replace, $person), '0 @I3@ INDI' . $person);

            self::assertSame(['A'], $result->new, $replace);
        }
    }

    public function testReferenceNumberIsEnoughButNotWithAContradiction(): void
    {
        $tree = "0 @I3@ INDI\n1 NAME Anna /Eisen/\n1 SEX F";

        $result = $this->match("0 @A@ INDI\n1 NAME Anna /Schmidt/\n1 SEX F", $tree, ['A' => 3]);
        self::assertSame(['A' => 3], $this->getCertain($result));

        $result = $this->match("0 @A@ INDI\n1 NAME Peter /Schmidt/\n1 SEX M", $tree, ['A' => 3]);
        self::assertSame(['sex', 'givenName'], $result->uncertain['A'][0]->conflicts);
    }

    public function testWrongDatesOnBothSides(): void
    {
        $person = "1 NAME Peter /Selmer/\n1 BIRT\n2 DATE 3 MAY 1983\n1 BURI\n2 DATE 1900";

        self::assertSame(['A' => 3], $this->getCertain($this->match("0 @A@ INDI\n" . $person, "0 @I3@ INDI\n" . $person)));
    }

    public function testEmptyPeople(): void
    {
        self::assertSame(['A'], $this->match("0 @A@ INDI\n1 NAME N.N. //\n1 BIRT\n2 DATE 1900", self::FAMILY)->empty);
    }

    public function testIdentifiersAreOnlyUsedIfTheNamesFit(): void
    {
        $nameComparer = new NameComparer();
        $finder = new HintFinder($nameComparer);
        $tree = $this->build(self::FAMILY);

        $people = (new ProfileBuilder($nameComparer))->buildFromPlan(TestEnvironment::plan(TestEnvironment::parseRecords(self::FAMILY)));
        $finder->addHints($people, $tree, [['I1' => 2, 'I2' => 1, 'I3' => 3], ['I1' => 1, 'I2' => 2, 'I3' => 3]]);

        self::assertSame([1, 2, 3], array_values(array_map(static fn (PersonProfile $person): int => $person->hint, $people)));
    }

    public function testIdentifiersOfAnEarlierImport(): void
    {
        $people = "0 @A@ INDI\n1 NAME Karl /Weber/\n1 SEX M\n0 @B@ INDI\n1 NAME Anna\n1 SEX F\n0 @C@ INDI\n1 NAME Emil /Sommer/\n1 SEX M";
        $tree = "0 @I1@ INDI\n1 NAME Karl /Weber/\n1 SEX M\n0 @I2@ INDI\n1 NAME Anna\n1 SEX F\n0 @I3@ INDI\n1 NAME Paul Emil /Sommer/\n1 SEX M";

        self::assertSame([], $this->getCertain($this->match($people, $tree)));

        // The third one may be a brother.
        $result = $this->match($people, $tree, hints: ['A' => 1, 'B' => 2, 'C' => 3]);
        self::assertSame(['A' => 1, 'B' => 2], $this->getCertain($result));
        self::assertNotContains('hint', $result->uncertain['C'][0]->reasons ?? []);
    }

    public function testDecisions(): void
    {
        $file = "0 @A@ INDI\n1 NAME Karl /Weber/\n1 SEX M\n1 FAMS @F1@\n0 @B@ INDI\n1 NAME Anna /Eisen/\n1 SEX F\n1 FAMS @F1@\n0 @F1@ FAM\n1 HUSB @A@\n1 WIFE @B@";

        $result = $this->match($file, self::FAMILY);
        self::assertSame([], $this->getCertain($result));

        // The wife is recognized because of the decision about the husband.
        $result = $this->match($file, self::FAMILY, decisions: ['A' => 1]);
        self::assertSame(['A' => 1, 'B' => 2], $this->getCertain($result));
        self::assertContains('decision', $result->certain['A']->reasons);

        $result = $this->match(self::FAMILY, self::FAMILY, decisions: ['I1' => null]);
        self::assertSame(['I1'], $result->new);
        self::assertArrayNotHasKey('I1', $result->uncertain);

        // Nobody can be two people, and unknown people are ignored.
        $result = $this->match($file, self::FAMILY, decisions: ['A' => 1, 'B' => 1]);
        self::assertSame(1, $result->certain['A']->uid);
        self::assertNotSame(1, ($result->certain['B'] ?? null)?->uid);
        self::assertSame([], $this->getCertain($this->match($file, self::FAMILY, decisions: ['A' => 999])));
    }

    /**
     * @param array<string, int> $links
     * @param array<string, int|null> $decisions
     * @param array<string, int> $hints
     */
    private function match(string $file, string $tree, array $links = [], array $decisions = [], array $hints = []): MatchResult
    {
        $nameComparer = new NameComparer();
        $people = (new ProfileBuilder($nameComparer))->buildFromPlan(TestEnvironment::plan(TestEnvironment::parseRecords($file)), $links);
        foreach ($hints as $id => $uid) {
            $people[$id]->hint = $uid;
        }

        return (new PersonMatcher($nameComparer))->match($people, $this->build($tree), $decisions);
    }

    /**
     * @return array<int, PersonProfile>
     */
    private function build(string $tree): array
    {
        $tree = preg_replace('/@I(\d+)@/', '@$1@', $tree) ?? '';

        return (new ProfileBuilder(new NameComparer()))->buildFromPlan(TestEnvironment::plan(TestEnvironment::parseRecords($tree)));
    }

    /**
     * @return array<int|string, int>
     */
    private function getCertain(MatchResult $result): array
    {
        return array_map(static fn ($match): int => $match->uid, $result->certain);
    }
}
