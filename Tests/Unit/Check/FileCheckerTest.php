<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tests\Unit\Check;

use KBM\GyGedcom\Check\CheckResult;
use KBM\GyGedcom\Tests\Unit\TestEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FileCheckerTest extends TestCase
{
    public function testDataWithoutField(): void
    {
        $result = $this->check(<<<'GED'
            0 @I1@ INDI
            1 NAME Anna /Selmer/
            2 NICK Anni
            1 NAME Anna /Eisen/
            1 BIRT
            2 DATE 1 JAN 1900
            2 PLAC Trier
            3 MAP
            4 LATI N49.75
            4 LONG E6.6
            1 EMIG
            2 DATE 1920
            2 PLAC New York
            2 AGE 20
            1 CHAN
            2 DATE 1 JAN 2020
            1 OBJE
            2 FILE a.jpg
            GED);

        self::assertSame(['people' => 1, 'families' => 0, 'furtherNames' => 1, 'events' => 1, 'places' => 2, 'sources' => 0, 'sourceDetails' => 0, 'notes' => 0, 'media' => 1], $result->counts);
        self::assertSame(
            [['INDI.EMIG.AGE', false, '20']],
            array_map(static fn (array $entry): array => [$entry['path'], $entry['isRepeated'], $entry['example']], $result->withoutField)
        );
        self::assertSame([], $result->messages);
        self::assertSame('1 JAN 1900, Trier', $result->people[0]['birth']);
    }

    /**
     * @param array<string, int> $expected
     */
    #[DataProvider('families')]
    public function testFamilies(string $records, array $expected): void
    {
        self::assertSame($expected, array_column($this->check($records)->messages, 'count', 'key'));
    }

    /**
     * @return iterable<string, array{string, array<string, int>}>
     */
    public static function families(): iterable
    {
        yield 'correct' => [
            "0 @1@ INDI\n1 SEX M\n1 FAMS @F@\n0 @2@ INDI\n1 SEX F\n1 FAMS @F@\n0 @3@ INDI\n1 FAMC @F@\n0 @F@ FAM\n1 HUSB @1@\n1 WIFE @2@\n1 CHIL @3@",
            [],
        ];
        yield 'missing record' => ["0 @1@ INDI\n1 FAMS @F@\n1 SOUR @S1@", ['missingRecord' => 2]];
        yield 'sources without references' => [
            "0 @1@ INDI\n1 BIRT\n2 SOUR @S1@\n0 @S1@ SOUR\n1 TITL Used\n0 @S2@ SOUR\n1 TITL Not used\n0 @S3@ SOUR\n1 TITL Only a text\n1 _USE text",
            ['unusedSource' => 1],
        ];
        yield 'links on one side only' => ["0 @1@ INDI\n0 @2@ INDI\n1 FAMC @F@\n0 @F@ FAM\n1 HUSB @1@", ['oneSidedLink' => 2]];
        yield 'foster child of a same-sex couple' => [
            "0 @1@ INDI\n1 SEX M\n1 FAMS @F@\n0 @2@ INDI\n1 SEX M\n1 FAMS @F@\n0 @3@ INDI\n1 FAMC @F@\n2 PEDI foster\n0 @F@ FAM\n1 HUSB @1@\n1 WIFE @2@\n1 CHIL @3@",
            ['sameSexParents' => 1, 'adoptedOrFoster' => 1],
        ];
        yield 'two pairs of parents' => [
            "0 @3@ INDI\n1 FAMC @F@\n1 FAMC @G@\n0 @F@ FAM\n1 CHIL @3@\n0 @G@ FAM\n1 CHIL @3@",
            ['severalParents' => 1],
        ];
        // Person 4 is a child of the loop, but not part of it.
        yield 'own ancestor' => [
            "0 @1@ INDI\n1 FAMS @F@\n1 FAMC @G@\n0 @2@ INDI\n1 FAMC @F@\n1 FAMS @G@\n0 @4@ INDI\n1 FAMC @G@\n"
            . "0 @F@ FAM\n1 HUSB @1@\n1 CHIL @2@\n0 @G@ FAM\n1 HUSB @2@\n1 CHIL @1@\n1 CHIL @4@",
            ['ancestorLoop' => 2],
        ];
        yield 'unknown record' => ["0 @1@ INDI\n0 @L1@ _LOC\n1 NAME Trier", ['unknownRecord' => 1]];
        yield 'dates' => ["0 @1@ INDI\n1 BIRT\n2 DATE unknown\n1 DEAT\n2 DATE @#DJULIAN@ 1 JAN 1700", ['unknownDate' => 1, 'julianDate' => 1]];
    }

    public function testImportable(): void
    {
        self::assertTrue($this->check('0 @1@ INDI')->isImportable());
        self::assertFalse($this->check('0 @1@ SOUR')->isImportable());
        self::assertFalse($this->check("0 @1@ INDI\n0 @F@ FAM\n1 HUSB @1@\n1 CHIL @1@")->isImportable());
    }

    private function check(string $records): CheckResult
    {
        return TestEnvironment::check(TestEnvironment::parseRecords($records));
    }
}
