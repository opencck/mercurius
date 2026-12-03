<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer;

use Mercurius\Peer\A2aLinks;
use Mercurius\Peer\Mcp\EventBuffer;
use OpenCCK\App\Peer\AgentListeners;
use PHPUnit\Framework\TestCase;

/**
 * The sessions of the entrance /mcp hear the notifications of their key, as a live connection of a neighbour does.
 *
 * spec: brief/network.md#как-устроен-вход-mcp
 */
final class AgentListenersTest extends TestCase {
    public function testANoticeOfAKeyReachesEachOfItsSessionsAndNoOther(): void {
        $listeners = new AgentListeners();
        $one = new EventBuffer();
        $two = new EventBuffer();
        $other = new EventBuffer();
        $listeners->listen('SHA256:aa', $one);
        $listeners->listen('SHA256:aa', $two);
        $listeners->listen('SHA256:bb', $other);

        self::assertTrue($listeners->notify('SHA256:aa', 'ProjectEvent', ['text' => 'hi']));

        self::assertSame('ProjectEvent', $one->after(0, 10)['events'][0]['kind'] ?? null);
        self::assertCount(1, $two->after(0, 10)['events']);
        self::assertSame([], $other->after(0, 10)['events']);
        self::assertFalse($listeners->notify('SHA256:cc', 'ProjectEvent', []), 'nobody listens');
    }

    public function testOnlyTheNoticesAClientReadsAreKept(): void {
        $listeners = new AgentListeners();
        $buffer = new EventBuffer();
        $listeners->listen('SHA256:aa', $buffer);

        foreach (['PlaceEvent', 'TaskStatusUpdate', 'ModelsChanged', 'ModelCallDelta'] as $method) {
            $listeners->notify('SHA256:aa', $method, []);
        }

        self::assertSame(['PlaceEvent', 'TaskStatusUpdate', 'ModelsChanged'], array_column($buffer->after(0, 10)['events'], 'kind'));
    }

    public function testAForgottenSessionHearsNothing(): void {
        $listeners = new AgentListeners();
        $buffer = new EventBuffer();
        $id = $listeners->listen('SHA256:aa', $buffer);
        $listeners->forget($id);

        self::assertFalse($listeners->notify('SHA256:aa', 'ProjectEvent', []));
        self::assertSame([], $buffer->after(0, 10)['events']);
    }

    public function testDeliverReachesTheSessionsEvenWithoutALiveConnection(): void {
        $listeners = new AgentListeners();
        $buffer = new EventBuffer();
        $listeners->listen('SHA256:aa', $buffer);

        self::assertTrue($listeners->deliver(new A2aLinks(), 'SHA256:aa', 'TaskStatusUpdate', ['id' => 't1']));
        self::assertFalse($listeners->deliver(new A2aLinks(), 'SHA256:bb', 'TaskStatusUpdate', ['id' => 't1']));
        self::assertCount(1, $buffer->after(0, 10)['events']);
    }
}
