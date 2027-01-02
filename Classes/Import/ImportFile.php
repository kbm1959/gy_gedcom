<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use KBM\GyGedcom\Gedcom\GedcomException;

/**
 * Uploaded file: either a GEDCOM file or a ZIP file with a GEDCOM file and its photos
 *
 * Nothing in the archive is trusted. Files are never unpacked under the name they have in the archive.
 */
final class ImportFile
{
    public const MAX_GEDCOM_SIZE = 10 * 1024 * 1024;
    private const MAX_FILE_SIZE = 200 * 1024 * 1024;
    /** Size of all unpacked files */
    private const MAX_TOTAL_SIZE = 4 * 1024 * 1024 * 1024;
    private const MAX_FILES = 50000;
    private const GEDCOM_NAME = 'gedcom.ged';
    /** Name of the second GEDCOM file, see {@see self::combine()} */
    private const LINKS_NAME = 'gy_gedcom-media-links.ged';

    private int $unpackedSize = 0;
    /** @var array<string, string> Results of getHash(), so they can be kept for the next request */
    public array $hashes = [];

    /**
     * @param array<string, int> $entries Number of the files in the archive by their path, in lower case
     * @param array<string, list<string>> $pathsByName The same paths by the name of the file without folder
     */
    private function __construct(
        public readonly string $gedcom,
        private readonly ?\ZipArchive $archive = null,
        private readonly array $entries = [],
        private readonly array $pathsByName = [],
        /** GEDCOM file that was in the ZIP file with the media files, see {@see MediaLinks} */
        public readonly string $mediaLinks = ''
    ) {
    }

    /**
     * Puts a GEDCOM file into a ZIP file with its photos, so there is only one file afterwards. If the ZIP file already has a
     * GEDCOM file, this one is only used to find out who is in the photos.
     *
     * @param string $path GEDCOM file, replaced by the combined file
     * @param string $mediaPath ZIP file, does not exist any more afterwards
     * @throws GedcomException
     */
    public static function combine(string $path, string $mediaPath): void
    {
        if (self::isZip($path)) {
            throw new GedcomException('error.twoArchives');
        }
        if (!self::isZip($mediaPath)) {
            throw new GedcomException('error.mediaNoZip');
        }
        if ((int)filesize($path) > self::MAX_GEDCOM_SIZE) {
            throw new GedcomException('error.size', (string)(self::MAX_GEDCOM_SIZE / 1024 / 1024));
        }
        $archive = self::openArchive($mediaPath, 0);
        $gedcomFiles = array_filter(
            array_map(static fn (int $index): string => self::normalize((string)$archive->getNameIndex($index)), range(0, $archive->numFiles - 1)),
            static fn (string $name): bool => self::isContent($name) && self::isGedcom($name)
        );
        if (count($gedcomFiles) > 1) {
            throw new GedcomException('error.mediaContent', (string)count($gedcomFiles));
        }
        $isComplete = true;
        foreach (array_keys($gedcomFiles) as $index) {
            $links = self::readGedcom($archive, $index);
            $isComplete = $archive->deleteIndex($index) && $archive->addFromString(self::LINKS_NAME, $links);
        }
        $isComplete = $isComplete && $archive->addFromString(self::GEDCOM_NAME, (string)file_get_contents($path));
        if (!$archive->close() || !$isComplete || !rename($mediaPath, $path)) {
            throw new GedcomException('error.zip');
        }
    }

    public static function isZip(string $path): bool
    {
        return (string)file_get_contents($path, false, null, 0, 4) === "PK\x03\x04";
    }

    /**
     * @throws GedcomException
     */
    public static function open(string $path): self
    {
        if (!self::isZip($path)) {
            if ((int)filesize($path) > self::MAX_GEDCOM_SIZE) {
                throw new GedcomException('error.size', (string)(self::MAX_GEDCOM_SIZE / 1024 / 1024));
            }

            return new self((string)file_get_contents($path));
        }
        $archive = self::openArchive($path, \ZipArchive::RDONLY);
        $links = '';
        $entries = $gedcomFiles = $pathsByName = [];
        for ($index = 0; $index < $archive->numFiles; $index++) {
            $name = self::normalize((string)$archive->getNameIndex($index));
            if (!self::isContent($name)) {
                continue;
            }
            if ($name === self::LINKS_NAME) {
                $links = self::readGedcom($archive, $index);
            } elseif (self::isGedcom($name)) {
                $gedcomFiles[] = $index;
            } elseif (!isset($entries[$name])) {
                $entries[$name] = $index;
                $pathsByName[self::getName($name)][] = $name;
            }
        }
        if (count($gedcomFiles) !== 1) {
            throw new GedcomException('error.zipContent', (string)count($gedcomFiles));
        }

        return new self(self::readGedcom($archive, $gedcomFiles[0]), $archive, $entries, $pathsByName, $links);
    }

