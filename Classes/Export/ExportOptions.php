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
     * @param array<string, list<int>> $skipped Orphaned records the file shall not contain, see OrphanFinder, by table
     */
    public function __construct(
        public readonly GedcomVersion $version = GedcomVersion::V551,
        public readonly LivingPeople $livingPeople = LivingPeople::NamesOnly,
        public readonly int $livingAge = self::DEFAULT_LIVING_AGE,
        public readonly bool $withContacts = false,
        public readonly string $submitter = '',
        public readonly bool $withPhotos = false,
        public readonly string $treeKey = '',
        public readonly array $skipped = []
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
            $treeKey,
            self::readSkipped($data)
        );
    }

    /**
     * Browsers do not send the boxes that are not checked. Therefore, the form also contains a list of all records it shows.
     * Records it did not show are exported.
     *
     * @param array<string, mixed> $data
     * @return array<string, list<int>>
     */
    private static function readSkipped(array $data): array
    {
        $shown = is_array($data['orphans'] ?? null) ? $data['orphans'] : [];
        $checked = is_array($data['exported'] ?? null) ? $data['exported'] : [];
        $skipped = [];
        foreach (OrphanFinder::TABLES as $table) {
            $uids = array_map(intval(...), explode(',', is_string($shown[$table] ?? null) ? $shown[$table] : ''));
            $exported = array_map(intval(...), array_filter(is_array($checked[$table] ?? null) ? $checked[$table] : [], is_string(...)));
            $skipped[$table] = array_values(array_diff(array_filter($uids), $exported));
        }

        return array_filter($skipped);
    }
}
