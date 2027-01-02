<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tests\Unit\Import;

use KBM\GyGedcom\Gedcom\AnselDecoder;
use KBM\GyGedcom\Gedcom\GedcomDocument;
use KBM\GyGedcom\Gedcom\GedcomException;
use KBM\GyGedcom\Gedcom\GedcomParser;
use KBM\GyGedcom\Gedcom\Message;
use KBM\GyGedcom\Gedcom\TextDecoder;
use KBM\GyGedcom\Import\ImportFile;
use KBM\GyGedcom\Import\MediaLinks;
use KBM\GyGedcom\Import\PhotoMatcher;
use KBM\GyGedcom\Tests\Unit\TestEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Data and photos in two files
 */
final class MediaFileTest extends TestCase
{
    private const DATA = <<<'GED'
        0 @I1@ INDI
        1 NAME Anna /Muster/
        1 BIRT
        2 DATE 3 MAY 1850
        1 FAMS @F1@
        0 @I2@ INDI
        1 NAME Karl //
        1 FAMS @F1@
        0 @I3@ INDI
        1 NAME Eva /Selmer/
        1 BIRT
        2 DATE 1 JAN 1900
        0 @F1@ FAM
        1 HUSB @I2@
        1 WIFE @I1@
        1 MARR
        GED;

    private const LINKS = <<<'GED'
        0 @I1@ INDI
        1 NAME Anna /Muster/
        1 OBJE @M1@
        1 OBJE @M2@
        2 TITL Own title
        2 _MULTIMEDIA_USES _PRIMARY_IMAGE
        0 @I2@ INDI
        1 NAME Karl
        1 OBJE @M2@
        0 @I7@ INDI
        1 NAME Eva /Selmer/
        1 BIRT
        2 DATE 1 JAN 1900
        2 OBJE @M1@
        0 @I3@ INDI
        1 NAME Paul /Eisen/
        1 OBJE @M1@
        0 @F1@ FAM
        1 HUSB @I2@
        1 WIFE @I1@
        1 MARR
        2 OBJE @M3@
        0 @M1@ OBJE
        1 FILE media/a%20b.jpg
        2 FORM image/jpeg
        0 @M2@ OBJE
        1 FILE media/b.jpg
        2 FORM image/jpeg
        2 TITL Garden
        1 NOTE @N1@
        0 @M3@ OBJE
        1 FILE media/c.jpg
        0 @N1@ SNOTE In summer
        GED;

    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->paths, is_file(...)));
    }

    public function testLinksOfSecondFile(): void
    {
        $file = $this->combine(self::DATA, ['gedcom.ged' => $this->gedcom(self::LINKS, '7.0'), 'media/a b.jpg' => 'x', 'media/b.jpg' => 'y', 'media/c.jpg' => 'z']);
        ['document' => $document, 'messages' => $messages] = $this->add($file);
        $plan = TestEnvironment::plan($document);
        (new PhotoMatcher())->match($plan, $file, ['jpg'], []);

        self::assertSame(
            ['I1' => ['media:M2', 'media:M1', 'media:M3'], 'I2' => ['media:M2', 'media:M3'], 'I3' => ['media:M1']],
            array_map(static fn (array $photos): array => array_map(static fn (array $photo): string => substr($photo['media'], 1, 8), $photos), $plan->photos)
        );
        self::assertSame(['Own title', null], [$plan->photos['I1'][0]['title'], $plan->photos['I2'][0]['title']]);
        self::assertSame(['Garden', 'In summer', 'media/b.jpg'], [$plan->media['@media:M2@0']['title'], $plan->media['@media:M2@0']['description'], $plan->media['@media:M2@0']['entry']]);
        self::assertSame('media/a b.jpg', $plan->media['@media:M1@0']['entry']);
        // The person with the identifier of somebody else gets no photo of this person.
        self::assertSame(['mediaOwner Paul Eisen'], array_map(static fn (Message $message): string => $message->key . ' ' . $message->detail, $messages));
        self::assertSame([], $plan->messages);
        self::assertSame('5.5.1', $document->getVersion());
    }

    public function testOwnLinksAreKept(): void
    {
        $file = $this->combine(self::DATA . "\n1 OBJE\n2 FILE b.jpg", ['x.ged' => $this->gedcom(self::LINKS, '7.0'), 'media/b.jpg' => 'y']);
        $plan = TestEnvironment::plan($this->add($file)['document']);

        self::assertSame(['b.jpg'], array_column($plan->media, 'path'));
    }

    public function testArchiveWithoutGedcomFile(): void
    {
        $file = $this->combine(self::DATA, ['b.jpg' => 'y']);

        self::assertSame('', $file->mediaLinks);
        self::assertSame($this->gedcom(self::DATA, '5.5.1'), $file->gedcom);
        self::assertSame(['b.jpg'], $file->getPaths());
    }

    /**
     * @param array<string, string>|string $media
     */
    #[DataProvider('invalidFiles')]
    public function testInvalidFiles(string $gedcom, array|string $media, string $error): void
    {
        $this->expectException(GedcomException::class);
        $this->expectExceptionMessage($error);
        ImportFile::combine($this->createFile($gedcom), $this->createFile($media));
    }

    /**
     * @return iterable<string, array{string, array<string, string>|string, string}>
     */
    public static function invalidFiles(): iterable
    {
        yield 'first file is a ZIP file' => ["PK\x03\x04", ['a.jpg' => 'x'], 'error.twoArchives'];
        yield 'second file is no ZIP file' => ['0 HEAD', '0 HEAD', 'error.mediaNoZip'];
        yield 'damaged ZIP file' => ['0 HEAD', "PK\x03\x04", 'error.zip'];
        yield 'several GEDCOM files' => ['0 HEAD', ['a.ged' => 'x', 'b.ged' => 'x'], 'error.mediaContent'];
        yield 'too large' => ['0 HEAD', ['a.ged' => str_repeat('0', ImportFile::MAX_GEDCOM_SIZE + 1)], 'error.size'];
    }

    public function testVersion7IsNoDataFile(): void
    {
        $this->expectExceptionMessage('error.version');
        TestEnvironment::parse($this->gedcom(self::LINKS, '7.0'));
    }

    /**
     * @return array{document:GedcomDocument, messages:list<Message>}
     */
    private function add(ImportFile $file): array
    {
        $parser = new GedcomParser(new TextDecoder(new AnselDecoder()));

        return (new MediaLinks())->add($parser->parse($file->gedcom), $parser->parse($file->mediaLinks, true));
    }

    /**
     * @param array<string, string> $files
     */
    private function combine(string $records, array $files): ImportFile
    {
        $path = $this->createFile($this->gedcom($records, '5.5.1'));
        ImportFile::combine($path, $this->createFile($files));

        return ImportFile::open($path);
    }

    private function gedcom(string $records, string $version): string
    {
        return "0 HEAD\n1 GEDC\n2 VERS " . $version . "\n1 CHAR UTF-8\n" . $records . "\n0 TRLR\n";
    }

    /**
     * @param array<string, string>|string $content Text, or the files of a ZIP file
     */
    private function createFile(array|string $content): string
    {
        $this->paths[] = $path = sys_get_temp_dir() . '/gy-' . bin2hex(random_bytes(8));
        if (is_string($content)) {
            file_put_contents($path, $content);

            return $path;
        }
        $archive = new \ZipArchive();
        $archive->open($path, \ZipArchive::CREATE);
        foreach ($content as $name => $text) {
            $archive->addFromString($name, $text);
        }
        $archive->close();

        return $path;
    }
}
