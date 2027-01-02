<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use OpenCCK\App\Agent\Tool\OutputCut;
use PHPUnit\Framework\TestCase;

/** spec: brief/agent-loop.md#файлы-результатов */
final class OutputCutTest extends TestCase {
    public function testFortyPercentOfTheBeginningAndSixtyOfTheEndWithoutLineBreaks(): void {
        $cut = OutputCut::of(str_repeat('а', 50) . str_repeat('б', 50), 10);

        self::assertNotNull($cut);
        self::assertSame(['аааа', 'бббббб', 90, 1, 1], [$cut->head, $cut->tail, $cut->skipped, $cut->from, $cut->to]);
    }

    public function testTheCutFallsOnLineBreaksAndTheSkippedLinesAreNumbered(): void {
        $lines = array_map(static fn(int $n): string => sprintf('%03d', $n), range(1, 100));
        foreach (["\n", ''] as $end) {
            $cut = OutputCut::of(implode("\n", $lines) . $end, 50);

            self::assertNotNull($cut);
            self::assertSame("001\n002\n003\n004\n005\n", $cut->head);
            self::assertStringStartsWith($lines[$cut->to] . "\n", $cut->tail, 'the tail begins with the line after the last left out');
            self::assertSame(6, $cut->from);
        }
    }

    public function testAShortTextIsWhole(): void {
        self::assertNull(OutputCut::of('абв', 3));
        self::assertNull(OutputCut::bytes('абв', 6));
        self::assertNotNull(OutputCut::bytes('абв', 5));
    }

    public function testTheCutByBytesKeepsWithinThem(): void {
        $cut = OutputCut::bytes(str_repeat('я', 1000), 200);

        self::assertNotNull($cut);
        self::assertLessThanOrEqual(200, strlen($cut->head . $cut->tail));
    }
}
