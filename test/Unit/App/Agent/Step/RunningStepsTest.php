<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Step;

use Mercurius\Messenger\StepInfo;
use OpenCCK\App\Agent\Step\RunningSteps;
use OpenCCK\App\Agent\Step\StepKey;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/client-app.md#подробности-шага
 */
final class RunningStepsTest extends TestCase {
    /** @return list<string> */
    private static function names(RunningSteps $steps, int $run): array {
        return array_map(static fn(array $s): string => $s['info']->tool . ' ' . $s['chat'], $steps->of($run));
    }

    public function testAStepIsThereFromItsBeginningToItsEnd(): void {
        $steps = new RunningSteps();
        $steps->began(7, 'a', new StepInfo('read_file', 'read'), 'telegram:42');
        $steps->began(7, 'b', new StepInfo('run_command', 'command'), 'telegram:42');
        $steps->began(8, 'a', new StepInfo('search', 'search'), 'telegram:43');
        self::assertSame(['read_file telegram:42', 'run_command telegram:42'], self::names($steps, 7));
        [$first, $second] = [StepKey::of(7, 'a'), StepKey::of(7, 'b')];
        self::assertSame([$first, $second], array_column($steps->of(7), 'id'));
        self::assertNotSame($first, $steps->of(8)[0]['id'] ?? null, 'the same call id of another run');
        self::assertSame([[7, $first], [7, $second]], array_map(static fn(array $s): array => [$s['run'], $s['id']], $steps->inChat('telegram:42')));
        $steps->ended(7, 'a');
        $steps->ended(7, 'nothing');
        self::assertSame(['run_command telegram:42'], self::names($steps, 7), 'a step keeps its name while others end');
        self::assertSame(2, $steps->count(7), 'one that ended and one that goes on');
        $steps->over(7);
        self::assertSame([], $steps->of(7));
        self::assertSame(0, $steps->count(7));
        self::assertSame(['search telegram:43'], self::names($steps, 8));
    }

    public function testWhatIsKeptIsBounded(): void {
        $steps = new RunningSteps();
        for ($i = 1; $i <= RunningSteps::OF_RUN + 1; $i++) {
            $steps->began(7, 'c' . $i, new StepInfo('t' . $i, 'other'), 'c');
        }
        self::assertCount(RunningSteps::OF_RUN, $steps->of(7));
        self::assertSame('t2', $steps->of(7)[0]['info']->tool, 'the oldest goes first');
        for ($run = 100; $run < 100 + RunningSteps::RUNS; $run++) {
            $steps->began($run, 'c', new StepInfo('t', 'other'), 'c');
        }
        self::assertSame([], $steps->of(7));
        self::assertCount(1, $steps->of(100));
    }
}
