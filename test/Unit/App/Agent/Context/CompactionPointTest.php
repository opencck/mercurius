<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Context;

use OpenCCK\App\Agent\Context\CompactionPoint;
use OpenCCK\App\Agent\Context\ContextBudget;
use OpenCCK\App\Agent\Context\PointInForce;
use OpenCCK\App\Agent\Context\PointNow;
use PHPUnit\Framework\TestCase;

/** spec: brief/agent-loop.md#точка-сжатия */
final class CompactionPointTest extends TestCase {
    /** @return iterable<string, array{string, ?string}> what is written => what is kept; null — not a value */
    public static function written(): iterable {
        foreach (['40%' => '40%', ' 40% ' => '40%', '400k' => '400000', '400K' => '400000', '400000' => '400000', '400 000' => '400000', '1.5m' => '1500000', '1,5M' => '1500000', '1m' => '1000000', 'AUTO' => 'auto'] as $text => $kept) {
            yield 'value ' . $text => [(string) $text, $kept];
        }
        foreach (['', '0', '0%', '9%', '96%', '7999', '40 %%', '-5%', '40.5%', '1e9', '10000001', '12m', '400.5', 'auto%', '400kk', str_repeat('1', 17), "40%\n50%"] as $text) {
            yield 'not ' . rawurlencode($text) => [$text, null];
        }
    }

    /** @dataProvider written */
    public function testReadsAShareTokensAndAutoAndNothingElse(string $text, ?string $kept): void {
        $point = CompactionPoint::parse($text);

        self::assertSame($kept, $point === null ? null : (string) $point);
        self::assertEquals($point, $kept === null ? null : CompactionPoint::parse($kept), 'what is kept reads back');
    }

    private static function point(string $value, int $window, int $fixed, ?int $moved = null, ?int $ceiling = null, ?int $budget = null): int {
        $point = CompactionPoint::parse($value);
        self::assertNotNull($point);
        return ContextBudget::point(new PointInForce($point, PointInForce::AGENT, moved: $moved, ceiling: $ceiling), $window, 131_072, $fixed, $budget);
    }

    public function testAutoOfASmallWindowIsTheFormerPoint(): void {
        foreach ([32_768, 131_072] as $window) {
            foreach ([0, 12_000, 50_000] as $fixed) {
                self::assertSame(ContextBudget::compactsAt($window, $window, null, $fixed), self::point('auto', $window, $fixed), "$window $fixed");
            }
        }
        self::assertSame(153_000, self::point('auto', 200_000, 12_000), 'by its real window, not by LLM_CONTEXT_WINDOW');
    }

    public function testAutoOfABigWindowIsAShareTheAgentMovesWithinBounds(): void {
        self::assertSame(400_000, self::point('auto', 1_000_000, 12_000));
        self::assertSame(400_000, self::point('auto', 1_000_000, 50_000), 'the prompt and the tools are inside');
        self::assertSame(250_000, self::point('auto', 1_000_000, 50_000, moved: 25));
        self::assertSame(700_000, self::point('auto', 1_000_000, 50_000, moved: 70));
        self::assertSame(700_000, self::point('auto', 1_000_000, 50_000, moved: 90), 'the bounds hold at the count too');
        self::assertSame(250_000, self::point('auto', 1_000_000, 50_000, moved: 5));
    }

    /** @return array<string, array{string, int, int, int}> value, window, fixed, point */
    public static function counted(): array {
        return [
            'a share of a small window has no room' => ['40%', 131_072, 12_000, 54_000],
            'a share of a middle window' => ['40%', 200_000, 12_000, 80_000],
            'a high share' => ['75%', 131_072, 50_000, 98_304],
            'the lowest share of a big window' => ['10%', 1_000_000, 12_000, 100_000],
            'below the prompt and the tools' => ['10%', 1_000_000, 50_000, 119_500],
            'tokens of the whole request' => ['400000', 1_000_000, 50_000, 400_000],
            'too few tokens' => ['8000', 1_000_000, 50_000, 119_500],
            'more than the window' => ['2000000', 1_000_000, 50_000, 950_000],
            'a prompt over the window' => ['40%', 32_768, 50_000, 31_129],
        ];
    }

    /** @dataProvider counted */
    public function testAShareAndTokensHoldThePromptAndTheTools(string $value, int $window, int $fixed, int $point): void {
        self::assertSame($point, self::point($value, $window, $fixed));
    }

    public function testTheCeilingHoldsWhatIsNotTheChatsOwn(): void {
        self::assertSame(500_000, self::point('70%', 1_000_000, 12_000, ceiling: 500_000));
        self::assertSame(700_000, self::point('70%', 1_000_000, 12_000));
        self::assertSame(119_500, self::point('70%', 1_000_000, 50_000, ceiling: 50_000), 'never below the room of the prompt');
    }

    public function testHalfTheBudgetOfTheRunHoldsThePoint(): void {
        self::assertSame(150_000, self::point('auto', 1_000_000, 12_000, budget: 300_000), 'a job compacts before its budget ends');
        self::assertSame(400_000, self::point('auto', 1_000_000, 12_000, budget: 1_500_000));
    }

    public function testWithoutAValueTheFormerCountStands(): void {
        $former = static fn(?int $tokens, ?int $percent, int $fixed): int => ContextBudget::point(new PointInForce(null, PointInForce::BUILT_IN, $tokens, $percent), 1_000_000, 131_072, $fixed, 300_000);

        self::assertSame(98_304, $former(null, null, 0));
        self::assertSame(149_304, $former(null, null, 51_000));
        self::assertSame(59_000, $former(16_000, 50, 51_000));
    }

    public function testSaysWhatHoldsThePoint(): void {
        $held = static fn(string $value, int $fixed, ?int $ceiling = null): ?string => ContextBudget::held(new PointInForce(CompactionPoint::parse($value), PointInForce::AGENT, ceiling: $ceiling), 1_000_000, $fixed);

        self::assertNull($held('40%', 50_000, 700_000));
        self::assertSame(PointNow::FLOOR, $held('10%', 50_000));
        self::assertSame(PointNow::CEILING, $held('80%', 50_000, 700_000));
    }
}
