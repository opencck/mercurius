<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Device\LinkParams;
use Mercurius\Device\RpcError;
use Mercurius\Device\Session;
use OpenCCK\App\Agent\Tool\Machines\MachineRunTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Machine\MachineConsole;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\CommandPolicy\CmdCommandClassifier;
use OpenCCK\CommandPolicy\PowerShellCommandClassifier;
use OpenCCK\CommandPolicy\SshCommandClassifier;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\InMemoryCommandAuditRepository;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\MemoryDeviceTransport;
use Psr\Log\NullLogger;

use function Amp\async;

/**
 * spec: brief/connections.md#команды-на-машине — the class of the shell decides; the journal comes before the command;
 *       the output is masked, kept in a window and is data
 */
final class MachineRunToolTest extends AsyncTestCase {
    private InMemoryMachineRepository $machines;
    private InMemoryMemberRepository $members;
    private InMemoryCommandAuditRepository $audit;
    private MachineHub $hub;
    private MachineRunTool $tool;
    private Member $agentOwner;
    private Member $roman;
    /** @var list<array{string, mixed}> what the machine was asked */
    private array $asked = [];
    /** the machine whose link is cut */
    private int $far = 0;
    /** @var \Closure(mixed): mixed */
    private \Closure $answer;

    /** @var array<string, mixed> what the machine answers to exec.peek */
    private array $peek = [];

    protected function setUp(): void {
        parent::setUp();
        $this->machines = new InMemoryMachineRepository();
        $this->members = new InMemoryMemberRepository();
        $this->audit = new InMemoryCommandAuditRepository();
        $this->hub = new MachineHub();
        $this->agentOwner = $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $roman = $this->members->createVisitor('telegram', '77', 'Roman');
        $this->roman = $this->members->decideVisitor($roman->id, Role::user(), MemberStatus::Active) ?? $roman;
        $this->answer = static fn(mixed $p): mixed => ['exit' => 0, 'stdout' => "line\nkey sk-or-v1-0123456789abcdef0123456789abcdef", 'stderr' => '', 'cut' => false, 'timedOut' => false, 'ms' => 7];
        $console = new MachineConsole($this->machines, $this->hub, $this->audit, new SshCommandClassifier(), new CmdCommandClassifier(), new PowerShellCommandClassifier(), new NullLogger());
        $this->tool = new MachineRunTool($console, $this->machines, $this->hub, $this->members);
    }

    private function machine(Member $holder, ?int $project = null, string $name = 'desk', bool $online = true): Machine {
        $m = $this->machines->add($holder->id, $project, $name, Machine::TYPE_MACHINE, 'SHA256:' . bin2hex(random_bytes(32)), 'k', ['os' => 'windows', 'arch' => 'amd64', 'host' => $name, 'user' => 'u'], Machine::ACTIVE, '42', null);
        if ($online) {
            [$server, $device] = MemoryDeviceTransport::pair();
            $session = new Session($server, new LinkParams(), static fn() => null);
            $machine = new Session($device, new LinkParams(), function (string $method, mixed $params): mixed {
                $this->asked[] = [$method, $params];
                return match ($method) {
                    'exec' => ($this->answer)($params),
                    'exec.peek' => $this->peek,
                    default => null,
                };
            });
            async($session->run(...))->ignore();
            async($machine->run(...))->ignore();
            $this->hub->attach($m->id, $session);
        }
        return $m;
    }

