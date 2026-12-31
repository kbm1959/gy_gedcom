<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tests\Unit\Import;

use KBM\GyGedcom\Gedcom\GedcomException;
use KBM\GyGedcom\Gedcom\Message;
use KBM\GyGedcom\Import\ImportFile;
use KBM\GyGedcom\Import\ImportPlan;
use KBM\GyGedcom\Import\PhotoMatcher;
use KBM\GyGedcom\Tests\Unit\TestEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhotoImportTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->paths, is_file(...)));
    }

    public function testOwnRecords(): void
    {
        $plan = $this->plan(<<<'GED'
            0 @I1@ INDI
            1 OBJE @O1@
            2 _USE media
            1 OBJE @O2@
            2 _TITLE Own
            2 _CAPTION
            2 _CROP {"default":{}}
            0 @I2@ INDI
            1 OBJE @O2@
            0 @O1@ OBJE
            1 FILE media/a.pdf
            0 @O2@ OBJE
            1 FILE media/b.jpg
            2 FORM jpg
            2 TITL Anna
            1 NOTE Hof
            2 CONT Trier
            1 _ALT Alt
            1 _TAKEN ABT DEC 1895
            GED);

        self::assertSame(
            [
                'I1' => [
                    ['media' => '@O1@0', 'field' => 'media', 'title' => null, 'description' => null, 'alternative' => null, 'crop' => ''],
                    ['media' => '@O2@0', 'field' => 'image', 'title' => 'Own', 'description' => '', 'alternative' => null, 'crop' => '{"default":{}}'],
                ],
                'I2' => [['media' => '@O2@0', 'field' => 'image', 'title' => null, 'description' => null, 'alternative' => null, 'crop' => '']],
            ],
            $plan->photos
        );
        self::assertSame(
            ['path' => 'media/b.jpg', 'entry' => '', 'line' => 17, 'title' => 'Anna', 'description' => "Hof\nTrier", 'alternative' => 'Alt', 'date' => 'ca. 12.1895'],
            $plan->media['@O2@0']
        );
        self::assertSame('', $plan->people['I1']->fields['comment'] ?? '');
    }

    public function testPhotosOfOtherPrograms(): void
    {
        $plan = $this->plan(<<<'GED'
            0 @I1@ INDI
            1 FAMS @F1@
            1 BIRT
            2 OBJE
            3 FILE C:\Fotos\a.jpg
            3 TITL Taufe
            1 OBJE
            2 FILE C:\Fotos\a.jpg
            2 TITL Taufe
            1 OBJE
            2 TITL ohne Datei
            1 OBJE @O9@
            0 @I2@ INDI
            1 FAMS @F1@
            0 @F1@ FAM
            1 HUSB @I1@
            1 WIFE @I2@
            1 MARR
            2 OBJE
            3 FILE wedding.jpg
            4 DATE 1 MAY 1920
            0 @S1@ SOUR
            1 TITL Kirchenbuch
            1 OBJE
            2 FILE page.jpg
            GED);

        self::assertSame(['C:\Fotos\a.jpg', 'wedding.jpg'], array_column($plan->media, 'path'));
        self::assertSame('01.05.1920', array_column($plan->media, 'date')[1]);
        self::assertSame(['I1' => 2, 'I2' => 1], array_map(count(...), $plan->photos));
        self::assertSame(['mediaWithoutFile', 'mediaWithoutFile', 'mediaOfSource'], array_map(static fn (Message $message): string => $message->key, $plan->messages));
    }

    #[DataProvider('references')]
    public function testFindsFilesOfOtherComputers(string $reference, ?string $expected): void
    {
        $file = ImportFile::open($this->createZip(['x/tree.GED' => '0 HEAD', 'media/Anna.jpg' => 'a', 'old/Anna.jpg' => 'b', 'media/Jörg.jpg' => 'c', '__MACOSX/media/._Anna.jpg' => '']));

        self::assertSame('0 HEAD', $file->gedcom);
        self::assertSame($expected, $file->find($reference));
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function references(): iterable
    {
        yield 'same path' => ['media/Anna.jpg', 'media/anna.jpg'];
        yield 'Windows' => ['C:\Users\x\OLD\anna.JPG', 'old/anna.jpg'];
        yield 'ambiguous' => ['/home/x/Anna.jpg', null];
        yield 'only name' => ['Jörg.jpg', 'media/jörg.jpg'];
        yield 'macOS' => ["media/Jo\u{0308}rg.jpg", 'media/jörg.jpg'];
        yield 'encoded address' => ['file:///media/J%C3%B6rg.jpg', 'media/jörg.jpg'];
        yield 'missing' => ['media/b.jpg', null];
        yield 'outside' => ['../../etc/passwd', null];
    }

    public function testMatching(): void
    {
        $photos = implode("\n", array_map(static fn (int $number): string => "1 OBJE\n2 FILE p" . $number . '.jpg', range(1, 26)));
        $plan = $this->plan("0 @I1@ INDI\n" . $photos . "\n1 OBJE\n2 FILE a.mp4\n1 OBJE\n2 FILE b.exe\n1 OBJE\n2 FILE lost.jpg");
        $files = array_fill_keys(array_map(static fn (int $number): string => 'p' . $number . '.jpg', range(1, 26)), 'x');
        $file = ImportFile::open($this->createZip(['t.ged' => '', 'a.mp4' => 'x', 'b.exe' => 'x', 'other.jpg' => 'x'] + $files));
        (new PhotoMatcher())->match($plan, $file, ['jpg'], ['jpg', 'mp4']);

        self::assertSame(['image' => 25, 'media' => 1], array_count_values(array_column($plan->photos['I1'], 'field')));
        self::assertSame(
            ['fileType' => 'b.exe', 'missingFile' => 'lost.jpg', 'unusedFile' => 'other.jpg', 'tooManyFiles' => 'p26.jpg'],
            array_column(array_map(static fn (Message $message): array => [$message->key, $message->detail], $plan->messages), 1, 0)
        );
    }

    public function testPosters(): void
    {
        $plan = $this->plan(<<<'GED'
            0 @I1@ INDI
            1 OBJE @O1@
            1 OBJE @O2@
            2 _USE media
            1 OBJE @O1@
            2 _USE poster
            1 OBJE @O3@
            2 _USE media
            1 OBJE @O4@
            2 _USE media
            1 OBJE @O5@
            2 _USE poster
            1 OBJE @O1@
            2 _USE poster
            0 @O1@ OBJE
            1 FILE a.jpg
            0 @O2@ OBJE
            1 FILE b.pdf
            0 @O3@ OBJE
            1 FILE c.pdf
            0 @O4@ OBJE
            1 FILE lost.pdf
            0 @O5@ OBJE
            1 FILE e.jpg
            GED);
        $describe = static fn (): array => array_map(static fn (array $photo): string => $photo['media'] . ' ' . $photo['field'] . ' ' . ($photo['posterOf'] ?? ''), $plan->photos['I1']);

        self::assertSame(['@O1@0 image ', '@O2@0 media ', '@O1@0 poster @O2@0', '@O3@0 media ', '@O4@0 media ', '@O5@0 poster @O4@0'], $describe());

        $file = ImportFile::open($this->createZip(['t.ged' => '', 'a.jpg' => 'x', 'b.pdf' => 'x', 'c.pdf' => 'x', 'e.jpg' => 'x']));
        (new PhotoMatcher())->match($plan, $file, ['jpg'], ['jpg', 'pdf']);

        // Without its media file, a poster becomes a photo.
        self::assertSame(['@O1@0 image ', '@O2@0 media ', '@O1@0 poster @O2@0', '@O3@0 media ', '@O5@0 image '], $describe());
    }

    public function testFileWithoutPhotos(): void
    {
        $plan = $this->plan("0 @I1@ INDI\n1 OBJE\n2 FILE a.jpg");
        $this->paths[] = $path = (string)tempnam(sys_get_temp_dir(), 'gy');
        file_put_contents($path, '0 HEAD');
        (new PhotoMatcher())->match($plan, ImportFile::open($path), ['jpg'], []);

        self::assertSame([], $plan->photos);
        self::assertSame('mediaNotInFile', $plan->messages[0]->key);
    }

    public function testExtract(): void
    {
        $file = ImportFile::open($this->createZip(['t.ged' => '', '../../evil.jpg' => 'y', 'a/photo.jpg' => str_repeat('x', 100000)]));
        $this->paths[] = $target = sys_get_temp_dir() . '/gy-' . bin2hex(random_bytes(8));

        self::assertNull($file->find('../../evil.jpg'));
        self::assertTrue($file->extract((string)$file->find('photo.jpg'), $target));
        self::assertSame(str_repeat('x', 100000), file_get_contents($target));
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('invalidFiles')]
    public function testInvalidFiles(array $files, string $error): void
    {
        $this->expectException(GedcomException::class);
        $this->expectExceptionMessage($error);
        ImportFile::open($this->createZip($files));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function invalidFiles(): iterable
    {
        yield 'no GEDCOM file' => [['a.jpg' => 'x'], 'error.zipContent'];
        yield 'two GEDCOM files' => [['a.ged' => 'x', 'b.ged' => 'x'], 'error.zipContent'];
        yield 'too large' => [['a.ged' => str_repeat('0', ImportFile::MAX_GEDCOM_SIZE + 1)], 'error.size'];
    }

    public function testDamagedZip(): void
    {
        $path = $this->createZip(['a.ged' => 'x']);
        file_put_contents($path, substr((string)file_get_contents($path), 0, 40));
        $this->expectExceptionMessage('error.zip');
        ImportFile::open($path);
    }

    private function plan(string $records): ImportPlan
    {
        return TestEnvironment::plan(TestEnvironment::parse("0 HEAD\n1 GEDC\n2 VERS 5.5.1\n1 CHAR UTF-8\n" . $records . "\n0 TRLR\n"));
    }

    /**
     * @param array<string, string> $files
     */
    private function createZip(array $files): string
    {
        $this->paths[] = $path = sys_get_temp_dir() . '/gy-' . bin2hex(random_bytes(8)) . '.zip';
        $archive = new \ZipArchive();
        $archive->open($path, \ZipArchive::CREATE);
        foreach ($files as $name => $content) {
            $archive->addFromString($name, $content);
        }
        $archive->close();

        return $path;
    }
}
