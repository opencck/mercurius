<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Device\LinkParams;
use Mercurius\Device\Session;
use OpenCCK\App\Agent\Tool\Machines\MachineAudioTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Machine\MachineAudio;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Machine\MachineTarget;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryCommandAuditRepository;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\MemoryDeviceTransport;
use Psr\Log\NullLogger;

use function Amp\async;

/**
 * spec: brief/connections.md#звук-с-машины — a recording of the microphone is the holder's card each time, comes as a
 *       checked WAV into the caller's own folder, and silence is named so
 */
final class MachineAudioToolTest extends AsyncTestCase {
    private InMemoryMachineRepository $machines;
    private InMemoryMemberRepository $members;
    private InMemoryCommandAuditRepository $audit;
    private MachineHub $hub;
    private FakeSandbox $sandbox;
    private MachineAudioTool $tool;
    private Member $agentOwner;
    /** @var list<array{string, mixed}> */
    private array $asked = [];
    /** the amplitude of the fake microphone; 0 — silence */
    private int $amplitude = 8000;
    /** a size the fake machine claims instead of the real one */
    private ?int $claim = null;

    protected function setUp(): void {
        parent::setUp();
        $this->machines = new InMemoryMachineRepository();
        $this->members = new InMemoryMemberRepository();
        $this->audit = new InMemoryCommandAuditRepository();
        $this->hub = new MachineHub();
        $this->sandbox = new FakeSandbox();
        $this->agentOwner = $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->tool = new MachineAudioTool(new MachineAudio($this->hub), new MachineTarget($this->machines, $this->hub), $this->machines, $this->hub, $this->members, $this->audit, $this->sandbox, new NullLogger());
    }

    /** @param list<string> $capabilities */
    private function machine(Member $holder, array $capabilities = ['exec:bash', 'audio']): Machine {
        $m = $this->machines->add($holder->id, null, 'desk', Machine::TYPE_MACHINE, 'SHA256:' . bin2hex(random_bytes(32)), 'k', ['os' => 'windows', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'u'], Machine::ACTIVE, '42', null);
        $this->machines->seen($m->id, 'mercurius-connect/v0.4.0', $m->info, $capabilities);
        [$server, $device] = MemoryDeviceTransport::pair();
        $session = new Session($server, new LinkParams(), static fn() => null);
        $fake = new Session($device, new LinkParams(), function (string $method, mixed $params, Session $s): mixed {
            $this->asked[] = [$method, $params];
            self::assertIsArray($params);
            self::assertIsInt($params['stream']);
            self::assertIsInt($params['seconds']);
            $stream = $s->openStream($params['stream']);
            $wav = self::wav($params['seconds'], $this->amplitude);
            async(static function () use ($stream, $wav): void {
                $stream->write($wav);
                $stream->closeWrite();
            })->ignore();
            return ['seconds' => $params['seconds'], 'size' => $this->claim ?? strlen($wav), 'sha256' => hash('sha256', $wav)];
        });
        async($session->run(...))->ignore();
        async($fake->run(...))->ignore();
        $this->hub->attach($m->id, $session);
        return $m;
    }

    /** A WAV of the one format: a square wave of the given amplitude. */
    public static function wav(int $seconds, int $amplitude): string {
        $pcm = str_repeat(pack('v', $amplitude & 0xFFFF) . pack('v', (-$amplitude) & 0xFFFF), $seconds * 8000);
        return 'RIFF' . pack('V', 36 + strlen($pcm)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16) . 'data' . pack('V', strlen($pcm)) . $pcm;
    }

