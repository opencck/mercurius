<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Device\LinkParams;
use Mercurius\Device\MethodNotFound;
use Mercurius\Device\RpcError;
use Mercurius\Device\Session;
use Mercurius\Device\Stream;
use OpenCCK\App\Api\AppChatError;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Machine\MachineWatch;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\InMemoryCommandAuditRepository;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMachineWatcherRepository;
use OpenCCK\Test\Support\MemoryDeviceTransport;

use function Amp\async;
use function Amp\delay;

/**
 * spec: brief/connections.md#живой-экран-и-звук — who looks at a machine live, by whose word, and when it ends
 */
final class MachineWatchTest extends AsyncTestCase {
    private const JPEG = "\xff\xd8picture";
    private const INFO = ['os' => 'windows', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'r'];

    private InMemoryMachineRepository $machines;
    private InMemoryCommandAuditRepository $audit;
    private MachineWatch $watch;
    private Machine $desk;
    private Member $agentOwner;
    private Member $holder;
    private Member $writer;
    private Member $stranger;
    private float $now = 1000.0;
    /** @var array<int, true> who writes in the project 30 */
    private array $writers = [5 => true, 7 => true];
    /** @var list<string> */
    private array $cards = [];
    /** @var list<string> */
    private array $told = [];
    /** @var list<array<array-key, mixed>> what the machine was asked */
    private array $asked = [];
    /** @var list<Stream> the ends of the machine */
    private array $streams = [];
    private ?Session $device = null;
    /** @var (\Closure(): void)|null what happens while the machine answers */
    private ?\Closure $onAsked = null;

    protected function setUp(): void {
        parent::setUp();
        $this->machines = new InMemoryMachineRepository();
        $this->audit = new InMemoryCommandAuditRepository();
        $this->agentOwner = new Member(1, MemberType::Human, Role::admin(), 'Owner');
        $this->holder = new Member(5, MemberType::Human, Role::user(), 'Roman');
        $this->writer = new Member(7, MemberType::Human, Role::user(), 'Vera');
        $this->stranger = new Member(9, MemberType::Human, Role::user(), 'Else');
        $people = [1 => $this->agentOwner, 5 => $this->holder, 7 => $this->writer, 9 => $this->stranger];
        $desk = $this->machines->add(5, null, 'desk', Machine::TYPE_MACHINE, 'SHA256:' . str_repeat('a', 64), 'k', self::INFO, Machine::ACTIVE, '5', null);
        $this->machines->seen($desk->id, 'c', self::INFO, ['watch', 'listen:mic', 'listen:system', 'listen:both'], 'C:\\work', [30 => 'D:\\game']);
        $this->desk = $this->machines->byId($desk->id) ?? self::fail();
        $hub = new MachineHub();
        $this->watch = new MachineWatch($this->machines, $hub, new InMemoryMachineWatcherRepository(), $this->audit,
            fn(int $m, int $p): bool => $p === 30 && isset($this->writers[$m]),
            static fn(int $id): ?Member => $people[$id] ?? null,
            fn(): float => $this->now);
        $this->watch->useHolder(function (Machine $m, Member $who, string $kind, ?int $project): bool {
            $this->cards[] = $who->id . ':' . $kind . ':' . (string) $project;
            return true;
        }, function (Machine $m, Member $who, string $kind): void {
            $this->told[] = $who->id . ':' . $kind;
        });
        [$server, $device] = MemoryDeviceTransport::pair();
        $session = new Session($server, new LinkParams(), $this->watch->handler($this->desk, static fn(string $method, mixed $params, Session $s): mixed => null));
        $this->device = new Session($device, new LinkParams(), function (string $method, mixed $params, Session $s): mixed {
            self::assertIsArray($params);
            $this->asked[] = [$method] + $params;
            if ($method === 'watch.displays') {
                return ['displays' => [['n' => 1, 'w' => 1920, 'h' => 1080, 'primary' => true], ['n' => 2, 'w' => 800, 'h' => 600, 'primary' => false], 'junk']];
            }
            /** @var mixed $stream */
            $stream = $params['stream'] ?? null;
            if (!in_array($method, ['watch.screen', 'watch.audio'], true) || !is_int($stream)) {
                throw new MethodNotFound();
            }
            $this->streams[] = $s->openStream($stream);
            if ($this->onAsked !== null) {
                ($this->onAsked)();
            }
            return [];
        });
        async($session->run(...))->ignore();
        async($this->device->run(...))->ignore();
        $hub->attach($this->desk->id, $session);
    }

    private static function frame(string $jpeg = self::JPEG, int $w = 160, int $h = 90): string {
        return pack('N', 4 + strlen($jpeg)) . pack('n2', $w, $h) . $jpeg;
    }

