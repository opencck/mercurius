<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Device\LinkParams;
use Mercurius\Device\MethodNotFound;
use Mercurius\Device\RpcError;
use Mercurius\Device\Session;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Service\LevelSettings;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use OpenCCK\Test\Support\MemoryDeviceTransport;
use Psr\Log\NullLogger;

use function Amp\async;

/** spec: brief/client-app.md#файл-настроек */
final class LevelSettingsTest extends AsyncTestCase {
    private const FILE = '.mercurius/settings.json';
    private FakeSandbox $sandbox;
    private MachineHub $hub;
    private InMemoryMachineRepository $machines;
    private InMemoryMemberRepository $members;
    private Member $agentOwner;
    private Project $project;
    private bool $member = true;
    private float $now = 100.0;
    /** @var array<string, array<string, mixed>|null> machine folder => its settings; null — a refusal */
    private array $told = [];
    /** @var list<string> */
    private array $asked = [];

    /** @var (\Closure(int): SandboxLimits)|null */
    private ?\Closure $limits = null;

    protected function setUp(): void {
        parent::setUp();
        $this->sandbox = new FakeSandbox();
        $this->hub = new MachineHub();
        $this->machines = new InMemoryMachineRepository();
        $this->members = new InMemoryMemberRepository();
        $this->agentOwner = $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->project = (new InMemoryProjectRepository())->create('Work', 'goal', $this->agentOwner->id);
    }

    private function settings(): LevelSettings {
        return new LevelSettings(
            $this->sandbox,
            fn(int $id): SandboxLimits => $this->limits === null ? new SandboxLimits(1, 1, 60, 1, 1) : ($this->limits)($id),
            fn(): int => $this->agentOwner->id,
            fn(Member $m, ?Project $p): array => array_values(array_filter($this->machines->live(), static fn(Machine $x): bool => true)),
            $this->hub,
            fn(Project $p, Member $m): bool => $this->member,
            new NullLogger(),
            fn(): float => $this->now,
        );
    }

    /** @param list<string> $capabilities */
    private function machine(int $holder, array $capabilities = ['settings']): void {
        $n = count($this->machines->live());
        $m = $this->machines->add($holder, null, 'desk' . $n, Machine::TYPE_MACHINE, 'SHA256:' . str_repeat((string) $n, 64), 'k' . $n, ['os' => 'linux', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'u'], Machine::ACTIVE, '42', null);
        $this->machines->seen($m->id, 'mercurius-connect/v0.8.0', $m->info, $capabilities, '/work', [$this->project->id => '/game']);
        [$server, $device] = MemoryDeviceTransport::pair();
        $session = new Session($server, new LinkParams(), static function (): never {
            throw new MethodNotFound();
        });
        $fake = new Session($device, new LinkParams(), function (string $method, mixed $params): mixed {
            self::assertSame('settings.read', $method);
            /** @var mixed $named */
            $named = is_array($params) ? ($params['dir'] ?? null) : null;
            $dir = is_string($named) ? $named : '~';
            $this->asked[] = $dir;
            $told = $this->told[$dir] ?? null;
            return $told === null ? throw new RpcError('refused', -32010) : ['settings' => $told];
        });
        async($session->run(...))->ignore();
        async($fake->run(...))->ignore();
        $this->hub->attach($m->id, $session);
    }

    private function word(string $word, string $mode = 'append'): string {
        return (string) json_encode(['spinnerVerbs' => ['mode' => $mode, 'verbs' => [$word]]]);
    }

    public function testTheFiveLevelsAddUpFromTheFarthest(): void {
        $this->sandbox->files[0][self::FILE] = $this->word('Global');
        $this->sandbox->files[$this->agentOwner->id][self::FILE] = $this->word('Mine');
        $this->sandbox->files[$this->agentOwner->id]['projects/' . $this->project->id . '/' . self::FILE] = $this->word('Project');
        $this->told = [
            '~' => ['spinnerVerbs' => ['mode' => 'append', 'verbs' => ['Machine']], 'prefersReducedMotion' => true],
            '/game' => ['spinnerVerbs' => ['mode' => 'append', 'verbs' => ['Folder']], 'prefersReducedMotion' => false, 'secret' => 'x'],
        ];
        $this->machine($this->agentOwner->id);
        self::assertSame(
            ['spinnerVerbs' => ['mode' => 'append', 'verbs' => ['Global', 'Mine', 'Project', 'Machine', 'Folder']], 'prefersReducedMotion' => false],
            array_replace(['spinnerVerbs' => null], $this->settings()->of($this->agentOwner, $this->project)),
        );
        $this->asked = [];
        self::assertSame(['Global', 'Mine', 'Machine'], $this->settings()->of($this->agentOwner, null)['spinnerVerbs']['verbs'] ?? null, 'the working folder refused: passed over');
        self::assertEqualsCanonicalizing(['~', '/work'], $this->asked);
    }

    public function testAnotherPersonsMachineAndAnOldClientAreNotAsked(): void {
        $other = $this->members->createVisitor('telegram', '77', 'Roman');
        $this->told = ['~' => ['prefersReducedMotion' => true]];
        $this->machine($other->id);
        $this->machine($this->agentOwner->id, ['skills']);
        self::assertSame([], $this->settings()->of($this->agentOwner, $this->project));
        self::assertSame([], $this->asked);
    }

    public function testAProjectWithoutALevelGivesNothing(): void {
        $this->sandbox->files[$this->agentOwner->id]['projects/' . $this->project->id . '/' . self::FILE] = $this->word('Project');
        $this->member = false;
        self::assertSame([], $this->settings()->of($this->agentOwner, $this->project));
    }

    public function testAFailedReadKeepsWhatWasReadBefore(): void {
        $this->sandbox->files[$this->agentOwner->id][self::FILE] = $this->word('Mine', 'replace');
        $settings = $this->settings();
        $settings->of($this->agentOwner, null);
        $this->limits = static function (int $id): SandboxLimits {
            throw new \RuntimeException('no answer');
        };
        foreach ([16.0, 300.0] as $later) {
            $this->now += $later;
            self::assertSame(['Mine'], $settings->of($this->agentOwner, null)['spinnerVerbs']['verbs'] ?? null);
        }
        $this->now += 300.0;
        self::assertSame([], $settings->of($this->agentOwner, null), 'not for ever');
        $this->limits = null;
        $this->now += 4.0;
        self::assertNotSame([], $settings->of($this->agentOwner, null), 'a level never read is asked again soon');
    }

    public function testABrokenLevelIsPassedOverAndAFileIsKeptForAWhile(): void {
        $this->sandbox->files[0][self::FILE] = '{broken';
        $this->sandbox->files[$this->agentOwner->id][self::FILE] = $this->word('Mine', 'replace');
        $settings = $this->settings();
        self::assertSame(['mode' => 'replace', 'verbs' => ['Mine']], $settings->of($this->agentOwner, null)['spinnerVerbs'] ?? null);
        $this->sandbox->files[$this->agentOwner->id][self::FILE] = '{"prefersReducedMotion":true}';
        self::assertArrayNotHasKey('prefersReducedMotion', $settings->of($this->agentOwner, null));
        $this->now += 16.0;
        self::assertSame(['prefersReducedMotion' => true], $settings->of($this->agentOwner, null));
    }
}
