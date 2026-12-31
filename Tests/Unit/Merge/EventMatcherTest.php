<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tests\Unit\Merge;

use KBM\GyGedcom\Gedcom\DateFormatter;
use KBM\GyGedcom\Merge\EventMatcher;
use KBM\GyGedcom\Merge\NameComparer;
use KBM\GyGedcom\Merge\PersonDescriber;
use KBM\GyGedcom\Tree\EventTypes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventMatcherTest extends TestCase
{
    /**
     * @param array<int, int> $expected
     */
    #[DataProvider('names')]
    public function testNamesOfEventsWithoutType(string $fileName, string $treeName, array $expected): void
    {
        $build = static fn (string $name): array => [['fields' => ['event_type' => 'other', 'event_name' => $name, 'event_text' => 'By the priest'], 'place' => 'Trier']];
        $matcher = new EventMatcher(new NameComparer(), new PersonDescriber(new DateFormatter()));

        self::assertSame($expected, $matcher->match($build($fileName), $build($treeName), new EventTypes([], ['BLES' => ['Blessing', 'Segnung']]))['same']);
    }

    /**
     * @return iterable<string, array{string, string, array<int, int>}>
     */
    public static function names(): iterable
    {
        yield 'same' => ['House building', 'house-building', [0 => 0]];
        yield 'other language of the import' => ['Segnung', 'Blessing', [0 => 0]];
        yield 'different' => ['Segnung', 'House building', []];
    }
}
