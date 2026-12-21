<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Daemon;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Tool\Sandbox\DaemonTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Daemon\DaemonSupervisor;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Daemon\Daemon;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryDaemonRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use OpenCCK\Test\Support\InMemoryRunRepository;
use Psr\Log\NullLogger;

/**
 * spec: brief/agent-loop.md#службы-песочницы
 */
final class DaemonSupervisorTest extends AsyncTestCase {
    private FakeSandbox $sandbox;
    private InMemoryDaemonRepository $daemons;
    private DaemonSupervisor $supervisor;
    private int $now = 1_000_000;
    /** @var list<string> */
    private array $told = [];

    protected function setUp(): void {
        parent::setUp();
        $this->sandbox = new FakeSandbox();
        $this->daemons = new InMemoryDaemonRepository();
        $this->supervisor = new DaemonSupervisor(
            $this->daemons,
            $this->sandbox,
            static fn(string $context): ?int => preg_match('/^(member|project):(\d+)$/', $context, $m) === 1 ? ($m[1] === 'member' ? (int) $m[2] : -(int) $m[2] * 1_000_000 - 7) : null,
            static fn(string $context): SandboxLimits => new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4),
            static fn(string $name, string $context): ?string => $name === 'hh-token' ? 'tok-' . $context : null,
            function (Daemon $d, string $text): void {
                $this->told[] = $text;
            },
            static fn(): array => ['perContext' => 2, 'total' => 3, 'memoryBytes' => 512 * 1024 * 1024, 'logBytes' => 1024 * 1024, 'failures' => 3],
            new NullLogger(),
            fn(): int => $this->now,
        );
    }

    /** spec: brief/client-app.md#события-панелей — a change is told with its context; a quiet tick tells nothing */
    public function testAChangeOfADaemonIsToldAndAQuietTickIsNot(): void {
        $watched = new \OpenCCK\App\Daemon\WatchedDaemons($this->daemons);
        $contexts = [];
        $watched->watch(static function (string $context) use (&$contexts): void {
            $contexts[] = $context;
        });
        $supervisor = new DaemonSupervisor(
            $watched,
            $this->sandbox,
            static fn(string $context): int => 7,
            static fn(string $context): SandboxLimits => new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4),
            static fn(string $name, string $context): ?string => null,
            static function (Daemon $d, string $text): void {},
            static fn(): array => ['perContext' => 2, 'total' => 3, 'memoryBytes' => 512 * 1024 * 1024, 'logBytes' => 1024 * 1024, 'failures' => 3],
            new NullLogger(),
            fn(): int => $this->now,
        );
        $made = $supervisor->create(7, 'member:7', 'queue', 'node queue.js', '.', [], true, 'always');
        self::assertInstanceOf(Daemon::class, $made);
        self::assertNotSame([], $contexts);
        self::assertSame(['member:7'], array_values(array_unique($contexts)));
        $contexts = [];
        $supervisor->tick();
        $supervisor->tick();
        self::assertSame([], $contexts, 'nothing changed');
        $supervisor->stop($this->stored($made->id));
        self::assertContains('member:7', $contexts);
    }

    private function stored(int $id): Daemon {
        $daemon = $this->daemons->find($id);
        self::assertNotNull($daemon);
        return $daemon;
    }

    private function runs(string $key): bool {
        return ($this->sandbox->daemons[$key]['running'] ?? false) === true;
    }

    public function testADaemonStartsWithItsSecretsAndKeepsItsLimits(): void {
        $made = $this->supervisor->create(7, 'member:7', 'queue', 'node queue.js', 'jobs', ['HH_TOKEN' => 'hh-token'], true, 'always');

        self::assertInstanceOf(Daemon::class, $made);
        self::assertSame(Daemon::RUNNING, $made->state);
        self::assertSame('tok-member:7', $this->sandbox->daemons['7:queue']['env']['HH_TOKEN'] ?? null);
        self::assertSame('queue', $this->sandbox->daemons['7:queue']['env']['MERCURIUS_DAEMON'] ?? null);
        self::assertIsString($this->supervisor->create(7, 'member:7', 'queue', 'node other.js', '.', [], true, 'always'), 'one name per context');
        self::assertIsString($this->supervisor->create(7, 'member:7', 'bad name', 'x', '.', [], true, 'always'));
        self::assertIsString($this->supervisor->create(7, 'member:7', 'up', 'x', '../etc', [], true, 'always'), 'a folder outside');
        self::assertIsString($this->supervisor->create(7, 'member:7', 'up', 'x', '.', ['MERCURIUS_DAEMON' => 'x'], true, 'always'), 'its own variables are not taken');
        self::assertInstanceOf(Daemon::class, $this->supervisor->create(7, 'member:7', 'second', 'sleep 1000', '.', [], true, 'always'));
        self::assertIsString($this->supervisor->create(7, 'member:7', 'third', 'sleep 1000', '.', [], true, 'always'), 'two per context');
        self::assertInstanceOf(Daemon::class, $this->supervisor->create(8, 'member:8', 'one', 'sleep 1000', '.', [], true, 'always'));
        self::assertIsString($this->supervisor->create(9, 'member:9', 'one', 'sleep 1000', '.', [], true, 'always'), 'three in all');
        $noSecret = $this->supervisor->create(7, 'project:4', 'mail', 'node mail.js', '.', ['MAIL' => 'missing'], true, 'always');
        self::assertIsString($noSecret, 'a secret the context lacks: the daemon does not start');
    }

    public function testAnEndedDaemonStartsAgainAfterAPauseAndStopsAfterItsFailures(): void {
        $made = $this->supervisor->create(7, 'member:7', 'queue', 'node queue.js', '.', [], true, 'always');
        self::assertInstanceOf(Daemon::class, $made);

        $this->sandbox->daemonExits(7, 'queue', 1);
        $this->supervisor->tick();
        self::assertSame(Daemon::WAITING, $this->stored($made->id)->state);
        self::assertSame(1, $this->stored($made->id)->failures);

        $this->supervisor->tick();
        self::assertSame(Daemon::WAITING, $this->stored($made->id)->state, 'not before its pause');
        $this->now += 6;
        $this->supervisor->tick();
        self::assertSame(Daemon::RUNNING, $this->stored($made->id)->state);

        $this->sandbox->daemonExits(7, 'queue', 1);
        $this->supervisor->tick();
        $this->now += 11;
        $this->supervisor->tick();
        $this->sandbox->daemonExits(7, 'queue', 2);
        $this->supervisor->tick();

        self::assertSame(Daemon::FAILED, $this->stored($made->id)->state, 'three failures in a row');
        self::assertCount(1, $this->told);
        self::assertStringContainsString('queue', $this->told[0]);
        $this->now += 1000;
        $this->supervisor->tick();
        self::assertSame(Daemon::FAILED, $this->stored($made->id)->state, 'it stays stopped until asked');
        self::assertFalse($this->runs('7:queue'));
    }

    public function testADaemonTheSandboxLostStartsAgainWithoutAFailure(): void {
        $made = $this->supervisor->create(7, 'member:7', 'queue', 'node queue.js', '.', [], true, 'always');
        self::assertInstanceOf(Daemon::class, $made);
        $this->sandbox->daemons = [];

        $this->supervisor->tick();

        self::assertTrue($this->runs('7:queue'));
        self::assertSame(0, $this->stored($made->id)->failures);
    }

    public function testAStoppedDaemonStaysStoppedAndOnFailureEndsQuietly(): void {
        $made = $this->supervisor->create(7, 'member:7', 'queue', 'node queue.js', '.', [], true, 'on-failure');
        self::assertInstanceOf(Daemon::class, $made);
        $this->supervisor->stop($made);
        $this->supervisor->tick();
        self::assertArrayNotHasKey('7:queue', $this->sandbox->daemons);
        self::assertSame(Daemon::STOPPED, $this->stored($made->id)->state);

        $started = $this->supervisor->start($this->stored($made->id));
        self::assertInstanceOf(Daemon::class, $started);
        $this->sandbox->daemonExits(7, 'queue', 0);
        $this->supervisor->tick();
        self::assertSame(Daemon::STOPPED, $this->stored($made->id)->state, 'on-failure: a clean exit is the end');
        self::assertSame([], $this->told);
    }

    public function testTheToolKeepsEachContextToWhoManagesItAndOutsideDataMakesNone(): void {
        $projects = new InMemoryProjectRepository();
        $project = $projects->create('Отклики', 'работа', 7);
        $projects->share($project->id, 8, 'read', 7);
        $runs = new InMemoryRunRepository();
        $tool = new DaemonTool($this->daemons, $this->supervisor, $projects, $runs);
        $limits = new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4);
        $inProject = static fn(Member $m, int $run = 0): ToolContext => new ToolContext($run, 1, $m, new NullCancellation(), (new MemberPolicy(null, new RunLimits(30, 100, 9, 1), $limits, true))->withMcpContext('project:' . $project->id, true));
        $anya = new Member(7, MemberType::Human, Role::user(), 'Аня');
        $reader = new Member(8, MemberType::Human, Role::user(), 'Боб');
        $args = ['action' => 'create', 'name' => 'queue', 'command' => 'node queue.js'];

        self::assertSame(DangerClass::Irreversible, $tool->danger($args));
        self::assertSame(DangerClass::Write, $tool->danger(['action' => 'restart', 'name' => 'queue']));
        self::assertNotSame($tool->grantKey($args), $tool->grantKey(['command' => 'node other.js'] + $args), 'a grant is for this very command');
        self::assertTrue($tool->execute($args, $inProject($reader))->isError, 'a reader of the project makes none');
        $made = $tool->execute($args, $inProject($anya));
        self::assertFalse($made->isError, $made->content);
        self::assertSame('project:' . $project->id, $this->daemons->list(null)[0]->context ?? null);
        self::assertStringContainsString('queue', $tool->execute(['action' => 'list'], $inProject($reader))->content, 'a reader sees them');

        $run = $runs->start(1, 7, 'm', new RunLimits(30, 100, 9, 1), null, 'web_read');
        self::assertNotNull($run);
        self::assertTrue($tool->execute(['action' => 'create', 'name' => 'other', 'command' => 'x'], $inProject($anya, $run->id))->isError, 'outside data makes no daemon');
        self::assertTrue($tool->readsOutside(['action' => 'log', 'name' => 'queue']));
    }

    /** spec: brief/agent-loop.md#сеть-служб */
    public function testAPortIsGivenOnceAndAForeignListenerStopsTheDaemon(): void {
        $web = $this->supervisor->create(7, 'member:7', 'web', 'python3 -m http.server $MERCURIUS_DAEMON_PORT', '.', [], true, 'always', 2);
        $api = $this->supervisor->create(8, 'member:8', 'api', 'node api.js', '.', [], true, 'always', 1);
        self::assertInstanceOf(Daemon::class, $web);
        self::assertInstanceOf(Daemon::class, $api);
        self::assertSame([47000, 47001], $web->ports, 'a daemon may have several ports');
        self::assertSame([47002], $api->ports, 'each its own');
        self::assertSame('47000', $this->sandbox->daemons['7:web']['env']['MERCURIUS_DAEMON_PORT'] ?? null);
        self::assertSame('47000,47001', $this->sandbox->daemons['7:web']['env']['MERCURIUS_DAEMON_PORTS'] ?? null);
        $more = $this->supervisor->update($api, 'node api.js', '.', [], true, 'always', 3);
        self::assertInstanceOf(Daemon::class, $more);
        self::assertSame([47002, 47003, 47004], $more->ports, 'the ports it had stay');
        self::assertIsString($this->supervisor->create(7, 'member:7', 'many', 'x', '.', [], true, 'always', 9));

        $this->sandbox->portStates['7:web'] = 'foreign';
        $this->supervisor->tick();

        self::assertSame(Daemon::FAILED, $this->stored($web->id)->state);
        self::assertArrayNotHasKey('7:web', $this->sandbox->daemons, 'stopped');
        self::assertStringContainsString('47000', $this->told[0] ?? '');
    }
}
