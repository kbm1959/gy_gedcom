<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tests\Unit\Merge;

use KBM\GyGedcom\Merge\Decisions;
use PHPUnit\Framework\TestCase;

final class DecisionsTest extends TestCase
{
    public function testRows(): void
    {
        $decisions = new Decisions();
        $decisions->addRows([
            ['id' => 'A', 'as' => 'new'],
            ['id' => 'B', 'as' => '12', 'other' => ''],
            ['id' => '7', 'as' => 'skip', 'other' => '#991 John Kennedy (1917)'],
            ['id' => 'C', 'as' => 'nonsense'],
            // One value is refused, one is taken against the default and one follows it.
            ['id' => 'D', 'as' => '', 'shown' => ['birth' => '1', 'death' => '0', 'comment' => '1'], 'take' => ['death' => '1', 'comment' => '1', 'unknown' => '1']],
            ['as' => 'new'],
            'text',
        ]);

        self::assertSame(['A' => 'new', 'B' => 12, 7 => 991], $decisions->people);
        self::assertSame(['D' => ['birth' => false, 'death' => true]], $decisions->fields);
        self::assertSame(['A' => null, 'B' => 12, 7 => 991], $decisions->getMatches());
        self::assertEquals($decisions, Decisions::fromJson($decisions->toJson()));

        $decisions->addRows([['id' => 'A', 'as' => ''], ['id' => 'D', 'as' => '', 'shown' => ['birth' => '1', 'death' => '0'], 'take' => ['birth' => '1']]]);
        self::assertSame(['B' => 12, 7 => 991], $decisions->people);
        self::assertSame([], $decisions->fields);
    }

    public function testDamagedDataGivesDefaults(): void
    {
        self::assertEquals(new Decisions(), Decisions::fromJson('{'));
    }
}
