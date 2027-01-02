<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Sandbox;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\Infrastructure\Sandbox\CommandSlots;

use function Amp\async;
use function Amp\delay;

/**
 * spec: brief/agent-loop.md#очередь-команд
 */
final class CommandSlotsTest extends AsyncTestCase {
    public function testACommandAboveTheNumberWaitsInTheOrderOfComingAndByTheFolder(): void {
        $slots = new CommandSlots();
        $none = new NullCancellation();
        $slots->acquire(1, 1, $none);
        /** @var \ArrayObject<int, string> $got */
        $got = new \ArrayObject();
        $first = async(function () use ($slots, $none, $got): void {
            $slots->acquire(1, 1, $none);
            $got->append('first');
        });
        $second = async(function () use ($slots, $none, $got): void {
            $slots->acquire(1, 1, $none);
            $got->append('second');
        });
        delay(0.02);
        self::assertSame([], $got->getArrayCopy());
        self::assertSame(0.0, $slots->acquire(2, 1, $none), 'another folder has places of its own');

        $slots->release(1);
        $first->await();
        self::assertSame(['first'], $got->getArrayCopy());
        $slots->release(1);
        $second->await();
        $slots->release(1);
        self::assertSame(0.0, $slots->acquire(1, 1, $none), 'every place came back');
    }

    public function testTheWaitHasALimitAndACancelledOneLeavesTheQueue(): void {
        // the timer of a cancellation does not keep the loop alive by itself
        \Revolt\EventLoop::delay(0.3, static function (): void {});
        $slots = new CommandSlots(0.05);
        $slots->acquire(1, 1, new NullCancellation());
        try {
            $slots->acquire(1, 1, new NullCancellation());
            self::fail('refused after the wait');
        } catch (SandboxFailure $e) {
            self::assertStringContainsString('не больше 1', $e->getMessage());
        }

        $stop = new DeferredCancellation();
        $gone = async(fn(): float => $slots->acquire(1, 1, $stop->getCancellation()));
        delay(0.01);
        $stop->cancel();
        try {
            $gone->await();
            self::fail('cancelled');
        } catch (CancelledException) {
        }
        $slots->release(1);
        self::assertSame(0.0, $slots->acquire(1, 1, new NullCancellation()));
    }

    public function testAFullQueueRefusesAtOnce(): void {
        $slots = new CommandSlots(0.2);
        $slots->acquire(1, 1, new NullCancellation());
        for ($i = 0; $i < 16; $i++) {
            async(fn(): float => $slots->acquire(1, 1, new NullCancellation()))->ignore();
        }
        delay(0.01);
        $started = microtime(true);
        $this->expectException(SandboxFailure::class);
        try {
            $slots->acquire(1, 1, new NullCancellation());
        } finally {
            self::assertLessThan(0.1, microtime(true) - $started);
        }
    }
}
