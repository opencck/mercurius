<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use OpenCCK\App\Agent\GuardVerdict;
use OpenCCK\App\Agent\LoopGuard;
use PHPUnit\Framework\TestCase;

final class LoopGuardTest extends TestCase {
    /** @return list<GuardVerdict> */
    private static function feed(LoopGuard $guard, string ...$signatures): array {
        return array_map($guard->observe(...), array_values($signatures));
    }

    /** @return list<GuardVerdict> calls of a tool that waits for the outside world */
    private static function poll(LoopGuard $guard, string ...$signatures): array {
        return array_map(static fn(string $s): GuardVerdict => $guard->observe($s, true), array_values($signatures));
    }

    public function testThirdIdenticalCallWarns(): void {
        self::assertSame([GuardVerdict::Ok, GuardVerdict::Ok, GuardVerdict::Warn], self::feed(new LoopGuard(), 'a', 'a', 'a'));
    }

    public function testFifthIdenticalCallHalts(): void {
        $verdicts = self::feed(new LoopGuard(), 'a', 'a', 'a', 'a', 'a');

        self::assertSame(GuardVerdict::Warn, $verdicts[3]);
        self::assertSame(GuardVerdict::Halt, $verdicts[4]);
    }

    public function testAGuardRebuiltFromItsHistoryGoesOnCounting(): void {
        $before = new LoopGuard();
        self::feed($before, 'b', 'a', 'a', 'a', 'a');

        $after = new LoopGuard($before->history());

        self::assertSame(['b', 'a', 'a', 'a', 'a'], $before->history());
        self::assertSame(GuardVerdict::Halt, self::feed($after, 'a')[0], 'a restart does not start the count over');
    }

    public function testDifferentCallResetsStreak(): void {
        self::assertSame(GuardVerdict::Ok, self::poll(new LoopGuard(), 'a', 'a', 'b', 'a', 'a')[4], 'a poll counts only in a row');
    }

    public function testAlternatingPairIsDetected(): void {
        $verdicts = self::feed(new LoopGuard(), 'a', 'b', 'a', 'b', 'a', 'b', 'a', 'b', 'a', 'b');

        self::assertSame(GuardVerdict::Warn, $verdicts[5]);
        self::assertSame(GuardVerdict::Halt, $verdicts[9]);
    }

    public function testPeriodFiveIsNotDetected(): void {
        $sequence = [];
        for ($i = 0; $i < 6; $i++) {
            array_push($sequence, 'a', 'b', 'c', 'd', 'e');
        }
        $verdicts = self::poll(new LoopGuard(), ...$sequence);

        self::assertNotContains(GuardVerdict::Warn, $verdicts);
        self::assertNotContains(GuardVerdict::Halt, $verdicts);
    }

    public function testTheSameAnswerAgainInAnyOrderIsNoProgress(): void {
        // the same few calls with the same results, shuffled each turn: no streak and no cycle, but nothing new
        $verdicts = self::feed(new LoopGuard(), 'a', 'b', 'a', 'c', 'a', 'b', 'a', 'd', 'a');

        self::assertSame(GuardVerdict::Warn, $verdicts[4], 'the third a');
        self::assertSame(GuardVerdict::Halt, $verdicts[8], 'the fifth a');
    }

    public function testAPollThatSeesNoChangeIsNotStoppedOutOfOrder(): void {
        $verdicts = self::poll(new LoopGuard(), 'a', 'b', 'a', 'c', 'a', 'b', 'a', 'c', 'a');

        self::assertNotContains(GuardVerdict::Halt, $verdicts);
    }

    public function testPollersAreTheToolsThatWatchTheWorld(): void {
        self::assertTrue(LoopGuard::isPoll('run_command'));
        self::assertTrue(LoopGuard::isPoll('mcp_github_list'));
        self::assertFalse(LoopGuard::isPoll('self_info'));
        self::assertFalse(LoopGuard::isPoll('memory_search'));
    }

    public function testAnActionOfTheBrowserIsNotAPoll(): void {
        // spec: brief/agent-loop.md#запасная-модель-и-ограничитель-зацикливания — looking at a page watches the world, a
        //       click acts: the same click with the same page after it is no progress, whatever was looked at between
        self::assertTrue(LoopGuard::isPoll('browser', ['action' => 'screenshot']));
        self::assertTrue(LoopGuard::isPoll('browser', ['action' => 'wait', 'text' => 'Готово']));
        self::assertTrue(LoopGuard::isPoll('browser', ['action' => 'open', 'url' => 'https://example.com']));
        self::assertFalse(LoopGuard::isPoll('browser', ['action' => 'click', 'x' => 776, 'y' => 154]));
        self::assertFalse(LoopGuard::isPoll('browser', ['action' => 'upload', 'path' => 'a.png']));
        self::assertTrue(LoopGuard::isPoll('browser'), 'by the name alone the browser stays offered');
    }

    public function testTheSameClickAmongFreshScreenshotsIsStopped(): void {
        // found on F: a click at one point, then a screenshot and a look with new file names, thirty times over
        $guard = new LoopGuard();
        $click = LoopGuard::signature('browser', ['action' => 'click', 'x' => 776, 'y' => 154], 'the same page');
        $verdicts = [];
        for ($i = 0; $i < 5; $i++) {
            $verdicts[] = $guard->observe($click, LoopGuard::isPoll('browser', ['action' => 'click']));
            $guard->observe(LoopGuard::signature('browser', ['action' => 'screenshot', 'send' => false], 'shot-' . $i), true);
            $guard->observe(LoopGuard::signature('media', ['action' => 'look', 'path' => 'shot-' . $i], 'no dialog'), false);
        }

        self::assertSame(GuardVerdict::Warn, $verdicts[2]);
        self::assertSame(GuardVerdict::Halt, $verdicts[4]);
    }

    public function testSignatureIgnoresKeyOrder(): void {
        self::assertSame(
            LoopGuard::signature('t', ['a' => 1, 'b' => 2], 'r'),
            LoopGuard::signature('t', ['b' => 2, 'a' => 1], 'r'),
        );
        self::assertNotSame(LoopGuard::signature('t', [], 'r1'), LoopGuard::signature('t', [], 'r2'));
    }
}
