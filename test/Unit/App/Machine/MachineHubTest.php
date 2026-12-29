<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Amp\CancelledException;
use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Amp\TimeoutCancellation;
use Mercurius\Device\LinkParams;
use Mercurius\Device\Session;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\Test\Support\MemoryDeviceTransport;
use Revolt\EventLoop;

use function Amp\async;
use function Amp\delay;

/** spec: brief/connections.md#работа-при-обрывах-связи — a machine lost a moment ago is waited for, a gone one is not */
final class MachineHubTest extends AsyncTestCase {
    private float $now = 1000.0;
    private MachineHub $hub;
    private string $held = '';

    protected function setUp(): void {
        parent::setUp();
        $this->hub = new MachineHub(fn(): float => $this->now);
        // the timer of a wait does not hold the event loop: the server has its sockets, a test needs something of its own
        $this->held = EventLoop::repeat(1.0, static fn() => null);
    }

    protected function tearDown(): void {
        EventLoop::cancel($this->held);
        parent::tearDown();
    }

    private static function session(): Session {
        [$server] = MemoryDeviceTransport::pair();
        return new Session($server, new LinkParams(), static fn() => null);
    }

    public function testAMachineLostAMomentAgoIsWaitedFor(): void {
        $first = self::session();
        $this->hub->attach(7, $first);
        $first->close();
        self::assertTrue($this->hub->reachable(7), 'closed and not yet taken away');
        $this->hub->detach(7, $first);
        self::assertTrue($this->hub->reachable(7));
        self::assertFalse($this->hub->online(7));
        self::assertSame([7], $this->hub->reachableMachineIds());

        $second = self::session();
        async(function () use ($second): void {
            delay(0.01);
            $this->hub->attach(7, $second, ready: false);
        });
        $waiting = async(fn() => $this->hub->await(7, 5.0, new NullCancellation()));
        delay(0.05);
        self::assertFalse($waiting->isComplete(), 'before the end of the handshake nothing may be asked');
        $this->hub->ready(7);
        self::assertSame($second, $waiting->await());
    }

    public function testComingAndGoingOfAMachineIsTold(): void {
        /** @var \ArrayObject<int, int> $told */
        $told = new \ArrayObject();
        $this->hub->onPresence(static function (int $id) use ($told): void {
            $told->append($id);
        });
        $s = self::session();
        $this->hub->attach(7, $s, ready: false);
        self::assertSame([], $told->getArrayCopy(), 'the handshake is not over');
        $this->hub->ready(7);
        $this->hub->detach(7, $s);
        self::assertSame([7, 7], $told->getArrayCopy());
        $this->hub->attach(7, self::session());
        $this->hub->close(7);
        self::assertSame([7, 7, 7, 7], $told->getArrayCopy());
        $this->hub->attach(8, self::session(), true);
        $this->hub->close(8);
        self::assertCount(4, $told, 'a desktop client is no machine');
    }

    public function testAMachineThatIsGoneIsNotWaitedFor(): void {
        self::assertNull($this->hub->await(7, 5.0, new NullCancellation()), 'never seen');
        $s = self::session();
        $this->hub->attach(7, $s);
        $this->hub->detach(7, $s);
        self::assertNull($this->hub->await(7, 0.01, new NullCancellation()), 'the time is over');
        $this->now += MachineHub::SOON + 1.0;
        self::assertFalse($this->hub->reachable(7));
        self::assertNull($this->hub->await(7, 5.0, new NullCancellation()));
    }

    public function testADisconnectedMachineEndsTheWait(): void {
        $s = self::session();
        $this->hub->attach(7, $s);
        $this->hub->detach(7, $s);
        $waiting = async(fn() => $this->hub->await(7, 5.0, new NullCancellation()));
        delay(0.01);
        $this->hub->close(7);
        self::assertNull($waiting->await());
        self::assertFalse($this->hub->reachable(7));
    }

    public function testTheCancelOfTheRunEndsTheWait(): void {
        $s = self::session();
        $this->hub->attach(7, $s);
        $this->hub->detach(7, $s);
        $this->expectException(CancelledException::class);
        $this->hub->await(7, 5.0, new TimeoutCancellation(0.01));
    }

    public function testLossesAreCountedForTenMinutes(): void {
        for ($i = 0; $i < 3; $i++) {
            $s = self::session();
            $this->hub->attach(7, $s);
            $s->close();
            if ($i === 1) {
                // the machine came back before its old connection was taken away
                continue;
            }
            $this->hub->detach(7, $s);
        }
        self::assertSame(3, $this->hub->losses(7));
        $this->now += 601.0;
        self::assertSame(0, $this->hub->losses(7));
    }

    public function testAClientForTalkingIsNotAMachine(): void {
        $s = self::session();
        $this->hub->attach(7, $s, true);
        $this->hub->detach(7, $s);
        self::assertSame([], $this->hub->reachableMachineIds());
    }
}
