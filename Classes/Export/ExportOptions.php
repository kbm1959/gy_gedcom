<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Export;

use KBM\GyGedcom\Gedcom\GedcomVersion;

/**
 * Choices of the user for an export
 */
final class ExportOptions
{
    /** Default of the setting "aliveMaxAge" of genealogy */
    public const DEFAULT_LIVING_AGE = 100;

    /**
     * @param int $livingAge People without any sign of their death are living if they were born at most this number of years ago
     * @param bool $withContacts Phone numbers, email addresses and the addresses of living people
     * @param bool $withPhotos Photos and other files, which are packed into a ZIP file together with the GEDCOM file
     * @param string $treeKey See TreeKey, empty to write no reference numbers
     */
    public function __construct(
        public readonly GedcomVersion $version = GedcomVersion::V551,
        public readonly LivingPeople $livingPeople = LivingPeople::NamesOnly,
        public readonly int $livingAge = self::DEFAULT_LIVING_AGE,
        public readonly bool $withContacts = false,
        public readonly string $submitter = '',
        public readonly bool $withPhotos = false,
        public readonly string $treeKey = ''
    ) {
    }

    /**
     * Reads a submitted form. Anything unexpected becomes the value that protects living people.
     *
     * @param array<string, mixed> $data
     * @param int $defaultLivingAge Maximum age configured for the family tree
     */
    public static function fromForm(array $data, int $defaultLivingAge = self::DEFAULT_LIVING_AGE, string $treeKey = ''): self
    {
        $text = static fn (string $key): string => is_string($data[$key] ?? null) ? trim($data[$key]) : '';
        $livingAge = (int)$text('livingAge');

        return new self(
            GedcomVersion::tryFrom($text('version')) ?? GedcomVersion::V551,
            LivingPeople::tryFrom($text('livingPeople')) ?? LivingPeople::NamesOnly,
            $livingAge > 0 ? min($livingAge, 200) : $defaultLivingAge,
            $text('withContacts') === '1',
            mb_substr($text('submitter'), 0, 60),
            $text('withPhotos') === '1',
            $treeKey
        );
    }
}