    private function policy(Member $sender, string $context = ''): MemberPolicy {
        return (new MemberPolicy(null, new RunLimits(10, 1000, 60, 30), new SandboxLimits(1 << 30, 64, 60, 1 << 28, 2), true))->withMcpContext($context === '' ? 'member:' . $sender->id : $context);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>|string
     */
    private function prepare(array $args, ?Member $sender = null, string $context = ''): array|string {
        $sender ??= $this->agentOwner;
        return $this->tool->prepare($args, $sender, $this->policy($sender, $context), new NullCancellation());
    }

    /** @param array<string, mixed> $args */
    private function call(array $args, ?Member $sender = null, string $context = ''): ToolResult {
        $sender ??= $this->agentOwner;
        return $this->tool->execute($args, new ToolContext(1, 1, $sender, new NullCancellation(), $this->policy($sender, $context), approved: true));
    }

    /** the private chat of an agent owner may run in the shared context of the owners: the file goes to its folder */
    public function testThePrivateChatInTheContextOfTheOwnersRecordsIntoItsFolder(): void {
        $m = $this->machine($this->agentOwner);
        $args = $this->prepare(['machine' => (string) $m->id, 'seconds' => 1, 'reason' => 'r'], context: 'global');
        self::assertIsArray($args, is_string($args) ? $args : '');
        $result = $this->call($args, context: 'global');
        self::assertFalse($result->isError, $result->content);
        self::assertCount(1, $this->sandbox->files[0] ?? [], 'the folder of the context, where send_file reads');
        self::assertSame([], $this->sandbox->files[$this->agentOwner->id] ?? []);
    }

    public function testARecordingIsACardAndComesIntoTheOwnFolder(): void {
        $m = $this->machine($this->agentOwner);
        $args = $this->prepare(['machine' => '#' . $m->id, 'seconds' => 3, 'reason' => 'послушать, есть ли шум']);
        self::assertIsArray($args);
        self::assertSame(DangerClass::Irreversible, $this->tool->danger($args), 'the microphone hears people near the machine');
        self::assertSame('machine-audio:' . $m->id . ':record', $this->tool->grantKey($args));
        self::assertSame($this->agentOwner->id, $this->tool->decider($args)?->id);
        $card = $this->tool->describe($args);
        self::assertStringContainsString('3', $card);
        self::assertStringContainsString('послушать, есть ли шум', $card);

        $result = $this->call($args);

        self::assertFalse($result->isError, $result->content);
        self::assertCount(1, $this->asked);
        self::assertSame('audio.record', $this->asked[0][0]);
        self::assertIsArray($this->asked[0][1]);
        self::assertSame(3, $this->asked[0][1]['seconds'] ?? null);
        $files = $this->sandbox->files[$this->agentOwner->id] ?? [];
        self::assertCount(1, $files);
        $path = (string) array_key_first($files);
        self::assertMatchesRegularExpression('~^machines/audio-\d{8}-\d{6}\.wav$~', $path);
        self::assertSame(self::wav(3, 8000), $files[$path]);
        self::assertStringContainsString($path, $result->content);
        self::assertStringContainsString('-12', $result->content, 'the level in dBFS');
        self::assertSame(['start', 'done'], array_column($this->audit->records, 'event'));
    }

    public function testSilenceIsNamed(): void {
        $this->amplitude = 0;
        $m = $this->machine($this->agentOwner);
        $args = $this->prepare(['machine' => (string) $m->id, 'seconds' => 1, 'reason' => 'r']);
        self::assertIsArray($args);
        $result = $this->call($args);
        self::assertFalse($result->isError, $result->content);
        self::assertStringContainsString(\Mercurius\I18n\t('tool.machine_audio.silence'), $result->content);
    }

    public function testABrokenRecordingIsNotTaken(): void {
        $m = $this->machine($this->agentOwner);
        $this->claim = 10;
        $args = $this->prepare(['machine' => (string) $m->id, 'seconds' => 1, 'reason' => 'r']);
        self::assertIsArray($args);
        $result = $this->call($args);
        self::assertTrue($result->isError);
        self::assertSame([], $this->sandbox->files[$this->agentOwner->id] ?? []);
        self::assertSame(['start', 'failed'], array_column($this->audit->records, 'event'));
    }

    public function testRefusedBeforeTheCard(): void {
        $m = $this->machine($this->agentOwner);
        self::assertIsString($this->prepare(['machine' => (string) $m->id, 'seconds' => 3]), 'no reason');
        self::assertIsString($this->prepare(['machine' => (string) $m->id, 'seconds' => 121, 'reason' => 'r']), 'too long');
        self::assertSame(\Mercurius\I18n\t('tool.machine_audio.private_only'), $this->prepare(['machine' => (string) $m->id, 'seconds' => 3, 'reason' => 'r'], context: 'project:5'));

        $silent = $this->machine($this->agentOwner, ['exec:bash']);
        $why = $this->prepare(['machine' => (string) $silent->id, 'seconds' => 3, 'reason' => 'r']);
        self::assertIsString($why);
        self::assertStringContainsString('--audio', $why);
        self::assertSame([], $this->asked);
    }
}
