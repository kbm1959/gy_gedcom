<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tree;

use KBM\Genealogy\Service\EventTypeService;

/**
 * Civil and church weddings in GEDCOM files: MARR with TYPE CIVIL or RELI, as agreed by the group GEDCOM-L
 *
 * The first MARR is the wedding in the fields of the marriage. Each further one is an event of the couple.
 */
final class WeddingTypes
{
    public const TAG = 'MARR';

    /** Values of TYPE by the type of the wedding */
    private const VALUES = ['civil' => 'CIVIL', 'church' => 'RELI'];

    /** Words other programs and users write, without spaces and capital letters */
    private const WORDS = [
        'civil' => 'civil|standesamt|standesamtlich(?:e|er)?|zivil(?:e|er)?|registryoffice|registeroffice',
        'church' => 'reli|religious|church|kirche|kirchlich(?:e|er)?|ecclesiastical',
    ];
    private const NOUNS = 'marriage|wedding|ceremony|weddingceremony|marriageceremony|hochzeit|trauung|heirat|eheschliessung|eheschließung';

    /**
     * Returns the value for TYPE, or an empty string without a type.
     */
    public static function getValue(string $weddingType): string
    {
        return self::VALUES[$weddingType] ?? '';
    }

    /**
     * Returns the type of the wedding for a type of events, or null if it is no wedding.
     */
    public static function findByEventType(string $eventType): ?string
    {
        $type = array_search($eventType, EventTypeService::WEDDINGS, true);

        return $type === false ? null : (string)$type;
    }

    /**
     * Finds the type of a wedding by words like "RELI", "Religious" or "kirchliche Trauung".
     *
     * @param bool $needsNoun Whether the text has to name the wedding, for example "Religious wedding"
     */
    public static function find(string $text, bool $needsNoun = false): ?string
    {
        $text = preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text)) ?? '';
        foreach (self::WORDS as $type => $words) {
            if (preg_match('/^(?:' . $words . ')(?:' . self::NOUNS . ')' . ($needsNoun ? '' : '?') . '$/Du', $text) === 1) {
                return $type;
            }
        }

        return null;
    }
}
