<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tree;

use KBM\Genealogy\Service\NameTypeService;

/**
 * Types of the further names of a family tree with their value in GEDCOM files
 *
 * @phpstan-type NameType array{label:string, labels?:array<string, string>, gedcom:string, isDisabled:bool}
 */
final class NameTypes
{
    public const OTHER = NameTypeService::OTHER;

    /** What programs write for a name that is only an alternative. Without a type, a name means the same. */
    public const ALIASES = ['', 'aka', 'also known as', 'alias', 'nickname', 'birth'];
    private const ALIAS = 'aka';

    /**
     * @param array<string, NameType> $types By key
     */
    public function __construct(private readonly array $types = [])
    {
    }

    public function has(string $type): bool
    {
        return isset($this->types[$type]);
    }

    /**
     * Returns the label of a type, or its key if the type does not exist any more.
     */
    public function getLabel(string $type): string
    {
        return $this->types[$type]['label'] ?? $type;
    }

    /**
     * Returns the text for the type of a name in a GEDCOM file. It does not depend on the language of the user.
     */
    public function getValue(string $type): string
    {
        return ($this->types[$type]['gedcom'] ?? '') ?: ($this->types[$type]['labels']['en'] ?? $this->getLabel($type));
    }

    /**
     * Returns the type for a text of a GEDCOM file, or null if there is none. Types that can still be selected take
     * precedence.
     */
    public function findByValue(string $value): ?string
    {
        $value = mb_strtolower(trim($value));
        $found = null;
        foreach (in_array($value, self::ALIASES, true) ? [$value, self::ALIAS] : [$value] as $text) {
            foreach ($text === '' ? [] : $this->types as $key => $type) {
                $names = array_map(mb_strtolower(...), [$type['gedcom'], $type['label'], ...array_values($type['labels'] ?? []), (string)$key, str_replace('_', ' ', (string)$key)]);
                if (in_array($text, $names, true)) {
                    if (!$type['isDisabled']) {
                        return (string)$key;
                    }
                    $found ??= (string)$key;
                }
            }
        }

        return $found;
    }
}