    /**
     * @throws GedcomException
     */
    private static function openArchive(string $path, int $flags): \ZipArchive
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new GedcomException('error.noZip');
        }
        $archive = new \ZipArchive();
        if ($archive->open($path, $flags) !== true || $archive->numFiles < 1 || $archive->numFiles > self::MAX_FILES) {
            throw new GedcomException('error.zip');
        }

        return $archive;
    }

    /**
     * Folders and files added by macOS or Windows are no content.
     */
    private static function isContent(string $name): bool
    {
        return $name !== '' && !str_ends_with($name, '/') && preg_match('#(^|/)(__macosx/|\.|thumbs\.db$|desktop\.ini$)#', $name) !== 1;
    }

    private static function isGedcom(string $name): bool
    {
        return preg_match('/\.(ged|gedcom)$/', $name) === 1;
    }

    /**
     * @throws GedcomException
     */
    private static function readGedcom(\ZipArchive $archive, int $index): string
    {
        $stream = $archive->getStreamIndex($index);
        $gedcom = $stream === false ? false : stream_get_contents($stream, self::MAX_GEDCOM_SIZE + 1);
        if ($gedcom === false) {
            throw new GedcomException('error.zip');
        }
        if (strlen($gedcom) > self::MAX_GEDCOM_SIZE) {
            throw new GedcomException('error.size', (string)(self::MAX_GEDCOM_SIZE / 1024 / 1024));
        }

        return $gedcom;
    }

    public function isArchive(): bool
    {
        return $this->archive !== null;
    }

    /**
     * Finds a file by the path in the GEDCOM file. Other programs often write the complete path on their computer, for
     * example "C:\Fotos\anna.jpg". Then the file with the most matching folders is used, if there is only one.
     *
     * @return string|null Path in the archive for {@see self::extract()}
     */
    public function find(string $reference): ?string
    {
        $path = self::normalize($reference);
        foreach ([$path, self::normalize(rawurldecode($reference))] as $candidate) {
            if (isset($this->entries[$candidate])) {
                return $candidate;
            }
        }

        $matches = [];
        foreach ($this->pathsByName[self::getName($path)] ?? [] as $entry) {
            $matches[$entry] = $this->countCommonFolders($entry, $path);
        }
        if ($matches === []) {
            return null;
        }
        $best = array_keys($matches, max($matches), true);

        return count($best) === 1 ? (string)$best[0] : null;
    }

    /**
     * @return list<string>
     */
    public function getPaths(): array
    {
        return array_map(strval(...), array_keys($this->entries));
    }

    public function getSize(string $path): int
    {
        return $this->archive?->statIndex($this->entries[$path])['size'] ?? -1;
    }

    /**
     * Returns the SHA-1 value of the content, or an empty text if the file is damaged or too large.
     */
    public function getHash(string $path): string
    {
        if (isset($this->hashes[$path])) {
            return $this->hashes[$path];
        }
        $source = $this->getSize($path) > self::MAX_FILE_SIZE ? false : $this->archive?->getStreamIndex($this->entries[$path]) ?? false;
        if ($source === false) {
            return $this->hashes[$path] = '';
        }
        $context = hash_init('sha1');
        // The real content may be larger than announced.
        $size = hash_update_stream($context, $source, self::MAX_FILE_SIZE + 1);
        fclose($source);

        return $this->hashes[$path] = $size === $this->getSize($path) ? hash_final($context) : '';
    }

    /**
     * Unpacks a file. The announced size may be wrong, so the size is checked while writing.
     *
     * @param string $path Result of {@see self::find()}
     */
    public function extract(string $path, string $target): bool
    {
        $source = $this->archive?->getStreamIndex($this->entries[$path]) ?? false;
        if ($source === false) {
            return false;
        }
        $limit = min(self::MAX_FILE_SIZE, self::MAX_TOTAL_SIZE - $this->unpackedSize);
        $destination = fopen($target, 'xb');
        if ($destination === false) {
            throw new \RuntimeException('The temporary file could not be created.', 1798400008);
        }
        $size = stream_copy_to_stream($source, $destination, $limit + 1);
        $isComplete = feof($source) || fread($source, 1) === '';
        fclose($source);
        fclose($destination);
        $this->unpackedSize += (int)$size;

        return $size !== false && $size <= $limit && $isComplete && $size === $this->getSize($path);
    }

    /**
     * Upper and lower case, the kind of slashes and the way to store accents differ between operating systems.
     */
    private static function normalize(string $path): string
    {
        $path = str_replace('\\', '/', mb_scrub($path, 'UTF-8'));
        $path = preg_replace('#^file:/*|^(\./)+#i', '', trim($path)) ?? $path;

        return mb_strtolower(\Normalizer::normalize($path) ?: $path);
    }

    private static function getName(string $path): string
    {
        return substr((string)strrchr('/' . $path, '/'), 1);
    }

    private function countCommonFolders(string $pathOne, string $pathTwo): int
    {
        $partsOne = array_reverse(explode('/', $pathOne));
        $partsTwo = array_reverse(explode('/', $pathTwo));
        $count = 0;
        while (isset($partsOne[$count], $partsTwo[$count]) && $partsOne[$count] === $partsTwo[$count]) {
            $count++;
        }

        return $count;
    }
}
