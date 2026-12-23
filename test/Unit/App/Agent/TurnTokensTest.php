<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use OpenCCK\App\Agent\TurnTokens;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Test\Support\InMemoryRunRepository;
use PHPUnit\Framework\TestCase;

/** spec: brief/client-app.md#токены-хода */
final class TurnTokensTest extends TestCase {
    public function testTheNumberDoesNotGoBackWhenACallBreaksOff(): void {
        $recorded = 100;
        $tokens = new TurnTokens(static function () use (&$recorded): int {
            return $recorded;
        });
        $run = $this->started(1);
        $tokens->wrote($run->id, str_repeat('a', 400));
        self::assertSame(200, $tokens->of($run));

        $tokens->called($run->id);
        self::assertSame(200, $tokens->of($run), 'the words of the broken call were seen and paid for');

        $recorded = 350;
        self::assertSame(350, $tokens->of($run));
    }

    public function testWhatTheModelsWroteIsCountedApart(): void {
        $tokens = new TurnTokens(static fn(): int => 900, static fn(): int => 40);
        $run = $this->started(1);
        $tokens->wrote($run->id, str_repeat('a', 400));
        self::assertSame(140, $tokens->written($run));
        $tokens->called($run->id);
        self::assertSame(140, $tokens->written($run), 'it does not go back');
        self::assertSame(900, $tokens->of($run));
    }

    public function testAnotherTurnBeginsFromItsOwnNumber(): void {
        $tokens = new TurnTokens(static fn(int $run): int => $run === 1 ? 500 : 20);
        self::assertSame(500, $tokens->of($this->started(1)));
        self::assertSame(20, $tokens->of($this->started(2)));
    }

    private function started(int $conversation): Run {
        $this->runs ??= new InMemoryRunRepository();
        $run = $this->runs->start($conversation, 1, 'test/model', new RunLimits(30, 100_000, 900, 120));
        self::assertNotNull($run);
        return $run;
    }

    private ?InMemoryRunRepository $runs = null;
}