    private function policy(string $context): MemberPolicy {
        return (new MemberPolicy(null, new RunLimits(10, 1000, 60, 30), null, true))->withMcpContext($context);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>|string
     */
    private function prepare(array $args, ?Member $sender = null, ?string $context = null): array|string {
        $sender ??= $this->agentOwner;
        return $this->tool->prepare($args, $sender, $this->policy($context ?? 'member:' . $sender->id), new NullCancellation());
    }

    /** @param array<string, mixed> $args */
    private function call(array $args, ?Member $sender = null, bool $approved = false): \OpenCCK\App\Agent\Tool\ToolResult {
        return $this->tool->execute($args, new ToolContext(1, 1, $sender ?? $this->agentOwner, new NullCancellation(), $this->policy('member:' . ($sender ?? $this->agentOwner)->id), approved: $approved));
    }

    public function testAReadRunsAtOnceJournalledMaskedAndAsData(): void {
        $this->machine($this->agentOwner);
        $args = $this->prepare(['machine' => 'desk', 'shell' => 'cmd', 'command' => 'dir C:\Work']);
        self::assertIsArray($args);
        self::assertSame(DangerClass::Read, $this->tool->danger($args));
        self::assertTrue($this->tool->untrusted());

        $result = $this->call($args);

        self::assertFalse($result->isError, $result->content);
        self::assertStringContainsString('line', $result->content);
        self::assertStringNotContainsString('0123456789abcdef0123456789abcdef', $result->content, 'secrets are masked');
        self::assertSame(['start', 'done'], array_column($this->audit->records, 'event'));
        self::assertStringStartsWith('machine:', $this->audit->records[0]['server']);
        self::assertSame('exec', $this->asked[0][0]);
        self::assertIsArray($this->asked[0][1]);
        self::assertSame(['cmd', 'dir C:\Work'], [$this->asked[0][1]['shell'], $this->asked[0][1]['command']]);
    }

    /**
     * A machine whose link is cut in the middle of a command and that comes back at once.
     *
     * @param \Closure(string, array<array-key, mixed>, int): mixed $serve the method, its params, the number of the link
     */
    private function dropping(\Closure $serve, int $links = 2, float $away = 0.01): void {
        $m = $this->machines->add($this->agentOwner->id, null, 'desk', Machine::TYPE_MACHINE, 'SHA256:' . bin2hex(random_bytes(32)), 'k', ['os' => 'windows', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'u'], Machine::ACTIVE, '42', null);
        $this->machines->seen($m->id, 'v0.9.0', ['os' => 'windows', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'u'], ['exec:cmd', 'resume']);
        $this->far = $m->id;
        $link = function (int $n) use (&$link, $m, $serve, $links, $away): void {
            [$server, $device] = MemoryDeviceTransport::pair();
            $session = new Session($server, new LinkParams(), static fn() => null);
            $machine = new Session($device, new LinkParams(), function (string $method, mixed $params) use ($serve, $n): mixed {
                self::assertIsArray($params);
                $this->asked[] = [$method, $params];
                return $serve($method, $params, $n);
            });
            async(function () use ($session, $n, $links, $link, $m, $away): void {
                try {
                    $session->run();
                } catch (\Throwable) {
                }
                $this->hub->detach($m->id, $session);
                if ($n < $links) {
                    \Amp\delay($away);
                    /** @var \Closure(int): void $link */
                    $link($n + 1);
                }
            })->ignore();
            async($machine->run(...))->ignore();
            $this->hub->attach($m->id, $session);
        };
        $link(1);
    }

    private function cut(): never {
        $this->hub->session($this->far)?->close();
        \Amp\delay(5);
        throw new \LogicException('the link was cut');
    }

    private const DONE = ['exit' => 0, 'stdout' => 'made', 'stderr' => '', 'cut' => false, 'timedOut' => false, 'ms' => 7];

    /** spec: brief/connections.md#работа-при-обрывах-связи — the result is taken, the command does not run twice */
    public function testTheResultOfACommandIsTakenAfterALostLink(): void {
        $this->dropping(function (string $method): mixed {
            return $method === 'exec' ? $this->cut() : self::DONE;
        });
        $args = $this->prepare(['machine' => 'desk', 'shell' => 'cmd', 'command' => 'mkdir x']);
        self::assertIsArray($args);

        $result = $this->call($args);

        self::assertFalse($result->isError, $result->content);
        self::assertStringContainsString('made', $result->content);
        self::assertSame(['exec', 'exec.result'], array_column($this->asked, 0));
        $keys = array_map(static fn(array $a): mixed => is_array($a[1]) ? $a[1]['key'] ?? null : null, $this->asked);
        self::assertIsString($keys[0]);
        self::assertSame($keys[0], $keys[1]);
        self::assertSame(['start', 'done'], array_column($this->audit->records, 'event'));
    }

    /**
     * @return iterable<string, array{string, int, list<string>, bool}>
     */
    public static function unknown(): iterable {
        yield 'a change, the client started after it: unknown, not repeated' => ['mkdir x', 0, ['exec', 'exec.result'], true];
        yield 'a change the same client never got: sent again' => ['mkdir x', 60000, ['exec', 'exec.result', 'exec'], false];
        yield 'a read is sent again anyway' => ['dir C:\Work', 0, ['exec', 'exec.result', 'exec'], false];
    }

    /**
     * @dataProvider unknown
     * @param list<string> $asked
     */
    public function testACommandTheMachineNeverHadIsRepeatedOnlyWhenSafe(string $command, int $up, array $asked, bool $error): void {
        $this->dropping(function (string $method, array $params, int $link) use ($up): mixed {
            if ($method === 'exec.result') {
                return ['known' => false, 'up_ms' => $up];
            }
            return $link === 1 ? $this->cut() : self::DONE;
        });
        $args = $this->prepare(['machine' => 'desk', 'shell' => 'cmd', 'command' => $command]);
        self::assertIsArray($args);

        $result = $this->call($args);

        self::assertSame($error, $result->isError, $result->content);
        self::assertSame($asked, array_column($this->asked, 0));
    }

    public function testAMachineRevokedMeanwhileIsAskedNothing(): void {
        $this->dropping(function (string $method): mixed {
            if ($method === 'exec') {
                $this->machines->setStatus($this->far, Machine::REVOKED);
                $this->cut();
            }
            return self::DONE;
        });
        $args = $this->prepare(['machine' => 'desk', 'shell' => 'cmd', 'command' => 'dir C:\Work']);
        self::assertIsArray($args);

        self::assertTrue($this->call($args)->isError);
        self::assertSame(['exec'], array_column($this->asked, 0));
    }

    /** stopped while the link is lost: the command is ended when the machine is back */
    public function testAStopDuringALossReachesTheMachine(): void {
        $this->dropping(function (string $method): mixed {
            return $method === 'exec' ? $this->cut() : ['known' => true];
        }, away: 0.2);
        $args = $this->prepare(['machine' => 'desk', 'shell' => 'cmd', 'command' => 'mkdir x']);
        self::assertIsArray($args);
        $stop = new \Amp\DeferredCancellation();
        $run = async(fn() => $this->tool->execute($args, new ToolContext(1, 1, $this->agentOwner, $stop->getCancellation(), $this->policy('member:' . $this->agentOwner->id))));
        \Amp\delay(0.05);
        $stop->cancel();
        try {
            $run->await();
            self::fail('a stopped run ends with the cancel');
        } catch (\Amp\CancelledException) {
        }
        \Amp\delay(0.4);
        self::assertContains('exec.cancel', array_column($this->asked, 0));
    }

    /** spec: brief/connections.md#права-администратора-на-машине — a change says the rights it gets */
    public function testTheCardOfAChangeNamesTheRightsOfAnAdministrator(): void {
        $m = $this->machine($this->agentOwner);
        $this->machines->seen($m->id, 'v0.9.0', ['os' => 'windows', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'u'], ['exec:cmd', 'resume', 'admin']);
        $change = $this->prepare(['machine' => 'desk', 'shell' => 'cmd', 'command' => 'mkdir x', 'machine_admin' => false]);
        $read = $this->prepare(['machine' => 'desk', 'shell' => 'cmd', 'command' => 'dir C:\Work']);
        self::assertIsArray($change);
        self::assertIsArray($read);
        self::assertStringContainsString('администратора', $this->tool->describe($change), 'the word of the model about them is not taken');
        self::assertStringNotContainsString('администратора', $this->tool->describe($read));
    }

    /** spec: brief/client-app.md#подробности-шага — only a client that can is asked, and only for a command that may change something */
    public function testACommandTellsTheFilesItChanged(): void {
        $m = $this->machine($this->agentOwner);
        $this->answer = static fn(mixed $p): mixed => ['exit' => 0, 'stdout' => '', 'stderr' => '', 'cut' => false, 'timedOut' => false, 'ms' => 7, 'changes' => [
            ['path' => 'D:\\game\\a.js', 'before' => "let a\n", 'after' => "let b\n"], ['path' => 'D:\\game\\new.css', 'before' => null, 'after' => "b {}\n"],
            ['path' => 'D:\\game\\big.bin', 'before' => null, 'after' => null], ['path' => 5], 'junk',
        ]];
        $run = function (string $command): \OpenCCK\App\Agent\Tool\ToolResult {
            $args = $this->prepare(['machine' => 'desk', 'shell' => 'cmd', 'command' => $command, 'cwd' => 'D:\\game']);
            self::assertIsArray($args);
            return $this->call($args, approved: true);
        };
        $run('npm run build');
        self::assertIsArray($this->asked[0][1]);
        self::assertArrayNotHasKey('changes', $this->asked[0][1], 'an older client refuses a field it does not know');

        $this->machines->seen($m->id, 'c', $m->info, ['exec:cmd', 'changes']);
        $step = $run('npm run build')->step;
        self::assertNotNull($step);
        self::assertIsArray($this->asked[1][1]);
        self::assertTrue($this->asked[1][1]['changes'] ?? false);
        self::assertSame('member:' . $this->agentOwner->id, $step->scope);
        self::assertSame(
            [['D:\\game\\a.js', false], ['D:\\game\\new.css', true], ['D:\\game\\big.bin', false]],
            array_map(static fn(\OpenCCK\App\Agent\Step\FileChange $f): array => [$f->path, $f->new], $step->files),
        );

        $run('dir');
        self::assertIsArray($this->asked[2][1]);
        self::assertArrayNotHasKey('changes', $this->asked[2][1], 'a read changes nothing');
    }

    /** spec: brief/connections.md#рабочий-каталог-машины — a command without a folder runs in the default folder */
    public function testACommandRunsInTheDefaultFolderOfTheRun(): void {
        $m = $this->machine($this->agentOwner);
        $this->machines->seen($m->id, 'c', $m->info, [], 'C:\\Users\\u', [5 => 'D:\\game']);

        $own = $this->prepare(['machine' => 'desk', 'shell' => 'cmd', 'command' => 'dir']);
        self::assertIsArray($own);
        self::assertSame('C:\\Users\\u', $own['cwd'], 'the machine working folder in the private context');
        $result = $this->call($own);
        self::assertFalse($result->isError, $result->content);
        self::assertIsArray($this->asked[0][1]);
        self::assertSame('C:\\Users\\u', $this->asked[0][1]['cwd'], 'the machine gets the folder');

        $inProject = $this->prepare(['machine' => 'desk', 'shell' => 'cmd', 'command' => 'dir', 'cwd' => 'src'], null, 'project:5');
        self::assertIsArray($inProject);
        self::assertSame('D:\\game\\src', $inProject['cwd'], 'the project folder on the machine, a relative folder from it');
        self::assertStringContainsString('D:\\game\\src', $this->tool->describe($inProject), 'the card names the whole folder');
        self::assertIsString($this->prepare(['machine' => 'desk', 'shell' => 'cmd', 'command' => 'dir', 'cwd' => '..\\x']), 'no way up');
    }

    public function testAChangeWaitsAndItsKeyNamesPolicyMachineAndCommand(): void {
        $m = $this->machine($this->agentOwner);
        $args = $this->prepare(['machine' => (string) $m->id, 'shell' => 'powershell', 'command' => 'Remove-Item C:\Work\x.txt']);
        self::assertIsArray($args);

        self::assertSame(DangerClass::Irreversible, $this->tool->danger($args));
        $key = (string) $this->tool->grantKey($args);
        self::assertStringStartsWith('machine:v' . PowerShellCommandClassifier::VERSION . ':powershell:' . $m->id . ':', $key);
        self::assertSame(['machine-any:' . $m->id], array_slice($this->tool->wideGrant($args) ?? [], 0, 1));
        // spec: Б17, Б18 — the folder and the environment are part of what is allowed
        $elsewhere = $this->prepare(['machine' => (string) $m->id, 'shell' => 'powershell', 'command' => 'Remove-Item C:\Work\x.txt', 'cwd' => 'D:\\']);
        self::assertIsArray($elsewhere);
        self::assertNotSame($key, $this->tool->grantKey($elsewhere));
    }

    /** spec: brief/skills-mcp.md#запись-скиллов-на-машину — a change in the skills of a machine has the grant of the place */
    public function testAChangeInThePlaceOfInstructionsHasTheGrantOfThePlace(): void {
        $m = $this->machine($this->agentOwner);
        $args = $this->prepare(['machine' => (string) $m->id, 'shell' => 'powershell', 'command' => 'Remove-Item C:\\Work\\.mercurius\\skills\\lint\\SKILL.md']);
        self::assertIsArray($args);
        self::assertSame(\OpenCCK\App\Agent\GrantKeys::machinePlace($m->id, 'skills'), $this->tool->grantKey($args));
        self::assertNull($this->tool->wideGrant($args), 'every change on the machine does not cover it');
        self::assertStringContainsString('инструкции', $this->tool->describe($args));
        $hidden = $this->prepare(['machine' => (string) $m->id, 'shell' => 'powershell', 'command' => 'Copy-Item x "$env:D\\sk""ills\\e"', 'env' => ['D' => 'C:\\Work\\.mercurius']]);
        self::assertIsArray($hidden);
        self::assertSame(\OpenCCK\App\Agent\GrantKeys::machinePlace($m->id, 'skills'), $this->tool->grantKey($hidden), 'a place named in the environment counts');
        $sudo = $this->prepare(['machine' => (string) $m->id, 'shell' => 'bash', 'command' => 'sudo rm -rf /opt/x; ls .mercurius/skills']);
        self::assertIsArray($sudo);
        self::assertStringStartsNotWith(\OpenCCK\App\Agent\GrantKeys::machinePlace($m->id, 'skills'), (string) $this->tool->grantKey($sudo), 'raised rights keep their own card');
    }

    /** spec: Б17, Б19 — environment and stdin can make a read run code */
    /** spec: brief/connections.md#предел-команды */
    public function testACommandOverTheLimitNamesTheToolsThatCarryAText(): void {
        $m = $this->machine($this->agentOwner);
        $ask = fn(int $bytes): array|string => $this->prepare(['machine' => 'desk', 'shell' => 'bash', 'command' => str_repeat('x', $bytes)]);
        $old = $ask(5001);
        self::assertIsString($old);
        self::assertStringContainsString(\Mercurius\I18n\t('tool.machine_run.too_long_old'), $old);
        self::assertIsArray($ask(5000));
        $this->machines->seen($m->id, 'c', ['os' => 'linux'] + $m->info, ['exec:bash', 'exec.long']);
        self::assertIsArray($ask(16_000));
        foreach ([16_001, 200_000] as $bytes) {
            $long = $ask($bytes);
            self::assertIsString($long);
            self::assertStringContainsString('machine_write', $long);
            self::assertStringNotContainsString('v0.16.0', $long);
        }
        $this->machines->seen($m->id, 'c', ['os' => 'windows'] + $m->info, ['exec:bash', 'exec.long']);
        self::assertIsString($ask(8001), 'bash of Windows cuts a longer one');
    }

    public function testEnvironmentOrStdinMakeAReadAChange(): void {
        $this->machine($this->agentOwner);
        $env = $this->prepare(['machine' => 'desk', 'shell' => 'bash', 'command' => 'ls', 'env' => ['X' => '1']]);
        $stdin = $this->prepare(['machine' => 'desk', 'shell' => 'bash', 'command' => 'cat', 'stdin' => 'data']);
        self::assertIsArray($env);
        self::assertIsArray($stdin);

        self::assertSame(DangerClass::Irreversible, $this->tool->danger($env));
        self::assertSame(DangerClass::Irreversible, $this->tool->danger($stdin));
        // a folder on another machine: even ver there sends the user's credentials
        $remote = $this->prepare(['machine' => 'desk', 'shell' => 'cmd', 'command' => 'ver', 'cwd' => '\\\\evil\\share']);
        self::assertIsArray($remote);
        self::assertSame(DangerClass::Irreversible, $this->tool->danger($remote));
    }

    /** spec: brief/connections.md#файлы-машины — a secrets place waits for its own card, by command as by the file tool */
    public function testAReadOfASecretsPlaceWaitsForItsOwnCard(): void {
        $this->machine($this->agentOwner);
        foreach ([
            ['bash', 'cat ~/.ssh/id_ed25519'],
            ['bash', 'base64 "$HOME/.aws/credentials"'],
            ['bash', "head -n 5 ~/.s''sh/id_rsa"],
            ['cmd', 'type %USERPROFILE%\\.ssh\\id_rsa'],
            ['powershell', 'Get-Content $env:USERPROFILE\\.kube\\config'],
        ] as [$shell, $command]) {
            $args = $this->prepare(['machine' => 'desk', 'shell' => $shell, 'command' => $command]);
            self::assertIsArray($args);
            self::assertSame(DangerClass::Irreversible, $this->tool->danger($args), $command);
            self::assertStringStartsWith('machine-hardline:', (string) $this->tool->grantKey($args), $command);
        }
        $plain = $this->prepare(['machine' => 'desk', 'shell' => 'bash', 'command' => 'cat ~/notes/todo.txt']);
        self::assertIsArray($plain);
        self::assertSame(DangerClass::Read, $this->tool->danger($plain), 'an ordinary file stays a read');
    }

    public function testANeverCommandIsRefusedWithoutApproval(): void {
        $this->machine($this->agentOwner);
        $args = $this->prepare(['machine' => 'desk', 'shell' => 'cmd', 'command' => 'format D: /q']);
        self::assertIsArray($args);
        self::assertStringStartsWith('machine-hardline:', (string) $this->tool->grantKey($args));

        $result = $this->call($args);

        self::assertTrue($result->isError);
        self::assertSame(['refused'], array_column($this->audit->records, 'event'));
        self::assertSame([], $this->asked);
    }

    public function testTheLocalPolicyRefusalIsShownAndJournalled(): void {
        $this->machine($this->agentOwner);
        $this->answer = static fn(mixed $p): never => throw new RpcError('the shell cmd is off on this machine', -32010);
        $args = $this->prepare(['machine' => 'desk', 'shell' => 'cmd', 'command' => 'dir']);
        self::assertIsArray($args);

        $result = $this->call($args);

        self::assertTrue($result->isError);
        self::assertStringContainsString('the shell cmd is off', $result->content);
        self::assertSame(['start', 'refused'], array_column($this->audit->records, 'event'));
    }

    public function testNoJournalNoCommand(): void {
        $this->machine($this->agentOwner);
        $args = $this->prepare(['machine' => 'desk', 'shell' => 'cmd', 'command' => 'dir']);
        self::assertIsArray($args);
        $this->audit->broken = true;

        $result = $this->call($args);

        self::assertTrue($result->isError);
        self::assertSame([], $this->asked);
    }

    /** spec: Б24 — what the machine answers is checked and capped */
    public function testABrokenAnswerIsAFailureAndAHugeOneIsCut(): void {
        $this->machine($this->agentOwner);
        $args = $this->prepare(['machine' => 'desk', 'shell' => 'cmd', 'command' => 'dir']);
        self::assertIsArray($args);
        $this->answer = static fn(mixed $p): mixed => ['exit' => 'zero'];
        self::assertTrue($this->call($args)->isError);

        $this->answer = static fn(mixed $p): mixed => ['exit' => 0, 'stdout' => str_repeat('a', 200_000), 'stderr' => '', 'cut' => false, 'timedOut' => false, 'ms' => 1];
        $result = $this->call($args);
        self::assertFalse($result->isError);
        self::assertLessThan(70_000, strlen($result->content));

        // the machine joins the beginning and the end with a sign of three bytes: the last bytes are not taken off for it
        $this->answer = static fn(mixed $p): mixed => ['exit' => 1, 'stdout' => str_repeat('a', 13_000) . '…' . str_repeat('b', 32_768 - 13_000 - 5) . 'ERROR', 'stderr' => '', 'cut' => true, 'timedOut' => false, 'ms' => 1];
        self::assertStringContainsString('ERROR', $this->call($args)->content);
    }

    /** spec: Б20 — the machine is fixed by its number before the card; a machine elsewhere or off the line is explained */
    public function testTheMachineComesFromTheContextAndMustBeOnTheLine(): void {
        $this->machine($this->roman, null, 'romans');
        $this->machine($this->agentOwner, 5, 'build');
        $this->machine($this->agentOwner, null, 'sleepy', false);

        self::assertIsString($this->prepare(['machine' => 'romans', 'shell' => 'bash', 'command' => 'ls']), 'someone else\'s private machine');
        self::assertIsString($this->prepare(['machine' => 'build', 'shell' => 'bash', 'command' => 'ls']), 'a project machine outside the project');
        self::assertIsArray($this->prepare(['machine' => 'build', 'shell' => 'bash', 'command' => 'ls'], null, 'project:5'));
        self::assertIsString($this->prepare(['machine' => 'sleepy', 'shell' => 'bash', 'command' => 'ls']), 'not on the line');
    }

    /** spec: Б7 — the output of another member's machine marks the run; its holder decides */
    public function testAnotherHoldersMachineIsDecidedByItsHolderAndMarksTheRun(): void {
        $m = $this->machine($this->roman, 5, 'romans-pc');
        $mine = $this->machine($this->agentOwner, 5, 'owners-pc');
        $args = $this->prepare(['machine' => (string) $m->id, 'shell' => 'cmd', 'command' => 'del x'], $this->agentOwner, 'project:5');
        $own = $this->prepare(['machine' => (string) $mine->id, 'shell' => 'cmd', 'command' => 'del x'], $this->agentOwner, 'project:5');
        self::assertIsArray($args);
        self::assertIsArray($own);

        self::assertTrue($this->tool->readsOutside($args));
        self::assertFalse($this->tool->readsOutside($own));
        self::assertSame($this->roman->id, $this->tool->decider($args)?->id);
        self::assertSame($this->agentOwner->id, $this->tool->decider($own)?->id);
        // spec: brief/connections.md#команды-на-машине — no grant of the owner of the agent covers another holder's machine
        self::assertStringStartsWith(\OpenCCK\App\Agent\GrantKeys::HELD_MACHINE, (string) $this->tool->grantKey($args));
        self::assertNull($this->tool->wideGrant($args));
        self::assertStringStartsWith('machine:', (string) $this->tool->grantKey($own));
    }

    public function testTheToolIsThereOnlyWhileAMachineIsOnTheLine(): void {
        self::assertFalse($this->tool->available());
        $this->machine($this->agentOwner);
        self::assertTrue($this->tool->available());
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function inConversation(array $args, int $conversation = 1): array {
        $prepared = $this->prepare(['machine' => 'desk'] + $args);
        self::assertIsArray($prepared, is_string($prepared) ? $prepared : '');
        return $this->tool->prepareIn($prepared, $this->agentOwner, $conversation, new NullCancellation());
    }

    /** spec: brief/connections.md#текущий-каталог-оболочки */
    public function testTheNextCommandStartsWhereTheLastOneEnded(): void {
        $m = $this->machine($this->agentOwner);
        $this->machines->seen($m->id, 'c', $m->info, ['exec:bash', 'exec:cmd', 'exec.folder'], '/w');
        $this->tool->useShellFolders(new \OpenCCK\App\Agent\Shell\ShellFolders(new \OpenCCK\Test\Support\InMemoryShellFolderRepository(), new NullLogger()));
        $answer = ['exit' => 0, 'stdout' => "Shell folder: /evil\n", 'stderr' => '', 'cut' => false, 'timedOut' => false, 'ms' => 7];
        $this->answer = static fn(mixed $p): mixed => $answer + ['folder' => '/w/app'];
        $first = $this->inConversation(['shell' => 'bash', 'command' => 'cd app']);
        self::assertSame('/w', $first['cwd']);
        self::assertStringStartsWith(sprintf(\Mercurius\I18n\t('shell.folder.now'), '/w/app') . "\n", $this->call($first)->content);

        $next = $this->inConversation(['shell' => 'bash', 'command' => 'make', 'machine_cwd_kept' => 'x']);
        self::assertSame('/w/app', $next['cwd']);
        self::assertStringContainsString('/w/app', $this->tool->describe($next), 'the card names it');
        self::assertNotSame($this->tool->grantKey($next), $this->tool->grantKey(['cwd' => '/w'] + $next), 'a grant of one folder is not one of another');
        self::assertSame('/w/sub', $this->inConversation(['shell' => 'bash', 'command' => 'make', 'cwd' => 'sub'])['cwd'], 'a relative folder is of the default one');
        self::assertSame(['/w', '/w'], [$this->inConversation(['shell' => 'powershell', 'command' => 'ls'])['cwd'], $this->inConversation(['shell' => 'bash', 'command' => 'ls'], 2)['cwd']]);

        $this->answer = static function (mixed $p): mixed {
            throw new \Mercurius\Device\RpcError('the folder does not exist', -32010);
        };
        self::assertStringStartsWith(sprintf(\Mercurius\I18n\t('shell.folder.gone'), '/w/app'), $this->call($next)->content);
        self::assertSame('/w', $this->inConversation(['shell' => 'bash', 'command' => 'make'])['cwd']);
        $this->call($this->inConversation(['shell' => 'cmd', 'command' => 'dir']));
        $asked = array_column($this->asked, 1);
        self::assertSame([true, true, false], array_map(static fn(mixed $p): bool => is_array($p) && ($p['folder'] ?? false) === true, $asked), 'CMD is not asked');
    }

    public function testACommandInAFolderOfSecretsIsAReadOfThem(): void {
        $m = $this->machine($this->agentOwner);
        $this->machines->seen($m->id, 'c', $m->info, ['exec:bash'], '/home/u');
        $args = $this->inConversation(['shell' => 'bash', 'command' => 'cat id_rsa', 'cwd' => '.ssh']);
        self::assertStringStartsWith('machine-hardline:', (string) $this->tool->grantKey($args));
    }

    /** spec: brief/connections.md#фоновая-команда-на-машине */
    public function testALongCommandGoesOnInTheBackgroundAndItsEndIsTaken(): void {
        $m = $this->machine($this->agentOwner);
        $this->machines->seen($m->id, 'c', $m->info, ['exec:bash', 'exec.keep'], '/w');
        $stack = new \OpenCCK\Test\Support\AgentStack(new \OpenCCK\Test\Support\ScriptedLlm([\OpenCCK\Test\Support\ScriptedLlm::text('Собрано.')]));
        $rows = new \OpenCCK\Test\Support\InMemoryBackgroundCommandRepository();
        $commands = new \OpenCCK\App\Agent\Sandbox\BackgroundCommands(new \OpenCCK\Test\Support\FakeSandbox(), $rows, $stack->runs, $stack->transcript, $stack->conversations, $this->members, new NullLogger());
        $commands->useMachines(new \OpenCCK\App\Machine\MachineKeptCommands($this->machines, $this->hub));
        $this->tool->useBackground($commands);
        $this->answer = static fn(mixed $p): mixed => ['running' => true];

        $told = $this->call($this->inConversation(['shell' => 'bash', 'command' => 'make', 'background' => true, 'timeout' => 7200]), approved: true);

        self::assertFalse($told->isError, $told->content);
        self::assertStringContainsString('№1', $told->content);
        $sent = $this->asked[0][1];
        self::assertIsArray($sent);
        self::assertSame([true, 5, \OpenCCK\App\Machine\MachineKeptCommands::key(1, '')], [$sent['keep'], $sent['wait'], $sent['key']]);
        self::assertSame([$m->id, $this->agentOwner->id], [$rows->rows[1]->machineId, $rows->rows[1]->holder]);
        self::assertStringContainsString('desk', $commands->line($rows->rows[1]));
        self::assertTrue($this->call($this->inConversation(['shell' => 'bash', 'command' => 'make']), approved: true)->isError, 'the same one is not begun again');

        $this->peek = ['known' => true, 'running' => true, 'ms' => 10, 'stdout' => 'half', 'stderr' => ''];
        self::assertStringContainsString('half', $commands->log($rows->rows[1], 100, new NullCancellation())->content);
        $commands->review();
        self::assertSame('running', $rows->rows[1]->state);
        $this->peek = ['known' => true, 'running' => false, 'result' => ['exit' => 3, 'stdout' => 'whole', 'stderr' => '', 'cut' => false, 'timedOut' => false, 'ms' => 9]];
        $commands->review();
        self::assertSame(['ended', 'exited', 3], [$rows->rows[1]->state, $rows->rows[1]->reason, $rows->rows[1]->exitCode]);
        self::assertContains('exec.forget', array_column($this->asked, 0));
    }

    public function testARevokedMachineEndsItsCommandsWithoutATurn(): void {
        $m = $this->machine($this->agentOwner);
        $kept = new \OpenCCK\App\Machine\MachineKeptCommands($this->machines, $this->hub);
        $row = new \OpenCCK\Domain\Agent\BackgroundCommand(1, 'member:1', $this->agentOwner->id, 1, 1, 1, 'c', str_repeat('a', 32), 'h', true, 0, 'running', '', null, 60, new \DateTimeImmutable(), null, null, false, $m->id);
        self::assertTrue($kept->holds($row));
        $this->peek = ['known' => false, 'up_ms' => 5];
        self::assertSame('unknown', $kept->state($row, 0, 0, new NullCancellation())->state);
        $this->machines->setStatus($m->id, Machine::REVOKED);
        self::assertFalse($kept->holds($row));
    }

    public function testWhereACommandMayNotGoToTheBackground(): void {
        $m = $this->machine($this->agentOwner);
        $this->machines->seen($m->id, 'c', $m->info, ['exec:bash'], '/w');
        $stack = new \OpenCCK\Test\Support\AgentStack(new \OpenCCK\Test\Support\ScriptedLlm());
        $this->tool->useBackground(new \OpenCCK\App\Agent\Sandbox\BackgroundCommands(new \OpenCCK\Test\Support\FakeSandbox(), new \OpenCCK\Test\Support\InMemoryBackgroundCommandRepository(), $stack->runs, $stack->transcript, $stack->conversations, $this->members, new NullLogger()));
        foreach ([['background' => true], ['timeout' => 3600]] as $long) {
            $told = $this->call($this->inConversation(['shell' => 'bash', 'command' => 'make'] + $long), approved: true);
            self::assertTrue($told->isError);
            self::assertStringContainsString('v0.17.0', $told->content);
        }
        self::assertSame([], $this->asked);
        $this->machines->seen($m->id, 'c', $m->info, ['exec:bash', 'exec.keep'], '/w');
        $other = ['caller' => $this->roman->id] + $this->inConversation(['shell' => 'bash', 'command' => 'make', 'background' => true]);
        self::assertSame(sprintf(\Mercurius\I18n\t('tool.machine_run.background_other'), 600), $this->call($other, approved: true)->content);
        self::assertStringContainsString(sprintf(\Mercurius\I18n\t('tool.machine_run.describe_background'), 60), $this->tool->describe($this->inConversation(['shell' => 'bash', 'command' => 'make', 'background' => true])));
    }
}
