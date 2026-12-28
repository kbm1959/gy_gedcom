<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tests\Unit\Gedcom;

use KBM\GyGedcom\Gedcom\AnselDecoder;
use KBM\GyGedcom\Gedcom\GedcomDocument;
use KBM\GyGedcom\Gedcom\GedcomException;
use KBM\GyGedcom\Gedcom\GedcomParser;
use KBM\GyGedcom\Gedcom\Message;
use KBM\GyGedcom\Gedcom\TextDecoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GedcomParserTest extends TestCase
{
    private const NAME = 'Jürgen Müßig /Größe-Çelik/';

    #[DataProvider('encodings')]
    public function testEncoding(string $declared, string $name, string $expectedEncoding, bool $isReported): void
    {
        $document = $this->parse($this->build("0 @I1@ INDI\n1 NAME " . $name, $declared));

        self::assertSame(self::NAME, $document->getRecords('INDI')[0]->getValue('NAME'));
        self::assertSame($expectedEncoding, $document->encoding);
        self::assertSame($isReported ? ['wrongEncoding'] : [], $this->getKeys($document));
    }

    /**
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function encodings(): iterable
    {
        $windows = mb_convert_encoding(self::NAME, 'Windows-1252', 'UTF-8');
        yield 'UTF-8' => ['UTF-8', self::NAME, 'UTF-8', false];
        yield 'ANSI' => ['ANSI', $windows, 'Windows-1252', false];
        yield 'DOS' => ['IBMPC', (string)iconv('UTF-8', 'CP850', self::NAME), 'CP850', false];
        yield 'DOS with hyphen' => ['IBM-PC', (string)iconv('UTF-8', 'CP850', self::NAME), 'CP850', false];
        yield 'Macintosh' => ['MACINTOSH', (string)iconv('UTF-8', 'MACINTOSH', self::NAME), 'MACINTOSH', false];
        yield 'ANSEL' => ['ANSEL', "J\xE8urgen M\xE8u\xCFig /Gr\xE8o\xCFe-\xF0Celik/", 'ANSEL', false];
        yield 'ANSEL named, but UTF-8' => ['ANSEL', self::NAME, 'UTF-8', true];
        yield 'UTF-8 named, but ANSI' => ['UTF-8', $windows, 'Windows-1252', true];
        yield 'ASCII named, but ANSI' => ['ASCII', $windows, 'Windows-1252', true];
    }

    #[DataProvider('utf16')]
    public function testUtf16(string $encoding, string $mark): void
    {
        $document = $this->parse($mark . mb_convert_encoding($this->build("0 @I1@ INDI\n1 NAME " . self::NAME, 'UNICODE'), $encoding, 'UTF-8'));

        self::assertSame(self::NAME, $document->getRecords('INDI')[0]->getValue('NAME'));
        self::assertSame($encoding, $document->encoding);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function utf16(): iterable
    {
        yield 'little endian' => ['UTF-16LE', "\xFF\xFE"];
        yield 'little endian without mark' => ['UTF-16LE', ''];
        yield 'big endian' => ['UTF-16BE', "\xFE\xFF"];
        yield 'big endian without mark' => ['UTF-16BE', ''];
    }

    public function testSeveralAnselAccentsAndUnknownBytes(): void
    {
        self::assertSame("ế \u{FFFD}", (new AnselDecoder())->decode("\xE3\xE2e \xFF"));
    }

    #[DataProvider('lineEndings')]
    public function testLineEndings(string $lineEnding): void
    {
        $document = $this->parse(str_replace("\n", $lineEnding, $this->build("0 @I1@ INDI\n1 SEX F\n\n1 NAME A")));

        self::assertSame('F', $document->getRecords('INDI')[0]->getValue('SEX'));
        self::assertSame('A', $document->getRecords('INDI')[0]->getValue('NAME'));
        self::assertSame([], $document->messages);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function lineEndings(): iterable
    {
        yield 'Windows' => ["\r\n"];
        yield 'Unix' => ["\n"];
        yield 'old Macintosh' => ["\r"];
    }

    public function testContinuedLinesAndEscapes(): void
    {
        $note = $this->parse($this->build("0 @N1@ NOTE first li\n1 CONC ne  \n1 CONT  second a@\n1 CONC @b\n1 CONT\n1 CONT @@x@@ end"))->getRecords('NOTE')[0];

        self::assertSame("first line  \n second a@b\n\n@x@ end", $note->value);
        self::assertSame([], $note->children);
    }

    public function testPointersAndIndentation(): void
    {
        $person = $this->parse($this->build("0 @I1@ INDI\n  1 FAMS @F1@\n  1 NOTE @@F1@@\n  1 _MARK mine"))->getRecords('INDI')[0];

        self::assertSame('I1', $person->id);
        self::assertSame('F1', $person->first('FAMS')?->pointer);
        self::assertSame('', $person->first('NOTE')?->pointer);
        self::assertSame('@F1@', $person->getValue('NOTE'));
        self::assertSame('mine', $person->getValue('_MARK'));
    }

    public function testMistakesAreCorrectedAndReported(): void
    {
        $document = $this->parse($this->build(
            "0 @I1@ INDI\n1 NOTE one\ntwo\n12 Mai 1900\n3 DATE 1850\n3 PLAC Trier\n1 SEX M\n0 @I1@ INDI"
        ));
        $person = $document->getRecords('INDI')[0];

        self::assertSame("one\ntwo\n12 Mai 1900", $person->getValue('NOTE'));
        self::assertSame('1850', $person->getValue('NOTE', 'DATE'));
        self::assertSame('Trier', $person->getValue('NOTE', 'PLAC'));
        self::assertSame('M', $person->getValue('SEX'));
        self::assertSame($person, $document->find('I1', 'INDI'));
        self::assertSame(['invalidLine', 'invalidLine', 'levelSkipped', 'duplicateId'], $this->getKeys($document));
        self::assertSame(8, $document->messages[0]->line);
    }

    public function testEndOfFile(): void
    {
        self::assertSame(['noTrailer'], $this->getKeys($this->parse("0 HEAD\n1 GEDC\n2 VERS 5.5.1\n")));
        self::assertSame(['afterTrailer'], $this->getKeys($this->parse($this->build('0 @I1@ INDI') . "\n0 @I2@ INDI")));
    }

    #[DataProvider('refused')]
    public function testRefusedFiles(string $content, string $expected): void
    {
        $this->expectException(GedcomException::class);
        $this->expectExceptionMessage($expected);
        $this->parse($content);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refused(): iterable
    {
        yield 'empty' => ['', 'error.noGedcom'];
        yield 'text' => ["Hello\n0 HEAD", 'error.noGedcom'];
        yield 'binary' => ["\x89PNG\r\n\x1A\n\0\0\0", 'error.noGedcom'];
        yield 'ZIP' => ["PK\x03\x04abc", 'error.zip'];
        yield 'version 7' => ["0 HEAD\n1 GEDC\n2 VERS 7.0.11\n0 TRLR", 'error.version'];
    }

    private function parse(string $content): GedcomDocument
    {
        return (new GedcomParser(new TextDecoder(new AnselDecoder())))->parse($content);
    }

    private function build(string $records, string $encoding = 'UTF-8'): string
    {
        return "0 HEAD\n1 GEDC\n2 VERS 5.5.1\n2 FORM LINEAGE-LINKED\n1 CHAR " . $encoding . "\n" . $records . "\n0 TRLR";
    }

    /**
     * @return list<string>
     */
    private function getKeys(GedcomDocument $document): array
    {
        return array_map(static fn (Message $message): string => $message->key, $document->messages);
    }
}
