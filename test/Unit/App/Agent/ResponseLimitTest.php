<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use OpenCCK\App\Agent\Context\ResponseLimit;
use OpenCCK\App\Agent\Context\ResponseShortage;
use PHPUnit\Framework\TestCase;

/** spec: brief/agent-loop.md#обрыв-ответа-по-пределу */
final class ResponseLimitTest extends TestCase {
    private const PLENTY = 5_000_000;

    public function testTheBaseIsFourFifthsOfTheModelsMost(): void {
        self::assertSame(102_400, ResponseLimit::base(null, 128_000));
        self::assertSame(51_200, ResponseLimit::base(null, 64_000));
        self::assertSame(32_768, ResponseLimit::base(null, null));
        self::assertSame(16_384, ResponseLimit::base(16_384, 128_000), 'a number that was set stands');
        self::assertSame(128_000, ResponseLimit::base(200_000, 128_000));
    }

    public function testTheBaseStepsDownNearTheEndOfTheBudget(): void {
        $fit = static fn(int $left): ?int => ResponseLimit::fit(102_400, 102_400, 128_000, 1_000_000, 100_000, $left);

        self::assertSame(102_400, $fit(202_400));
        self::assertSame(51_200, $fit(180_000));
        self::assertSame(6_400, $fit(110_000));
        self::assertSame(4_096, $fit(104_096));
        self::assertNull($fit(104_000));
    }

    public function testReadsWhatTheCreditHolds(): void {
        $refusal = 'This request requires more credits, or fewer max_tokens. You requested up to 102400 tokens, but can only afford %s. To increase, visit the settings';

        self::assertSame(7_053, ResponseLimit::affordable(sprintf($refusal, '7117')));
        self::assertSame(40_936, ResponseLimit::affordable(sprintf($refusal, '41,000')));
        self::assertNull(ResponseLimit::affordable(sprintf($refusal, '900')), 'too little to answer with');
        self::assertNull(ResponseLimit::affordable('Insufficient credits'));
    }

    public function testTheWantedLimitFitsAsItIs(): void {
        self::assertSame(32768, ResponseLimit::fit(32768, 32768, 128_000, 1_000_000, 50_000, self::PLENTY));
    }

    public function testTheModelsOwnLimitCutsIt(): void {
        self::assertSame(64_000, ResponseLimit::fit(65536, 32768, 64_000, 1_000_000, 50_000, self::PLENTY));
        self::assertSame(8_192, ResponseLimit::fit(32768, 32768, 8_192, 1_000_000, 50_000, self::PLENTY));
    }

    public function testAFullWindowCutsItDownToAStep(): void {
        self::assertSame(16384, ResponseLimit::fit(32768, 32768, 128_000, 131_072, 105_000, self::PLENTY));
        self::assertSame(32768, ResponseLimit::fit(65536, 32768, 128_000, 131_072, 80_000, self::PLENTY), 'a raised limit steps back to the base');
    }

    public function testALowBudgetCutsItDownToAStep(): void {
        self::assertSame(16384, ResponseLimit::fit(32768, 32768, 128_000, 1_000_000, 40_000, 60_000));
    }

    public function testNothingFitsBelowTheFloor(): void {
        self::assertNull(ResponseLimit::fit(32768, 32768, 128_000, 131_072, 128_000, self::PLENTY));
        self::assertSame(ResponseShortage::Window, ResponseLimit::short(131_072, 128_000, self::PLENTY));
        self::assertNull(ResponseLimit::fit(32768, 32768, 128_000, 1_000_000, 1_000, 4_000));
        self::assertSame(ResponseShortage::Budget, ResponseLimit::short(1_000_000, 1_000, 4_000));
    }

    public function testASmallBaseKeepsItsOwnFloor(): void {
        self::assertSame(100, ResponseLimit::fit(100, 100, null, PHP_INT_MAX, 10, 1_000));
        self::assertNull(ResponseLimit::fit(100, 100, null, PHP_INT_MAX, 10, 50));
    }

    public function testARaiseStopsAtTheModelsLimit(): void {
        self::assertSame(65536, ResponseLimit::raised(32768, 32768, 1, 128_000));
        self::assertSame(128_000, ResponseLimit::raised(32768, 65536, 2, 128_000));
        self::assertNull(ResponseLimit::raised(32768, 128_000, 3, 128_000));
        self::assertSame(128_000, ResponseLimit::raised(32768, 65536, 1, 128_000), 'a limit kept from before is raised further');
    }

    public function testAnUnknownModelIsNotRaisedAbove32768(): void {
        self::assertNull(ResponseLimit::raised(32768, 32768, 1, null));
        self::assertSame(32768, ResponseLimit::raised(16384, 16384, 1, null));
    }

    public function testTheHigherLimitStaysWithinItsBounds(): void {
        self::assertSame(8192, ResponseLimit::boosted(4096, 4096, 1));
        self::assertSame(32768, ResponseLimit::boosted(4096, 16384, 3), 'never above max(32768, 2 x the limit)');
        self::assertSame(65536, ResponseLimit::boosted(32768, 32768, 1));
    }
}
