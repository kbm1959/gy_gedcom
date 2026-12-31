<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tests\Unit;

use KBM\GyGedcom\Check\CheckResult;
use KBM\GyGedcom\Check\FileChecker;
use KBM\GyGedcom\Gedcom\AnselDecoder;
use KBM\GyGedcom\Gedcom\DateFormatter;
use KBM\GyGedcom\Gedcom\DateParser;
use KBM\GyGedcom\Gedcom\GedcomDocument;
use KBM\GyGedcom\Gedcom\GedcomParser;
use KBM\GyGedcom\Gedcom\TextDecoder;
use KBM\GyGedcom\Import\CountryList;
use KBM\GyGedcom\Import\ImportPlan;
use KBM\GyGedcom\Import\ImportPlanBuilder;
use KBM\GyGedcom\Tree\EventTypes;
use KBM\GyGedcom\Tree\NameTypes;

/**
 * Creates the objects needed by several tests
 */
final class TestEnvironment
{
    public static function parse(string $content): GedcomDocument
    {
        return (new GedcomParser(new TextDecoder(new AnselDecoder())))->parse($content);
    }

    /**
     * @param string $records Records without header and trailer
     */
    public static function parseRecords(string $records): GedcomDocument
    {
        return self::parse("0 HEAD\n1 GEDC\n2 VERS 5.5.1\n" . $records . "\n0 TRLR");
    }

    /**
     * Some of the types every family tree has, and types a user added
     */
    public static function eventTypes(): EventTypes
    {
        $build = static fn (array $types): array => array_map(
            static fn (array $type): array => ['label' => $type[0], 'gedcom' => $type[1], 'isDisabled' => $type[2] ?? false, 'labels' => $type[3] ?? []],
            $types
        );

        return new EventTypes([
            EventTypes::PERSON => $build([
                'old_emigration' => ['Old emigration', 'EMIG', true], 'emigration' => ['Emigration', 'EMIG'], 'move' => ['Move', 'EMIG'],
                'military_service' => ['Wehrdienst', '', false, ['en' => 'Military Service', 'de' => 'Militärdienst']], 'graduation' => ['Graduation', 'GRAD'], 'cremation' => ['Cremation', 'CREM'],
                'residence' => ['Residence', 'RESI'], 'profession' => ['Profession', 'OCCU'], 'education' => ['Education', 'EDUC'],
                'hunt' => ['Hunt', '_HUNT'], 'wrong' => ['Wrong tag', 'BIRT'], 'other' => ['Other', ''],
            ]),
            EventTypes::COUPLE => $build([
                'engagement' => ['Engagement', 'ENGA'], 'separation' => ['Separation', ''], 'other' => ['Other', ''],
                'civil_wedding' => ['Standesamt', ''], 'church_wedding' => ['Church wedding', ''],
            ]),
        ]);
    }

    /**
     * Some of the types every family tree has, and types a user added
     */
    public static function nameTypes(): NameTypes
    {
        return new NameTypes(array_map(
            static fn (array $type): array => ['label' => $type[0], 'gedcom' => $type[1], 'isDisabled' => $type[2] ?? false],
            [
                'old_alias' => ['Old alias', 'aka', true], 'aka' => ['Auch bekannt als', 'aka'], 'immigration' => ['Name after immigration', 'immigrant'],
                'house_name' => ['Hofname', 'estate'], 'pen_name' => ['Pen name', ''], 'other' => ['Other name', ''],
            ]
        ));
    }

    public static function plan(GedcomDocument $document, ?EventTypes $eventTypes = null): ImportPlan
    {
        $countries = new CountryList(
            ['deutschland' => 54, 'germany' => 54, 'united states of america' => 220, 'usa' => 220, 'gbr' => 74, 'georgia' => 77],
            [54 => ['saarland' => 88], 220 => ['pennsylvania' => 38, 'new york' => 43, 'georgia' => 19, 'california' => 12], 74 => ['suffolk' => 414]],
            [220 => ['PA' => 38, 'NY' => 43, 'GA' => 19, 'CA' => 12, 'DE' => 15, 'Penn' => 38]],
            [54, 220],
            ['DE' => true, 'PA' => true, 'GA' => true, 'CA' => true, 'US' => true, 'GB' => true, 'FR' => true]
        );
        $labels = ['EMIG' => 'Emigration', 'BIRT' => 'Birth', 'SOUR' => 'Source', 'PAGE' => 'Page', 'NAME' => 'Name', 'NICK' => 'Nickname', 'DEAT' => 'Death', 'DATE' => 'Date'];

        return (new ImportPlanBuilder(new DateParser(), new DateFormatter()))->build($document, $countries, static fn (string $tag): string => $labels[$tag] ?? '', $eventTypes ?? self::eventTypes(), self::nameTypes());
    }

    public static function check(GedcomDocument $document): CheckResult
    {
        return (new FileChecker())->check($document, self::plan($document));
    }
}
