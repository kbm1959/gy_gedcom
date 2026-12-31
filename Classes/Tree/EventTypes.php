<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tree;

use KBM\Genealogy\Service\EventTypeService;

/**
 * Types of the events of a family tree with their tags in GEDCOM files
 *
 * @phpstan-import-type EventType from EventTypeService
 */
final class EventTypes
{
    public const PERSON = EventTypeService::PERSON;
    public const COUPLE = EventTypeService::COUPLE;
    public const OTHER = EventTypeService::OTHER;

    /** Tag for all events without a tag of their own */
    public const GENERAL_TAG = 'EVEN';

    /** Tags with another meaning in this place. If a type has one of them, its events are written as general events. */
    private const RESERVED = [
        self::PERSON => [
            'NAME', 'SEX', 'BIRT', 'CHR', 'BAPM', 'DEAT', 'BURI', 'RELI', 'TITL', 'FAMC', 'FAMS', 'ASSO', 'ALIA', 'ADDR', 'PHON', 'EMAIL', 'FAX', 'WWW', '_INUSE',
            ...self::RESERVED_EVERYWHERE,
        ],
        self::COUPLE => ['HUSB', 'WIFE', 'CHIL', 'MARR', 'DIV', '_STAT', '_MSTAT', ...self::RESERVED_EVERYWHERE],
    ];
    private const RESERVED_EVERYWHERE = [
        'EVEN', 'FACT', 'SOUR', 'NOTE', 'OBJE', 'REFN', 'RIN', 'RFN', 'AFN', 'CHAN', 'RESN', 'SUBM', 'SUBN', 'ANCI', 'DESI', 'CONC', 'CONT', '_UID', '_CREA', '_CREAT', '_NSTY',
    ];

    /**
     * @param array<string, array<string, EventType>> $types By PERSON or COUPLE and the key of the type
     * @param array<string, list<string>> $tagLabels Meaning of the tags for events without a type, in all languages
     */
    public function __construct(private readonly array $types = [], private readonly array $tagLabels = [])
    {
    }

    public function has(string $kind, string $type): bool
    {
        return isset($this->types[$kind][$type]);
    }

    /**
     * Returns the label of a type, or its key if the type does not exist any more.
     */
    public function getLabel(string $kind, string $type): string
    {
        return $this->types[$kind][$type]['label'] ?? $type;
    }

    /**
     * Returns the text for a type without a tag in a GEDCOM file. It is always English.
     */
    public function getValue(string $kind, string $type): string
    {
        return $this->types[$kind][$type]['labels']['en'] ?? $this->getLabel($kind, $type);
    }

    public function getTag(string $kind, string $type): string
    {
        $tag = $this->types[$kind][$type]['gedcom'] ?? '';

        return self::isUsable($kind, $tag) ? $tag : self::GENERAL_TAG;
    }

    /**
     * Returns the type with this tag. Types that can still be selected take precedence.
     */
    public function findByTag(string $kind, string $tag): ?string
    {
        $found = null;
        foreach (self::isUsable($kind, $tag) ? $this->types[$kind] ?? [] : [] as $key => $type) {
            if ($type['gedcom'] === $tag) {
                if (!$type['isDisabled']) {
                    return (string)$key;
                }
                $found ??= (string)$key;
            }
        }

        return $found;
    }

    /**
     * Returns the type with this label in any language, or with this key. "Military Service" also finds the key "military_service".
     */
    public function findByName(string $kind, string $name): ?string
    {
        $name = $this->normalize($name);
        foreach ($name === '' ? [] : $this->types[$kind] ?? [] as $key => $type) {
            if (in_array($name, array_map($this->normalize(...), [$type['label'], ...array_values($type['labels'] ?? []), (string)$key]), true)) {
                return (string)$key;
            }
        }

        return null;
    }

    /**
     * Returns a text that is the same for the names an import in any language gives to an event without a type.
     */
    public function getNameKey(string $name): string
    {
        $name = $this->normalize($name);
        foreach ($name === '' ? [] : $this->tagLabels as $tag => $labels) {
            if (in_array($name, array_map($this->normalize(...), $labels), true)) {
                return (string)$tag;
            }
        }

        return $name;
    }

    /**
     * Returns whether a tag can stand for a type of events.
     */
    public static function isUsable(string $kind, string $tag): bool
    {
        return preg_match('/^_?[A-Z][A-Z0-9_]{1,29}$/D', $tag) === 1 && !in_array($tag, self::RESERVED[$kind] ?? [], true);
    }

    private function normalize(string $text): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text)) ?? '';
    }
}
