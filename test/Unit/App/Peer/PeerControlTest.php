<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer;

use Mercurius\Device\MethodNotFound;
use Mercurius\Device\RpcError;
use OpenCCK\App\Api\CapabilityGroups;
use OpenCCK\App\Peer\PeerControl;
use OpenCCK\App\Peer\PeerControlRefused;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A peer calls the methods of the client app with its own rights: only those of the list, under its own number instead
 * of a device, with texts masked for agents and files over the connection it has.
 *
 * spec: brief/network.md#управление-по-a2a
 */
final class PeerControlTest extends TestCase {
    private Member $agent;
    /** @var list<array{int, int, string, array<array-key, mixed>}> */
    private array $calls = [];
    private bool $browser = true;
    private float $now = 1000.0;

    protected function setUp(): void {
        $this->agent = (new InMemoryMemberRepository())->createAgent('beta', \OpenCCK\Domain\Entity\Role::user());
    }

    /** @param \Closure(string, array<array-key, mixed>): mixed $answer */
    private function control(\Closure $answer): PeerControl {
        return new PeerControl(
            function (Member $m, int $device, string $method, array $params) use ($answer): mixed {
                $this->calls[] = [$m->id, $device, $method, $params];
                return $answer($method, $params);
            },
            new CapabilityGroups(['browser' => fn(): bool => $this->browser, 'files' => static fn(): bool => true]),
            new NullLogger(),
            now: fn(): float => $this->now,
        );
    }

    public function testACallGoesToTheProtocolUnderTheNumberOfTheAgent(): void {
        $control = $this->control(static fn(): array => ['items' => []]);

        self::assertSame(['items' => []], $control->call($this->agent, 'jobs.list', ['context' => 'project:3']));
        self::assertSame([[$this->agent->id, PeerControl::deviceOf($this->agent->id), 'jobs.list', ['context' => 'project:3']]], $this->calls);
        self::assertLessThan(0, PeerControl::deviceOf($this->agent->id), 'no machine has this number');
        self::assertSame($this->agent->id, PeerControl::memberOf(PeerControl::deviceOf($this->agent->id)));
        self::assertNull(PeerControl::memberOf(7));
    }

    /** What gives a way in as the agent, spends money or belongs to the look of the app is not for peers. */
    public function testMethodsOutOfTheListAreRefusedBeforeTheProtocol(): void {
        $control = $this->control(static fn(): array => []);
        foreach (['devices.invite', 'devices.list', 'machines.code', 'layout.put', 'chat.submit', 'chat.suggest', 'speech.text', 'conversation.open', 'projects.delete', 'chats.delete', 'chats.share', 'app.hello', 'no.such'] as $method) {
            try {
                $control->call($this->agent, $method, []);
                self::fail($method);
            } catch (PeerControlRefused $e) {
                self::assertSame(PeerControl::ERR_METHOD, $e->rpcCode, $method);
            }
        }
        self::assertSame([], $this->calls);
    }

    /** A method the app gets later is not open to peers by itself: every one is either in the list or named here. */
    public function testEveryMethodOfTheAppIsDecided(): void {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/App/Api/AppProtocol.php');
        $table = substr($source, (int) strpos($source, 'return match ($method) {'), 12_000);
        $table = substr($table, 0, (int) strpos($table, 'default => throw'));
        preg_match_all("~'([a-z]+(?:\\.[a-zA-Z]+)+)'~", $table, $found);
        $undecided = array_diff(array_unique($found[1]), array_keys(PeerControl::METHODS), PeerControl::CLOSED);
        self::assertSame([], array_values($undecided));
        self::assertSame([], array_values(array_intersect(array_keys(PeerControl::METHODS), PeerControl::CLOSED)));
        self::assertGreaterThan(80, count(array_unique($found[1])));
    }

    public function testTextsGoMaskedAndNumbersOfThingsStay(): void {
        $control = $this->control(static fn(string $m): array => ['items' => [[
            'id' => 'anna@example.com', 'text' => 'пиши anna@example.com', 'sub' => (object) ['log' => 'звони +79991234567', 'n' => 5],
        ]]]);
        /** @var mixed $got */
        $got = json_decode(json_encode($control->call($this->agent, 'jobs.list', []), JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(['items' => [['id' => 'anna@example.com', 'text' => 'пиши [email]', 'sub' => ['log' => 'звони [phone]', 'n' => 5]]]], $got);

        // the content of files is as for a person
        self::assertStringContainsString('anna@example.com', json_encode($control->call($this->agent, 'git.diff', []), JSON_THROW_ON_ERROR));
    }

    public function testARefusalOfTheProtocolKeepsItsCode(): void {
        $control = $this->control(static function (string $m): never {
            throw $m === 'jobs.list' ? new RpcError('not_found', -32004) : new MethodNotFound();
        });
        foreach (['jobs.list' => -32004, 'jobs.runs' => PeerControl::ERR_METHOD] as $method => $code) {
            try {
                $control->call($this->agent, $method, []);
                self::fail($method);
            } catch (PeerControlRefused $e) {
                self::assertSame($code, $e->rpcCode);
            }
        }
    }

    public function testCallsHaveABoundOfTheirOwn(): void {
        $control = $this->control(static fn(): array => []);
        for ($i = 0; $i < PeerControl::RATE; $i++) {
            $control->call($this->agent, 'jobs.list', []);
        }
        try {
            $control->call($this->agent, 'jobs.list', []);
            self::fail('past the bound');
        } catch (PeerControlRefused $e) {
            self::assertSame(PeerControl::ERR_RATE, $e->rpcCode);
        }
        $this->now += 61.0;
        self::assertSame([], $control->call($this->agent, 'jobs.list', []));
    }

    public function testTheCardNamesTheGroupsThatWork(): void {
        $control = $this->control(static fn(): array => []);
        self::assertContains('browser', $control->groups($this->agent));
        $this->browser = false;
        self::assertNotContains('browser', $control->groups($this->agent));
        self::assertNotContains('daemons', $control->groups($this->agent));
        self::assertContains('jobs', $control->groups($this->agent));
    }

    public function testAFileComesAndGoesByItsAddress(): void {
        $control = $this->control(static fn(): array => ['url' => '/api/app/files/TICKET']);
        /** @var list<array{string, string}> $put */
        $put = [];
        $control->useFiles(
            static fn(string $ticket): ?array => $ticket === 'TICKET' ? ['name' => 'a.txt', 'mediaType' => 'text/plain', 'bytes' => 'abc'] : null,
            static function (string $ticket, string $bytes) use (&$put): int {
                $put[] = [$ticket, $bytes];
                return 204;
            },
        );
        self::assertSame(['filename' => 'a.txt', 'mediaType' => 'text/plain', 'size' => 3, 'raw' => 'YWJj'], $control->call($this->agent, 'file.take', ['url' => '/api/app/files/TICKET']));
        self::assertSame(['ok' => true], $control->call($this->agent, 'file.give', ['url' => '/api/app/files/TICKET', 'raw' => 'YWJj']));
        self::assertSame([['TICKET', 'abc']], $put);
        foreach ([['file.take', ['url' => '/api/app/files/OTHER']], ['file.take', ['url' => '/etc/passwd']], ['file.give', ['url' => '/api/app/files/TICKET', 'raw' => '***']]] as [$method, $params]) {
            try {
                $control->call($this->agent, $method, $params);
                self::fail($method);
            } catch (PeerControlRefused $e) {
                self::assertNotSame(0, $e->rpcCode);
            }
        }
    }
}
