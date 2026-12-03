<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Mcp\Http;

use Mercurius\Peer\Mcp\EventBuffer;
use Mercurius\Peer\Mcp\NetworkTools;
use OpenCCK\App\Mcp\Http\LocalLink;
use OpenCCK\App\Mcp\Http\McpSessions;
use OpenCCK\App\Peer\AgentListeners;
use OpenCCK\Test\Support\Json;
use PHPUnit\Framework\TestCase;

/**
 * Sessions of the entrance /mcp: each belongs to one agent and one key, hears the notifications of that key, and
 * closes after half an hour without requests.
 *
 * spec: brief/network.md#как-устроен-вход-mcp
 */
final class McpSessionsTest extends TestCase {
    private int $now = 1_000;
    private AgentListeners $listeners;
    private McpSessions $sessions;

    protected function setUp(): void {
        $this->listeners = new AgentListeners();
        $this->sessions = new McpSessions(
            static fn(int $principal, string $fingerprint, EventBuffer $events): NetworkTools => new NetworkTools(
                new LocalLink(static fn(array $r): array => [200, ['jsonrpc' => '2.0', 'id' => 1, 'result' => []]], static fn(string $id): ?array => null, static fn(): array => []),
                $events,
                static function (string $path): array {
                    throw new \RuntimeException('no files');
                },
                static fn(string $name, string $bytes): string => '',
                static function (float $seconds): void {},
            ),
            $this->listeners,
            fn(): int => $this->now,
        );
    }

    public function testASessionIsOnlyItsAgentsWithItsKey(): void {
        $id = $this->sessions->open(5, 'SHA256:aa');

        self::assertMatchesRegularExpression('~^[0-9a-f]{32}$~', $id);
        self::assertNotNull($this->sessions->tools($id, 5, 'SHA256:aa'));
        self::assertNull($this->sessions->tools($id, 6, 'SHA256:aa'), 'another agent');
        self::assertNull($this->sessions->tools($id, 5, 'SHA256:bb'), 'another key of the same agent');
        self::assertNull($this->sessions->tools('nope', 5, 'SHA256:aa'));
    }

    public function testASessionHearsTheNoticesOfItsKey(): void {
        $id = $this->sessions->open(5, 'SHA256:aa');
        $this->listeners->notify('SHA256:aa', 'ProjectEvent', ['text' => 'hi']);

        $events = $this->sessions->tools($id, 5, 'SHA256:aa')?->call('events', ['cursor' => 0]);

        self::assertStringContainsString('ProjectEvent', Json::text($events, 'content', 0, 'text'));
    }

    public function testHalfAnHourWithoutRequestsClosesASessionAndItsEars(): void {
        $id = $this->sessions->open(5, 'SHA256:aa');
        $this->now += 1700;
        self::assertNotNull($this->sessions->tools($id, 5, 'SHA256:aa'), 'a request keeps it open');
        $this->now += 1801;

        self::assertSame(1, $this->sessions->sweep());
        self::assertNull($this->sessions->tools($id, 5, 'SHA256:aa'));
        self::assertFalse($this->listeners->notify('SHA256:aa', 'ProjectEvent', []), 'nobody listens any more');
    }

    public function testAClosedSessionIsGone(): void {
        $id = $this->sessions->open(5, 'SHA256:aa');
        $this->sessions->close($id);

        self::assertNull($this->sessions->tools($id, 5, 'SHA256:aa'));
        self::assertFalse($this->listeners->notify('SHA256:aa', 'ProjectEvent', []));
    }

    public function testAKeyKeepsAtMostTenSessionsTheOldestGoFirst(): void {
        $first = $this->sessions->open(5, 'SHA256:aa');
        for ($i = 0; $i < 10; $i++) {
            $this->now++;
            $this->sessions->open(5, 'SHA256:aa');
        }

        self::assertNull($this->sessions->tools($first, 5, 'SHA256:aa'));
    }
}
