<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tests\Unit;

use KBM\GyGedcom\Check\CheckResult;
use KBM\GyGedcom\Check\FileChecker;
use KBM\GyGedcom\Gedcom\AnselDecoder;
use KBM\GyGedcom\Gedcom\DateParser;
use KBM\GyGedcom\Gedcom\GedcomDocument;
use KBM\GyGedcom\Gedcom\GedcomParser;
use KBM\GyGedcom\Gedcom\TextDecoder;
use KBM\GyGedcom\Import\CountryList;
use KBM\GyGedcom\Import\ImportPlan;
use KBM\GyGedcom\Import\ImportPlanBuilder;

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

    public static function plan(GedcomDocument $document): ImportPlan
    {
        $countries = new CountryList(['deutschland' => 54, 'germany' => 54, 'united states of america' => 220], [54 => ['saarland' => 88], 220 => ['pennsylvania' => 38]]);
        $labels = ['EMIG' => 'Emigration', 'BIRT' => 'Birth', 'SOUR' => 'Source', 'PAGE' => 'Page', 'NAME' => 'Name', 'NICK' => 'Nickname', 'DEAT' => 'Death', 'DATE' => 'Date'];

        return (new ImportPlanBuilder(new DateParser()))->build($document, $countries, static fn (string $tag): string => $labels[$tag] ?? '');
    }

    public static function check(GedcomDocument $document): CheckResult
    {
        return (new FileChecker())->check($document, self::plan($document));
    }
}
