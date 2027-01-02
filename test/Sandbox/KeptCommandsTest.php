<?php

declare(strict_types=1);

namespace OpenCCK\Test\Sandbox;

use Amp\DeferredCancellation;
use Amp\NullCancellation;
use OpenCCK\Sandbox\KeptCommands;
use OpenCCK\Sandbox\SandboxError;

use function Amp\async;
use function Amp\delay;

/**
 * spec: brief/agent-loop.md#фоновые-команды
 *
 * @group sandbox
 */
final class KeptCommandsTest extends SandboxTestCase {
    private KeptCommands $kept;

    protected function setUp(): void {
        parent::setUp();
        $this->kept = new KeptCommands($this->runner);
    }

    protected function tearDown(): void {
        $this->kept->stopAll();
        parent::tearDown();
    }

    private static function key(int $n): string {
        return sprintf('c%d-%016x', $n, $n);
    }

    /**
     * @param positive-int $seconds
     * @param positive-int $life
     * @return array<string, int|string|bool>
     */
    private function run1(int $n, string $command, int $seconds = 1, bool $detach = true, int $life = 600, int $holder = 7, int $concurrent = 4): array {
        return $this->kept->run(self::key($n), $holder, self::limits(concurrent: $concurrent), $command, $this->workspace->home($holder), [], $seconds, $detach, $life, new NullCancellation());
    }

    public function testACommandKeptAtItsTermGoesOnAndItsEndIsTold(): void {
        $answer = $this->run1(1, 'echo begun; sleep 3; echo over; exit 3');

        self::assertTrue($answer['detached'] ?? false);
        self::assertSame("begun\n", $answer['stdout']);
        self::assertSame('running', $this->kept->state(self::key(1), 7, 0, 0, false)['state']);
        self::assertSame([['holder' => 7, 'key' => self::key(1)]], $this->kept->ended(10));
        $state = $this->kept->state(self::key(1), 7, 0, 0, false);
        self::assertSame(['ended', 'exited', 3, "begun\nover\n"], [$state['state'], $state['reason'], $state['exit_code'], $state['stdout']]);
        self::assertSame("ver\n", $this->kept->state(self::key(1), 7, 0, 4, false)['stdout']);

        self::assertSame('unknown', $this->kept->state(self::key(1), 8, 0, 0, false)['state'], 'of another holder nothing is known');
        $this->kept->forget(self::key(1), 7);
        self::assertSame([], $this->kept->ended(0));
    }

    public function testWithoutLeaveItIsStoppedAtItsTermAsBefore(): void {
        $answer = $this->run1(2, 'echo begun; sleep 30', detach: false);

        self::assertArrayNotHasKey('detached', $answer);
        self::assertTrue($answer['timed_out']);
        self::assertSame("begun\n", $answer['stdout']);
        self::assertSame([], $this->kept->ended(0), 'an answered call is no background command');
    }

    public function testABackgroundCommandFreesItsPlaceAmongTheCalls(): void {
        $this->run1(3, 'sleep 30', concurrent: 1);

        self::assertSame("here\n", $this->run1(4, 'echo here', 10, concurrent: 1)['stdout']);
    }

    public function testAnAnswerNobodyTookIsKeptByItsKeyAndTheSameKeyIsTheSameCommand(): void {
        $gone = async(fn(): array => $this->run1(5, 'echo run >> ran; echo done', 20));
        $gone->await();

        self::assertSame("done\n", $this->kept->state(self::key(5), 7, 0, 0, true)['stdout']);
        self::assertSame("done\n", $this->run1(5, 'echo run >> ran; echo done', 20)['stdout']);
        self::assertSame("run\n", $this->sh(7, 'cat ran')->stdout, 'it ran once');
    }

    public function testACommandWhoseCallIsGoneIsTakenToTheBackground(): void {
        async(fn(): array => $this->run1(6, 'sleep 2; echo later', 1, false))->ignore();
        delay(0.3);

        self::assertSame('running', $this->kept->state(self::key(6), 7, 0, 0, true)['state']);
        self::assertNotSame([], $this->kept->ended(10));
        self::assertSame("later\n", $this->kept->state(self::key(6), 7, 0, 0, false)['stdout']);
    }

    public function testStopAndTheEndOfLifeKillTheWholeSession(): void {
        $this->run1(7, '(sleep 300 & echo $! > child); sleep 301');
        $child = trim($this->sh(7, 'cat child')->stdout);
        self::assertFalse($this->kept->stop(self::key(7), 8), 'another holder stops nothing');
        self::assertTrue($this->kept->stop(self::key(7), 7));
        self::assertSame('stopped', $this->kept->state(self::key(7), 7, 0, 0, false)['reason']);
        self::assertFalse(posix_kill((int) $child, 0), 'its children are gone');

        $cancel = new DeferredCancellation();
        /** @var \Amp\Future<array<string, int|string|bool>> $call */
        $call = async(fn(): array => $this->kept->run(self::key(8), 7, self::limits(), 'sleep 300', $this->workspace->home(7), [], 20, true, 600, $cancel->getCancellation()));
        delay(0.3);
        $cancel->cancel();
        self::assertTrue($call->await()['cancelled'], 'a stop of the run does not send it to the background');
    }

    public function testAKeyOfAnotherShapeIsRefused(): void {
        $this->expectException(SandboxError::class);
        $this->kept->state('../../etc', 7, 0, 0, false);
    }
}