    private function live(Member $m, int $device = 100, string $kind = MachineWatch::SCREEN, string $target = '1', ?int $project = null): string {
        $got = $this->watch->open($m, $device, $this->desk->id, $project, $kind, $target);
        return $got['watch'] ?? self::fail('no view');
    }

    private function refused(\Closure $do, string $reason = AppChatError::NOT_FOUND): void {
        try {
            $do();
            self::fail('allowed');
        } catch (AppChatError $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    public function testTheHolderSeesTheChosenScreenAndTheLastPicture(): void {
        self::assertSame([1, 2], array_column($this->watch->displays($this->holder, $this->desk->id, null)['displays'], 'n'));
        $id = $this->live($this->holder, target: '2');
        self::assertSame(['Roman (#5)', 2], [$this->asked[1]['viewer'] ?? null, $this->asked[1]['display'] ?? null]);
        // two pictures in odd pieces: the device gets the last one
        $bytes = self::frame("\xff\xd8old") . self::frame();
        $this->streams[0]->write(substr($bytes, 0, 5));
        $this->streams[0]->write(substr($bytes, 5));
        delay(0.02);
        $got = $this->watch->next($this->holder, 100, $id, 0);
        self::assertSame([2, 160, 90, base64_encode(self::JPEG)], [$got['seq'] ?? null, $got['w'] ?? null, $got['h'] ?? null, $got['jpeg'] ?? null]);
        // the next ask waits for the next picture
        $wait = async(fn(): mixed => $this->watch->next($this->holder, 100, $id, 2)['seq'] ?? null);
        delay(0.02);
        self::assertFalse($wait->isComplete());
        $this->streams[0]->write(self::frame());
        self::assertSame(3, $wait->await());
        self::assertSame([], $this->told, 'nobody is told of their own look');
        $this->refused(fn() => $this->watch->next($this->holder, 101, $id, 0));
        $this->refused(fn() => $this->watch->next($this->agentOwner, 100, $id, 0));
        $this->watch->close($this->holder, 100, $id);
        self::assertSame(['start', 'done'], array_column($this->audit->records, 'event'));
        self::assertSame(['watch screen 2', 'machine:' . $this->desk->id], [$this->audit->records[0]['command'], $this->audit->records[0]['server']]);
    }

    public function testTheOwnerOfTheAgentLooksAtOnceAndTheHolderIsTold(): void {
        $this->live($this->agentOwner);
        $this->live($this->agentOwner);
        self::assertSame([[], ['1:screen']], [$this->cards, $this->told], 'told once in a while, not at every start');
        $this->live($this->agentOwner, 100, MachineWatch::AUDIO, 'both');
        self::assertSame(['1:screen', '1:audio'], $this->told);
    }

    public function testAWriterOfTheProjectAsksTheHolder(): void {
        $open = fn(): array => $this->watch->open($this->writer, 200, $this->desk->id, 30, MachineWatch::SCREEN, '1');
        self::assertSame(['asked', 'asked'], [$open()['state'], $open()['state']]);
        self::assertSame(['7:screen:30'], $this->cards, 'one card while it waits');
        self::assertTrue($this->watch->decide($this->desk, 7, MachineWatch::SCREEN, 'once'));
        self::assertFalse($this->watch->decide($this->desk, 7, MachineWatch::SCREEN, 'always'), 'decided already');
        self::assertSame('live', $open()['state']);
        self::assertSame('asked', $open()['state'], 'one «yes» is one start');
        $this->watch->decide($this->desk, 7, MachineWatch::SCREEN, 'always');
        self::assertSame(['live', 'live'], [$open()['state'], $open()['state']]);
        self::assertSame('asked', $this->watch->open($this->writer, 200, $this->desk->id, 30, MachineWatch::AUDIO, 'mic')['state'], 'the screen is not the sound');
        $this->watch->decide($this->desk, 7, MachineWatch::AUDIO, 'never');
        $this->refused(fn() => $this->watch->open($this->writer, 200, $this->desk->id, 30, MachineWatch::AUDIO, 'mic'), AppChatError::FORBIDDEN);
        self::assertSame([['member' => 7, 'kind' => 'screen', 'decision' => 'always'], ['member' => 7, 'kind' => 'audio', 'decision' => 'never']], $this->watch->watchers($this->desk));
    }

    public function testAWordTakenBackWhileTheMachineAnswersEndsTheStart(): void {
        $open = fn(): array => $this->watch->open($this->writer, 200, $this->desk->id, 30, MachineWatch::SCREEN, '1');
        $open();
        $this->watch->decide($this->desk, 7, MachineWatch::SCREEN, 'always');
        self::assertCount(2, $this->watch->displays($this->writer, $this->desk->id, 30)['displays']);
        $this->onAsked = function (): void {
            $this->watch->forget($this->holder, $this->desk->id, 7, MachineWatch::SCREEN);
        };
        $this->refused($open, AppChatError::FORBIDDEN);
        self::assertSame(0, $this->watch->count());
        self::assertSame([], $this->watch->displays($this->writer, $this->desk->id, 30)['displays'], 'the monitors are not told without a word');
    }

    public function testNobodyElseLooks(): void {
        $this->refused(fn() => $this->watch->open($this->writer, 200, $this->desk->id, null, MachineWatch::SCREEN, '1'));
        $this->refused(fn() => $this->watch->open($this->stranger, 200, $this->desk->id, 30, MachineWatch::SCREEN, '1'));
        unset($this->writers[5]);
        $this->refused(fn() => $this->watch->open($this->writer, 200, $this->desk->id, 30, MachineWatch::SCREEN, '1'));
        $this->refused(fn() => $this->watch->open($this->holder, 100, $this->desk->id, null, MachineWatch::AUDIO, 'phone'));
        self::assertSame([[], []], [$this->cards, $this->asked]);
        $this->audit->broken = true;
        $this->expectException(\RuntimeException::class);
        $this->watch->open($this->holder, 100, $this->desk->id, null, MachineWatch::SCREEN, '1');
    }

    public function testARightLostEndsTheView(): void {
        $this->watch->open($this->writer, 200, $this->desk->id, 30, MachineWatch::SCREEN, '1');
        $this->watch->decide($this->desk, 7, MachineWatch::SCREEN, 'always');
        $id = $this->live($this->writer, 200, project: 30);
        $this->now += 15.0;
        // the device goes on asking, the right is gone
        $wait = async(fn(): array => $this->watch->next($this->writer, 200, $id, 0));
        delay(0.01);
        unset($this->writers[7]);
        $this->now += 16.0;
        $this->watch->sweep();
        self::assertSame(['ended' => 'right'], $wait->await());
        self::assertSame(0, $this->watch->count());
    }

    public function testTheHolderTakesTheirWordBack(): void {
        $this->watch->open($this->writer, 200, $this->desk->id, 30, MachineWatch::SCREEN, '1');
        $this->watch->decide($this->desk, 7, MachineWatch::SCREEN, 'always');
        $id = $this->live($this->writer, 200, project: 30);
        self::assertFalse($this->watch->forget($this->writer, $this->desk->id, 7, MachineWatch::SCREEN));
        self::assertTrue($this->watch->forget($this->holder, $this->desk->id, 7, MachineWatch::SCREEN));
        self::assertSame(['ended' => 'right'], $this->watch->next($this->writer, 200, $id, 0));
    }

    public function testADisconnectedMachineAndAGoneDeviceEndTheView(): void {
        $id = $this->live($this->holder);
        $this->machines->setStatus($this->desk->id, Machine::REVOKED);
        $this->watch->changed($this->desk);
        self::assertSame(['ended' => 'right'], $this->watch->next($this->holder, 100, $id, 0));
        $this->refused(fn() => $this->watch->next($this->holder, 100, $id, 0));
    }

    public function testADeviceThatStoppedAskingIsGone(): void {
        $id = $this->live($this->holder);
        $this->now += 21.0;
        $this->watch->sweep();
        $this->refused(fn() => $this->watch->next($this->holder, 100, $id, 0));
        self::assertSame('done', $this->audit->records[1]['event'] ?? null);
    }

    public function testTheMachineEndsTheViewAndSaysWhy(): void {
        $id = $this->live($this->holder);
        $this->streams[0]->reset('ended');
        $this->device?->notify('watch.ended', ['stream' => $this->streams[0]->id, 'why' => 'stopped by the person on this machine']);
        self::assertSame(['ended' => 'machine: stopped by the person on this machine'], $this->watch->next($this->holder, 100, $id, 0));
    }

    public function testLiveSoundDoesNotLag(): void {
        $id = $this->live($this->holder, 100, MachineWatch::AUDIO, 'mic');
        $this->streams[0]->write(str_repeat("\x01\x00", 20_000));
        $this->streams[0]->write("\x02\x00");
        delay(0.05);
        /** @var mixed $pcm */
        $pcm = $this->watch->next($this->holder, 100, $id, 0)['pcm'] ?? null;
        $pcm = base64_decode(is_string($pcm) ? $pcm : '', true);
        self::assertIsString($pcm);
        self::assertSame([32_000, "\x02\x00"], [strlen($pcm), substr($pcm, -2)], 'the oldest is dropped');
    }

    public function testNoMoreThanThreeLookAtOneScreen(): void {
        foreach ([1, 2, 3] as $device) {
            $this->live($this->holder, $device);
        }
        $this->refused(fn() => $this->live($this->holder, 4), AppChatError::LIMIT);
        $this->live($this->holder, 3);
    }

    public function testAWrongFrameEndsTheView(): void {
        $id = $this->live($this->holder);
        $this->streams[0]->write(pack('N', 1 << 30));
        self::assertSame(['ended' => 'broken'], $this->watch->next($this->holder, 100, $id, 0));
    }
}
