<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Device\LinkParams;
use Mercurius\Device\Session;
use OpenCCK\App\Api\DeviceOutbox;
use OpenCCK\Test\Support\MemoryDeviceTransport;

use function Amp\async;
use function Amp\delay;

/**
 * spec: brief/client-app.md#досылка-и-квитанции — deltas of a stream are joined and sent at most once in 33 ms, an event
 *       the client must see at once pushes them out first, a device that does not read is closed past 4 MiB
 */
final class DeviceOutboxTest extends AsyncTestCase {
    /** @var list<array{string, mixed}> what the device heard */
    private array $heard = [];
    private MemoryDeviceTransport $serverEnd;

    private function server(): Session {
        [$this->serverEnd, $deviceEnd] = MemoryDeviceTransport::pair();
        $server = new Session($this->serverEnd, new LinkParams(), static fn(): mixed => null);
        $client = new Session($deviceEnd, new LinkParams(), function (string $method, mixed $params): mixed {
            $this->heard[] = [$method, $params];
            return null;
        });
        async($server->run(...))->ignore();
        async($client->run(...))->ignore();
        return $server;
    }

    /** @return array{chat: string, seq: int, type: string, payload: array<string, mixed>} */
    private static function delta(int $seq, string $text, string $stream = 'st1', string $chat = 'ws:c1'): array {
        return ['chat' => $chat, 'seq' => $seq, 'type' => 'stream.delta', 'payload' => ['stream' => $stream, 'text' => $text]];
    }

    /** @return list<array{string, ?int, string}> method, seq and type of what the device heard */
    private function events(): array {
        return array_map(static function (array $h): array {
            $p = is_array($h[1]) ? $h[1] : [];
            return [$h[0], isset($p['seq']) && is_int($p['seq']) ? $p['seq'] : null, isset($p['type']) && is_string($p['type']) ? $p['type'] : ''];
        }, $this->heard);
    }

    public function testDeltasAreJoinedWithin33ms(): void {
        $outbox = new DeviceOutbox($this->server());

        self::assertTrue($outbox->send(self::delta(1, 'Пр')));
        self::assertTrue($outbox->send(self::delta(2, 'ив')));
        self::assertTrue($outbox->send(self::delta(3, 'ет')));
        delay(0.01);
        self::assertSame(0, count($this->heard), 'nothing before the timer');
        delay(0.1);

        self::assertSame([['chat.event', ['chat' => 'ws:c1', 'seq' => 3, 'type' => 'stream.delta', 'payload' => ['stream' => 'st1', 'text' => 'Привет', 'from' => 1]]]], $this->heard, 'a joined delta names its first number');
    }

    public function testStepFlushesPendingDeltaFirst(): void {
        $outbox = new DeviceOutbox($this->server());

        $outbox->send(self::delta(1, 'a'));
        $outbox->send(self::delta(2, 'b', 'st9', 'ws:c2'));
        $outbox->send(['chat' => 'ws:c1', 'seq' => 3, 'type' => 'stream.step', 'payload' => ['stream' => 'st1', 'step' => 'c1', 'title' => 'search', 'state' => 'running']]);
        $outbox->send(self::delta(4, 'c'));
        $outbox->send(self::delta(5, 'd', 'st2'));
        delay(0.005);

        self::assertSame([['chat.event', 1, 'stream.delta'], ['chat.event', 3, 'stream.step'], ['chat.event', 4, 'stream.delta']], $this->events(), 'the delta first, then the step; another stream of the chat pushes the pending one out');
        delay(0.1);
        self::assertSame([['chat.event', 2, 'stream.delta'], ['chat.event', 5, 'stream.delta']], array_slice($this->events(), 3), 'the other chat and the last stream by the timer');
    }

    public function testOtherNotificationsPushEverythingOut(): void {
        $outbox = new DeviceOutbox($this->server());

        $outbox->send(self::delta(1, 'a'));
        self::assertTrue($outbox->notify('chats.changed', new \stdClass()));
        delay(0.005);

        self::assertSame([['chat.event', 1, 'stream.delta'], ['chats.changed', null, '']], $this->events());
    }

    public function testOverflowClosesTheSession(): void {
        $session = $this->server();
        $outbox = new DeviceOutbox($session, maxBytes: 10_000);
        $this->serverEnd->stuck = true;

        $sent = 0;
        while ($outbox->send(['chat' => 'ws:c1', 'seq' => $sent + 1, 'type' => 'message', 'payload' => ['id' => 'm', 'text' => str_repeat('x', 1000)]])) {
            $sent++;
            self::assertLessThan(20, $sent, 'the bound holds');
        }

        self::assertGreaterThan(5, $sent);
        self::assertTrue($session->isClosed());
        self::assertFalse($outbox->send(self::delta(99, 'late')), 'a closed outbox takes nothing');
    }

    public function testCloseDropsPendingDeltasAndTheTimer(): void {
        $outbox = new DeviceOutbox($this->server());
        $outbox->send(self::delta(1, 'a'));

        $outbox->close();
        delay(0.1);

        self::assertSame([], $this->heard);
    }
}
