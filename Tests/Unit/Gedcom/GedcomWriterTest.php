<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tests\Unit\Gedcom;

use KBM\GyGedcom\Gedcom\AnselDecoder;
use KBM\GyGedcom\Gedcom\DateFormatter;
use KBM\GyGedcom\Gedcom\DateParser;
use KBM\GyGedcom\Gedcom\DatePrecision;
use KBM\GyGedcom\Gedcom\GedcomDate;
use KBM\GyGedcom\Gedcom\GedcomNode;
use KBM\GyGedcom\Gedcom\GedcomParser;
use KBM\GyGedcom\Gedcom\GedcomVersion;
use KBM\GyGedcom\Gedcom\GedcomWriter;
use KBM\GyGedcom\Gedcom\TextDecoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GedcomWriterTest extends TestCase
{
    #[DataProvider('texts')]
    public function testTextsSurviveWritingAndReading(string $text): void
    {
        $header = new GedcomNode('HEAD');
        $header->add('CHAR', 'UTF-8');
        $note = new GedcomNode('NOTE', $text, 'N1');
        $content = (new GedcomWriter())->write([$header, $note], GedcomVersion::V551);

        foreach (explode("\r\n", $content) as $line) {
            self::assertLessThanOrEqual(253, mb_strlen($line));
            self::assertSame(rtrim($line), $line);
        }
        $document = (new GedcomParser(new TextDecoder(new AnselDecoder())))->parse($content);
        self::assertSame($text, $document->getRecords('NOTE')[0]->value);
        self::assertSame([], $document->messages);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function texts(): iterable
    {
        yield 'short' => ['Jürgen'];
        yield 'line breaks' => ["one\n\ntwo\n three"];
        yield 'at signs' => ['a@b.de @I1@ @@'];
        yield 'long with spaces' => [str_repeat('Größe und ', 90) . 'Ende'];
        yield 'long at signs' => [str_repeat('x', 199) . '@@@' . str_repeat('y', 300)];
        yield 'long without spaces' => [str_repeat('ß', 1000)];
        yield 'looks like a line' => ["Text\n0 TRLR\n1 NAME x"];
    }

    public function testControlCharactersAndWindowsLineBreaks(): void
    {
        $content = (new GedcomWriter())->write([new GedcomNode('NOTE', "a\tb\r\nc\0d \r\n")], GedcomVersion::V555);

        self::assertSame("\u{FEFF}0 NOTE a b\r\n1 CONT cd\r\n0 TRLR\r\n", $content);
    }

    /**
     * @param array{DatePrecision, int, int, int, int, int, int} $date
     */
    #[DataProvider('dates')]
    public function testDates(array $date, string $expected, bool $isReadable = true): void
    {
        $date = new GedcomDate(...$date);
        $text = (new DateFormatter())->format($date);

        self::assertSame($expected, $text);
        if ($isReadable) {
            self::assertEquals($date, (new DateParser())->parse($text));
        }
    }

    /**
     * @return iterable<string, array{0:array{DatePrecision, int, int, int, int, int, int}, 1:string, 2?:bool}>
     */
    public static function dates(): iterable
    {
        yield 'exactly' => [[DatePrecision::Exactly, 3, 5, 1850, 0, 0, 0], '3 MAY 1850'];
        yield 'month' => [[DatePrecision::Before, 0, 5, 1850, 0, 0, 0], 'BEF MAY 1850'];
        yield 'after' => [[DatePrecision::After, 0, 0, 1850, 0, 0, 0], 'AFT 1850'];
        yield 'about' => [[DatePrecision::About, 0, 0, 1850, 0, 0, 0], 'ABT 1850'];
        yield 'calculated' => [[DatePrecision::Calculated, 0, 0, 1850, 0, 0, 0], 'CAL 1850'];
        yield 'estimated' => [[DatePrecision::Estimated, 0, 0, 1850, 0, 0, 0], 'EST 1850'];
        yield 'between' => [[DatePrecision::Between, 0, 0, 1850, 1, 2, 1855], 'BET 1850 AND 1 FEB 1855'];
        yield 'timespan' => [[DatePrecision::Timespan, 0, 0, 1850, 0, 0, 1855], 'FROM 1850 TO 1855'];
        yield 'between without second date' => [[DatePrecision::Between, 0, 0, 1877, 0, 0, 0], 'ABT 1877', false];
        yield 'day without month' => [[DatePrecision::Exactly, 3, 0, 1850, 0, 0, 0], '1850', false];
        yield 'impossible day' => [[DatePrecision::Exactly, 31, 2, 1850, 0, 0, 0], 'FEB 1850', false];
        yield 'without year' => [[DatePrecision::Exactly, 3, 5, 0, 0, 0, 0], '(3 MAY)', false];
        yield 'nothing' => [[DatePrecision::About, 0, 0, 0, 0, 0, 0], '', false];
    }
}
