<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Amp\Future;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Device\DeviceKey;
use Mercurius\Device\Handshake;
use Mercurius\Device\LinkParams;
use Mercurius\Device\Session;
use OpenCCK\App\Machine\DeviceChat;
use OpenCCK\App\Machine\DeviceEndpoint;
use OpenCCK\App\Machine\EnrollCode;
use OpenCCK\App\Machine\HandshakeLimiter;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\MemoryDeviceTransport;
use Psr\Log\NullLogger;

use function Amp\async;

/**
 * The entrance of machines: who gets in, who waits for the owner, who is refused — and that nothing but the
 * handshake is read before "ready".
 *
 * spec: brief/connections.md#регистрация-машины
 */
final class DeviceEntranceTest extends AsyncTestCase {
    private const AUDIENCE = 'https://agent.example';
    private const AGENT_OWNER = 1;
    private const MEMBER = 2;

    private static ?DeviceKey $server = null;
    private InMemoryMachineRepository $repo;
    private EnrollCode $codes;
    private MachineHub $hub;
    /** @var list<Machine> */
    private array $pending = [];
    /** @var list<Machine> */
    private array $connected = [];
    /** the news of a new machine fail, as a database or a messenger can */
    private bool $newsFail = false;

    private static function server(): DeviceKey {
        return self::$server ??= DeviceKey::generate();
    }

    protected function setUp(): void {
        parent::setUp();
        $this->repo = new InMemoryMachineRepository();
        $this->codes = new EnrollCode($this->repo);
        $this->hub = new MachineHub();
        $this->pending = [];
        $this->connected = [];
    }

    /** whether the entrance serves desktop clients */
    private bool $servesChat = true;

    private function entrance(): DeviceEndpoint {
        return new DeviceEndpoint(
            $this->repo,
            $this->codes,
            $this->hub,
            self::server(),
            self::AUDIENCE,
            new LinkParams(),
            static fn(int $member): bool => $member === self::AGENT_OWNER,
            function (Machine $m): void {
                $this->pending[] = $m;
            },
            function (Machine $m): void {
                if ($this->newsFail) {
                    throw new \RuntimeException('news failed');
                }
                $this->connected[] = $m;
            },
            new NullLogger(),
            stepTimeout: 0.5,
            probeTimeout: 0.1,
            chat: $this->servesChat ? new DeviceChat(new InMemoryMemberRepository(), $this->repo, new NullLogger()) : null,
        );
    }

    /**
     * A fake device: hello, check the challenge, sign, read the outcome.
     *
     * @param array<string, mixed> $override
     * @return array{array<string, mixed>, Future<mixed>, MemoryDeviceTransport} [the outcome, the entrance, the device side]
     */
    private function connect(DeviceKey $key, array $override = [], ?string $audience = null): array {
        [$entranceSide, $device] = MemoryDeviceTransport::pair();
        $admitted = async(fn() => $this->entrance()->admit($entranceSide, '203.0.113.7'));
        $nonce = base64_encode(random_bytes(32));
        $device->sendText(json_encode($override + [
            'type' => 'hello', 'protocol' => ['min' => 1, 'max' => 1], 'client' => 'mercurius-connect/test', 'role' => 'machine',
            'key' => $key->publicKey, 'nonce' => $nonce, 'info' => ['os' => 'linux', 'arch' => 'amd64', 'host' => 'box', 'user' => 'me'], 'capabilities' => [],
        ], JSON_THROW_ON_ERROR));
        $challenge = self::decode($device->text());
        if (($challenge['type'] ?? null) !== 'challenge') {
            return [$challenge, $admitted, $device];
        }
        self::assertIsString($challenge['nonce']);
        self::assertIsString($challenge['key']);
        self::assertIsString($challenge['signature']);
        self::assertTrue(DeviceKey::verify($challenge['key'], Handshake::serverData(self::AUDIENCE, $nonce, $challenge['nonce'], $key->fingerprint()), $challenge['signature']));
        $sig = $key->sign(Handshake::clientData($audience ?? self::AUDIENCE, $challenge['nonce'], $nonce, self::server()->fingerprint()));
        $device->sendText(json_encode(['type' => 'auth', 'signature' => $sig], JSON_THROW_ON_ERROR));
        return [self::decode($device->text()), $admitted, $device];
    }

    /** @param Future<mixed> $admitted */
    private static function machine(Future $admitted): Machine {
        $result = $admitted->await();
        self::assertIsArray($result);
        $m = $result[0] ?? null;
        self::assertInstanceOf(Machine::class, $m);
        return $m;
    }

