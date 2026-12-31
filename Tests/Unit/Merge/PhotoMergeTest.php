<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tests\Unit\Merge;

use KBM\GyGedcom\Import\ImportFile;
use KBM\GyGedcom\Import\PhotoMatcher;
use KBM\GyGedcom\Import\RecordDraft;
use KBM\GyGedcom\Merge\EventMatcher;
use KBM\GyGedcom\Merge\MatchResult;
use KBM\GyGedcom\Merge\MergePlanner;
use KBM\GyGedcom\Merge\NameComparer;
use KBM\GyGedcom\Merge\PersonDescriber;
use KBM\GyGedcom\Merge\PersonMatch;
use KBM\GyGedcom\Merge\PhotoFinder;
use KBM\GyGedcom\Merge\RecordComparer;
use KBM\GyGedcom\Gedcom\DateFormatter;
use KBM\GyGedcom\Tests\Unit\TestEnvironment;
use KBM\GyGedcom\Tree\FamilyTree;
use PHPUnit\Framework\TestCase;

final class PhotoMergeTest extends TestCase
{
    private string $path = '';

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function testPhotosAreComparedByContent(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'gy');
        $records = "0 HEAD\n1 GEDC\n2 VERS 5.5.1\n0 @A@ INDI\n1 NAME Anna /Eisen/\n1 OBJE\n2 FILE same.jpg\n1 OBJE\n2 FILE other.jpg\n1 OBJE\n2 FILE new.jpg\n2 TITL Hof\n"
            . "0 @B@ INDI\n1 NAME Karl /Eisen/\n1 OBJE\n2 FILE same.jpg\n0 TRLR";
        $zip = new \ZipArchive();
        $zip->open($this->path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach (['a.ged' => $records, 'same.jpg' => 'content 1', 'other.jpg' => 'content 2', 'new.jpg' => 'content 3'] as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $file = ImportFile::open($this->path);
        $plan = TestEnvironment::plan(TestEnvironment::parse($file->gedcom));
        (new PhotoMatcher())->match($plan, $file, ['jpg'], ['pdf']);

        // The person has photo 1 under another name. Photo 2 belongs to somebody else, and photo 3 has only the same size.
        $treeFile = static fn (string $content): array => ['name' => 'x.jpg', 'extension' => 'jpg', 'size' => 9, 'sha1' => sha1($content), 'isAvailable' => true, 'title' => '', 'description' => '', 'alternative' => '', 'date' => ''];
        $photo = static fn (int $file): array => ['file' => $file, 'field' => 'image', 'title' => null, 'description' => null, 'alternative' => null, 'crop' => ''];
        $person = $this->person();
        $getTree = static fn (int $photos): FamilyTree => new FamilyTree(
            [1 => ['uid' => 1] + $person],
            photos: [1 => array_fill(0, $photos, $photo(5)), 2 => [$photo(6)]],
            files: [5 => $treeFile('content 1'), 6 => $treeFile('content 2'), 7 => $treeFile('content 9')]
        );

        $files = (new PhotoFinder())->find($plan, $file, $getTree(1));
        self::assertSame([5, 6], array_values($files));
        self::assertCount(3, $file->hashes);

        $matches = new MatchResult(['A' => new PersonMatch('A', 1, 20.0, [], [])], [], ['B'], []);
        $compare = static fn (FamilyTree $tree) => (new RecordComparer(new NameComparer(), new PersonDescriber(new DateFormatter()), new EventMatcher(new NameComparer(), new PersonDescriber(new DateFormatter()))))->compare($plan, $tree, $matches, $files);
        $getPhotos = static fn (array $changes): array => array_values(array_filter($changes, static fn ($change): bool => $change->photo !== null));
        $comparison = $compare($getTree(1));
        $changes = $getPhotos($comparison->changes['A']);
        self::assertSame(['other.jpg', 'Hof (new.jpg)'], array_column($changes, 'fileValue'));

        $changes[0]->isTaken = false;
        $mergePlan = (new MergePlanner())->build($plan, $getTree(1), $matches, $comparison, $files);
        self::assertSame(2, $mergePlan->getCounts()['photos']);
        self::assertSame(['A', 'B'], array_keys(array_intersect_key(['A' => 1, 'B' => 1], $mergePlan->additions->photos)));
        self::assertTrue($mergePlan->hasNewFiles());
        self::assertSame([5], array_values($mergePlan->files));
        self::assertInstanceOf(RecordDraft::class, $mergePlan->additions->people['B']);

        // 24 photos leave space for one more.
        $comparison = $compare($getTree(24));
        self::assertCount(1, $getPhotos($comparison->changes['A']));
        self::assertSame('tooManyFiles', $comparison->messages[0]->key);
    }

    public function testPosters(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'gy');
        $getLinks = static fn (string $media, string $poster): string => "1 OBJE\n2 FILE " . $media . "\n2 _USE media\n1 OBJE\n2 FILE " . $poster . "\n2 _USE poster\n";
        $zip = new \ZipArchive();
        $zip->open($this->path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $files = ['known.pdf' => 'content 1', 'photo.jpg' => 'content 2', 'full.pdf' => 'content 3', 'b.jpg' => 'content 4', 'new.pdf' => 'content 5', 'c.jpg' => 'content 6'];
        $records = "0 HEAD\n1 GEDC\n2 VERS 5.5.1\n0 @A@ INDI\n1 NAME Anna /Eisen/\n" . $getLinks('known.pdf', 'photo.jpg') . $getLinks('full.pdf', 'b.jpg') . $getLinks('new.pdf', 'c.jpg') . '0 TRLR';
        foreach (['a.ged' => $records] + $files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $file = ImportFile::open($this->path);
        $plan = TestEnvironment::plan(TestEnvironment::parse($file->gedcom));
        (new PhotoMatcher())->match($plan, $file, ['jpg'], ['pdf']);

        // The tree has the first file without poster and the second one with another poster.
        $treeFile = static fn (string $content): array => ['name' => 'x', 'extension' => '', 'size' => 9, 'sha1' => sha1($content), 'isAvailable' => true, 'title' => '', 'description' => '', 'alternative' => '', 'date' => ''];
        $photo = static fn (int $uid, int $file, string $field): array => ['uid' => $uid, 'file' => $file, 'field' => $field, 'title' => null, 'description' => null, 'alternative' => null, 'crop' => ''];
        $tree = new FamilyTree(
            [1 => ['uid' => 1] + $this->person()],
            photos: [1 => [$photo(50, 2, 'image'), $photo(51, 1, 'media'), $photo(52, 3, 'media'), ['posterOf' => 52] + $photo(53, 9, 'poster')]],
            files: [1 => $treeFile('content 1'), 2 => $treeFile('content 2'), 3 => $treeFile('content 3'), 9 => $treeFile('content 9')]
        );
        $known = (new PhotoFinder())->find($plan, $file, $tree);
        $matches = new MatchResult(['A' => new PersonMatch('A', 1, 20.0, [], [])], [], [], []);
        $describer = new PersonDescriber(new DateFormatter());
        $comparison = (new RecordComparer(new NameComparer(), $describer, new EventMatcher(new NameComparer(), $describer)))->compare($plan, $tree, $matches, $known);
        $changes = array_values(array_filter($comparison->changes['A'], static fn ($change): bool => $change->photo !== null));

        self::assertSame(
            ['poster photo.jpg known.pdf 51', 'photo new.pdf  ', 'poster c.jpg new.pdf 0'],
            array_map(static fn ($change): string => implode(' ', [$change->field, $change->fileValue, $change->detail, $change->photo['owner'] ?? '']), $changes)
        );
        $getFields = static fn (): array => array_column((new MergePlanner())->build($plan, $tree, $matches, $comparison, $known)->additions->photos['A'] ?? [], 'field');
        self::assertSame(['poster', 'media', 'poster'], $getFields());
        $changes[1]->isTaken = false;
        self::assertSame(['poster'], $getFields());
        $changes[0]->isTaken = false;
        self::assertSame([], $getFields());
    }

    /**
     * @return array<string, string>
     */
    private function person(): array
    {
        $person = array_fill_keys(['title', 'nickname', 'gender', 'birth_name', 'city', 'profession', 'denomination', 'death_reason', 'address', 'address_in_use', 'address_zip', 'address_latitude', 'address_longitude', 'phone', 'mobile', 'email', 'education', 'source_general', 'comment', 'father', 'mother'], '');
        foreach (['birth', 'baptism', 'death', 'burial'] as $event) {
            $person += [$event . '_location' => '', $event . '_source' => ''];
        }

        return $person;
    }
}
