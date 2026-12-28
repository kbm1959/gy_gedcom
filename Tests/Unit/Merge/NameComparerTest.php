<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tests\Unit\Merge;

use KBM\GyGedcom\Merge\NameComparer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NameComparerTest extends TestCase
{
    #[DataProvider('surnames')]
    public function testSurnames(string $one, string $two, bool $expected): void
    {
        $comparer = new NameComparer();

        self::assertSame($expected, $comparer->compareSurnames([$comparer->normalizeSurname($one)], [$comparer->normalizeSurname($two)]) >= NameComparer::SAME);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function surnames(): iterable
    {
        yield 'umlaut' => ['Schön', 'Schoen', true];
        yield 'umlaut without dots' => ['Müller', 'Muller', true];
        yield 'sharp s' => ['Weiß', 'Weiss', true];
        yield 'sound' => ['Meyer', 'Maier', true];
        yield 'doubled letter' => ['Schmidt', 'Schmitt', true];
        yield 'first letter' => ['Kramer', 'Cramer', true];
        yield 'particle' => ['von Selmer', 'Selmer', true];
        yield 'double name' => ['Bennett-Workman', 'Bennett', true];
        yield 'same consonants' => ['Meier', 'Mohr', false];
        yield 'similar' => ['Eisen', 'Leisen', false];
        yield 'different' => ['Selmer', 'Müller', false];
    }

    #[DataProvider('givenNames')]
    public function testGivenNames(string $one, string $two, ?bool $expected): void
    {
        $comparer = new NameComparer();
        $similarity = $comparer->compareGivenNames($comparer->splitGivenName($one), $comparer->splitGivenName($two));

        self::assertSame($expected, $similarity === null ? null : $similarity >= NameComparer::SAME);
    }

    /**
     * @return iterable<string, array{string, string, bool|null}>
     */
    public static function givenNames(): iterable
    {
        yield 'hyphen' => ['Karl-Heinz', 'Karlheinz', true];
        yield 'variant' => ['Hans', 'Johannes', true];
        yield 'other language' => ['Wilhelm', 'William', true];
        yield 'nickname in quotes' => ['John Fitzgerald "Jack"', 'John Fitzgerald', true];
        yield 'one of two' => ['Johann Peter', 'Peter', true];
        yield 'order' => ['Anna Maria', 'Maria Anna', true];
        yield 'written together' => ['Rose Marie', 'Rosemary', true];
        yield 'brothers' => ['Johann Peter', 'Johann Nikolaus', false];
        yield 'different' => ['Peter', 'Paul', false];
        yield 'initial is not enough' => ['J.', 'Johann', false];
        yield 'unknown' => ['N.N.', 'Johann', null];
        yield 'unknown in words' => ['[unkown]', 'Johann', null];
    }
}