    /** @return array<string, mixed> */
    private static function decode(string $json): array {
        $v = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($v);
        /** @var array<string, mixed> $v */
        return $v;
    }

    public function testTheAgentOwnersCodeLetsTheMachineInAtOnce(): void {
        $code = $this->codes->issue(self::AGENT_OWNER, null, 'chat-1', null);
        [$out, $admitted] = $this->connect(DeviceKey::generate(), ['enroll' => $code]);

        self::assertSame('ready', $out['type']);
        self::assertSame('active', $out['status']);
        $m = self::machine($admitted);
        self::assertSame(Machine::ACTIVE, $m->status);
        self::assertSame('box', $m->name);
        self::assertSame([], $this->pending);
        self::assertCount(1, $this->connected);
        self::assertTrue($this->hub->online($m->id));
    }

    public function testADesktopCodeLetsTheDesktopIn(): void {
        $code = $this->codes->issue(self::AGENT_OWNER, null, 'ws:p1', null, Machine::TYPE_CHAT);
        [$out, $admitted] = $this->connect(DeviceKey::generate(), ['role' => 'chat', 'enroll' => $code, 'client' => 'mercurius-desktop/0.1.0']);

        self::assertSame('ready', $out['type']);
        self::assertSame('active', $out['status']);
        $m = self::machine($admitted);
        self::assertSame([Machine::TYPE_CHAT, Machine::ACTIVE, self::AGENT_OWNER], [$m->type, $m->status, $m->memberId]);
        self::assertSame([], $this->pending);
        self::assertSame([$m->id], $this->hub->onlineIds());
        self::assertSame([], $this->hub->onlineMachineIds(), 'a desktop does not switch on the machine tools');
    }

    public function testAMembersOwnDesktopWaitsForTheAgentOwner(): void {
        $key = DeviceKey::generate();
        $code = $this->codes->issue(self::MEMBER, null, 'ws:p2', null, Machine::TYPE_CHAT, $key->fingerprint(), 'miniapp');
        [$out, $admitted] = $this->connect($key, ['role' => 'chat', 'enroll' => $code]);

        self::assertSame(['ready', 'pending'], [$out['type'], $out['status'] ?? null]);
        self::assertSame(Machine::PENDING, self::machine($admitted)->status);
        self::assertCount(1, $this->pending, 'the owner gets a card');
    }

    public function testACodeBoundToAnotherKeyDoesNotLetThisOneIn(): void {
        $code = $this->codes->issue(self::AGENT_OWNER, null, 'ws:p1', null, Machine::TYPE_CHAT, DeviceKey::generate()->fingerprint(), 'miniapp');
        [$out] = $this->connect(DeviceKey::generate(), ['role' => 'chat', 'enroll' => $code]);
        self::assertSame('enroll', $out['code']);
    }

    public function testWithoutTheChatServiceADesktopIsRefused(): void {
        $this->servesChat = false;
        [$out] = $this->connect(DeviceKey::generate(), ['role' => 'chat', 'enroll' => $this->codes->issue(self::AGENT_OWNER, null, 'ws:p1', null, Machine::TYPE_CHAT)]);
        self::assertSame('role', $out['code']);
    }

    public function testAMembersCodeWaitsForTheAgentOwner(): void {
        $code = $this->codes->issue(self::MEMBER, 10, 'chat-2', '5');
        [$out, $admitted] = $this->connect(DeviceKey::generate(), ['enroll' => $code]);

        self::assertSame('ready', $out['type']);
        self::assertSame('pending', $out['status']);
        $m = self::machine($admitted);
        self::assertSame([Machine::PENDING, 10, 'chat-2', '5'], [$m->status, $m->projectId, $m->chatId, $m->threadId]);
        self::assertCount(1, $this->pending);
    }

    public function testACodeServesOneKeyOnly(): void {
        $code = $this->codes->issue(self::AGENT_OWNER, null, 'chat-1', null);
        $this->connect(DeviceKey::generate(), ['enroll' => $code]);
        [$out] = $this->connect(DeviceKey::generate(), ['enroll' => $code]);

        self::assertSame(['denied', 'enroll'], [$out['type'], $out['code']]);
    }

    /** A failure after the machine took its place frees the place: otherwise it is "already connected" until a restart. */
    public function testAFailureAfterAttachFreesThePlace(): void {
        $key = DeviceKey::generate();
        $code = $this->codes->issue(self::AGENT_OWNER, null, 'chat-1', null);
        $this->newsFail = true;
        [, $first] = $this->connect($key, ['enroll' => $code]);
        try {
            $first->await();
        } catch (\RuntimeException) {
            // the failure may travel on; the place must be free either way
        }
        $m = $this->repo->byFingerprint($key->fingerprint());
        self::assertNotNull($m);
        self::assertFalse($this->hub->online($m->id));

        $this->newsFail = false;
        [$out] = $this->connect($key);
        self::assertSame('ready', $out['type']);
    }

    public function testAKnownKeyComesBackWithoutACode(): void {
        $key = DeviceKey::generate();
        $code = $this->codes->issue(self::AGENT_OWNER, null, 'chat-1', null);
        [, $first] = $this->connect($key, ['enroll' => $code]);
        $this->hub->close(self::machine($first)->id);

        [$out] = $this->connect($key);
        self::assertSame(['ready', 'active'], [$out['type'], $out['status']]);
    }

    /** spec: brief/connections.md#рабочий-каталог-машины — every handshake brings the folders, the last ones count */
    public function testTheFoldersOfEveryHandshakeAreKept(): void {
        $key = DeviceKey::generate();
        $code = $this->codes->issue(self::AGENT_OWNER, null, 'chat-1', null);
        [, $first] = $this->connect($key, ['enroll' => $code, 'dir' => '/home/me/work', 'projects' => ['5' => '/home/me/game']]);
        $id = self::machine($first)->id;
        $kept = $this->repo->byId($id);
        self::assertNotNull($kept);
        self::assertSame('/home/me/work', $kept->workingFolder);
        self::assertSame([5 => '/home/me/game'], $kept->projectFolders);
        $this->hub->close($id);

        $this->connect($key, ['dir' => '/srv']);
        $kept = $this->repo->byId($id);
        self::assertNotNull($kept);
        self::assertSame('/srv', $kept->workingFolder);
        self::assertSame([], $kept->projectFolders, 'a folder the client no longer names is gone');
    }

    /** spec: brief/connections.md#связь-и-разрывы — a page opened anew: what is left of its old connection gives way */
    public function testADeviceThatComesBackTakesThePlaceOfItsDeadConnectionAndNotOfALiveOne(): void {
        $key = DeviceKey::generate();
        [, $admitted, $device] = $this->connect($key, ['enroll' => $this->codes->issue(self::AGENT_OWNER, null, 'chat-1', null)]);
        $old = $this->hub->session(self::machine($admitted)->id);
        self::assertNotNull($old);
        async(static fn() => $old->run())->ignore();
        $alive = new Session($device, new LinkParams(), static function (): never {
            throw new \Mercurius\Device\MethodNotFound();
        });
        async(static fn() => $alive->run())->ignore();
        [$out] = $this->connect($key);
        self::assertSame('linked', $out['code'], 'a second tab does not push the first one out');
        self::assertFalse($old->isClosed());

        $key = DeviceKey::generate();
        [, $admitted] = $this->connect($key, ['enroll' => $this->codes->issue(self::AGENT_OWNER, null, 'chat-1', null)]);
        $id = self::machine($admitted)->id;
        $old = $this->hub->session($id);
        self::assertNotNull($old);
        async(static fn() => $old->run())->ignore();
        // the timer of a cancellation alone does not keep the loop of a test alive
        $alive = \Revolt\EventLoop::delay(5, static fn() => null);
        [$out, $again] = $this->connect($key);
        \Revolt\EventLoop::cancel($alive);
        self::assertSame('ready', $out['type'], 'nobody answers on the old one');
        self::assertTrue($old->isClosed());
        self::assertSame($id, self::machine($again)->id);
        self::assertNotSame($old, $this->hub->session($id));
        self::assertTrue($this->hub->online($id));
    }

    /**
     * spec: brief/connections.md#связь-и-разрывы — two tabs of the web app share one key: the second one comes in next to
     * the first instead of the two pushing each other out; a revoke closes both
     */
    public function testSecondTabOfAChatClientComesInNextToTheFirst(): void {
        $key = DeviceKey::generate();
        [, $admitted, $device] = $this->connect($key, ['role' => 'chat', 'enroll' => $this->codes->issue(self::AGENT_OWNER, null, 'ws:p1', null, Machine::TYPE_CHAT), 'client' => 'mercurius-web/0.2.0']);
        $id = self::machine($admitted)->id;
        $first = $this->hub->session($id);
        self::assertNotNull($first);
        async(static fn() => $first->run())->ignore();
        $alive = new Session($device, new LinkParams(), static function (): never {
            throw new \Mercurius\Device\MethodNotFound();
        });
        async(static fn() => $alive->run())->ignore();

        [$out, $second] = $this->connect($key, ['role' => 'chat', 'client' => 'mercurius-web/0.2.0']);

        self::assertSame('ready', $out['type'], 'a second tab is let in');
        self::assertSame($id, self::machine($second)->id);
        self::assertFalse($first->isClosed(), 'and the first one stays');
        self::assertTrue($this->hub->online($id));
        $this->hub->close($id);
        self::assertTrue($first->isClosed());
        self::assertFalse($this->hub->online($id), 'a revoke closes every tab');
    }

    public function testRefusals(): void {
        [$out] = $this->connect(DeviceKey::generate());
        self::assertSame('enroll', $out['code'], 'an unknown key without a code');

        $key = DeviceKey::generate();
        $code = $this->codes->issue(self::AGENT_OWNER, null, 'chat-1', null);
        [, $admitted] = $this->connect($key, ['enroll' => $code]);
        $m = self::machine($admitted);
        $this->repo->setStatus($m->id, Machine::REVOKED);
        $this->hub->close($m->id);
        [$out] = $this->connect($key);
        self::assertSame('revoked', $out['code']);

        [$out] = $this->connect(DeviceKey::generate(), ['role' => 'chat', 'enroll' => $this->codes->issue(self::AGENT_OWNER, null, 'c', null)]);
        self::assertSame('enroll', $out['code'], 'a machine code does not let a desktop in');
        [$out] = $this->connect(DeviceKey::generate(), ['enroll' => $this->codes->issue(self::AGENT_OWNER, null, 'c', null, Machine::TYPE_CHAT)]);
        self::assertSame('enroll', $out['code'], 'a desktop code does not let a machine in');

        [$out] = $this->connect(DeviceKey::generate(), ['enroll' => $this->codes->issue(self::AGENT_OWNER, null, 'c', null)], 'https://other.example');
        self::assertSame('auth', $out['code'], 'a signature for another server');
    }

    public function testPendingMachinesOfAMemberAreCapped(): void {
        for ($i = 0; $i < DeviceEndpoint::MAX_PENDING; $i++) {
            $this->repo->add(self::MEMBER, null, 'm' . $i, Machine::TYPE_MACHINE, 'SHA256:' . bin2hex(random_bytes(32)), 'k', ['os' => '', 'arch' => '', 'host' => '', 'user' => ''], Machine::PENDING, 'c', null);
        }
        $code = $this->codes->issue(self::MEMBER, null, 'c', null);
        [$out] = $this->connect(DeviceKey::generate(), ['enroll' => $code]);

        self::assertSame('pending_limit', $out['code']);
        // the refusal does not burn the code: once the owner decided one machine, the same code lets a new one in
        $waiting = array_values(array_filter($this->repo->live(), static fn(Machine $m): bool => $m->status === Machine::PENDING));
        $this->repo->setStatus($waiting[0]->id, Machine::REVOKED);
        [$again] = $this->connect(DeviceKey::generate(), ['enroll' => $code]);
        self::assertSame('ready', $again['type'], json_encode($again, JSON_THROW_ON_ERROR));
    }

    public function testAnOversizedHelloClosesWithoutParsing(): void {
        [$entranceSide, $device] = MemoryDeviceTransport::pair();
        $admitted = async(fn() => $this->entrance()->admit($entranceSide, '203.0.113.7'));
        $device->sendText(str_repeat('x', Handshake::MAX_MESSAGE + 1));

        self::assertNull($admitted->await());
        self::assertSame(4002, $device->code);
    }

    public function testABinaryMessageBeforeReadyIsRefused(): void {
        [$entranceSide, $device] = MemoryDeviceTransport::pair();
        $admitted = async(fn() => $this->entrance()->admit($entranceSide, '203.0.113.7'));
        $device->sendBinary("\x01\x00\x00\x00\x00\x01x");

        self::assertNull($admitted->await());
        self::assertSame(4002, $device->code);
    }

    public function testSilenceEndsTheHandshake(): void {
        [$entranceSide] = MemoryDeviceTransport::pair();
        // a timeout does not hold the event loop; the server always has other work, the test holds it here
        async(static fn() => \Amp\delay(1))->ignore();

        self::assertNull($this->entrance()->admit($entranceSide, '203.0.113.7'));
        self::assertTrue($entranceSide->isClosed());
    }

    public function testHandshakesAreLimitedPerAddressAndInTotal(): void {
        $limiter = new HandshakeLimiter(total: 3, perAddress: 2);
        self::assertTrue($limiter->acquire('a'));
        self::assertTrue($limiter->acquire('a'));
        self::assertFalse($limiter->acquire('a'), 'the third from one address');
        self::assertTrue($limiter->acquire('b'));
        self::assertFalse($limiter->acquire('c'), 'over the total');
        $limiter->release('a');
        self::assertTrue($limiter->acquire('c'));
    }
}
