<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Amp\NullCancellation;
use OpenCCK\App\Agent\Tool\Machines\MachineRunTool;
use OpenCCK\App\Agent\Tool\Machines\MachinesTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Machine\MachineConsole;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Machine\MachineRunContext;
use OpenCCK\App\Machine\MachineShares;
use OpenCCK\App\Machine\MachineTarget;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\InMemoryCommandAuditRepository;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\MemoryDeviceTransport;
use OpenCCK\CommandPolicy\CmdCommandClassifier;
use OpenCCK\CommandPolicy\PowerShellCommandClassifier;
use OpenCCK\CommandPolicy\SshCommandClassifier;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Member 2 keeps a machine with a folder of project 5. Members 1, 2 and 3 write there, member 4 only reads.
 *
 * spec: brief/connections.md#машина-участника-для-проекта
 */
final class MachineSharesTest extends TestCase {
    private InMemoryMachineRepository $machines;
    private MachineHub $hub;
    private MachineShares $shares;
    private Machine $desk;
    /** @var list<int> */
    private array $writers = [1, 2, 3];

    protected function setUp(): void {
        parent::setUp();
        $this->machines = new InMemoryMachineRepository();
        $this->hub = new MachineHub();
        $this->shares = new MachineShares($this->machines, fn(int $member, int $project): bool => $project === 5 && in_array($member, $this->writers, true));
        $this->desk = $this->machine(2, null);
        $this->machines->seen($this->desk->id, 'c', $this->desk->info, [], '/home/u', [5 => '/home/u/web', 6 => '/home/u/six']);
    }

    private function machine(int $holder, ?int $project, string $name = 'desk'): Machine {
        $m = $this->machines->add($holder, $project, $name, Machine::TYPE_MACHINE, 'SHA256:' . bin2hex(random_bytes(32)), 'k', ['os' => 'linux', 'arch' => 'amd64', 'host' => 'secret-host', 'user' => 'secret-user'], Machine::ACTIVE, '42', null);
        [$server] = MemoryDeviceTransport::pair();
        $this->hub->attach($m->id, new \Mercurius\Device\Session($server, new \Mercurius\Device\LinkParams(), static fn() => null));
        return $m;
    }

    private static function member(int $id): Member {
        return new Member(max(1, $id), MemberType::Human, Role::user(), null);
    }

    private static function policy(string $context, bool $readOnly = false): MemberPolicy {
        return (new MemberPolicy(null, new RunLimits(10, 1000, 60, 30), null, true, readOnly: $readOnly))->withMcpContext($context);
    }

    /** @return list<int> */
    private function ids(int $member, ?int $project): array {
        return array_map(static fn(Machine $m): int => $m->id, $this->shares->of($member, $project));
    }

    public function testAMachineIsSharedByTheFolderOfAProjectOnly(): void {
        self::assertSame([$this->desk->id], $this->ids(3, 5));
        self::assertSame([], $this->ids(2, 5), 'their own machine is no shared one');
        self::assertSame([], $this->ids(4, 5), 'a reader of the project');
        self::assertSame([], $this->ids(3, 6), 'a project neither writes in');
        self::assertSame([], $this->ids(3, 7), 'no folder of the project');
        self::assertSame([], $this->ids(1, null), 'a private context has no project');

        $this->writers = [1, 3];
        self::assertSame([], $this->ids(3, 5), 'the client names the numbers of projects itself: its holder must write there');
        $this->writers = [1, 2, 3];
        $this->machines->blockProject($this->desk->id, 5, true);
        self::assertSame([], $this->ids(3, 5), 'the project gave the folder up');
    }

    public function testACallOnItWaitsForItsHolderEvenToRead(): void {
        $tool = new MachineRunTool(new MachineConsole($this->machines, $this->hub, new InMemoryCommandAuditRepository(), new SshCommandClassifier(), new CmdCommandClassifier(), new PowerShellCommandClassifier(), new NullLogger()), $this->machines, $this->hub, new InMemoryMemberRepository());
        $tool->useShares($this->shares);
        $no = new NullCancellation();
        $asked = ['machine' => 'desk', 'shell' => 'bash', 'command' => 'ls'];

        $fixed = $tool->prepare($asked, self::member(3), self::policy('project:5'), $no);
        self::assertIsArray($fixed);
        self::assertSame([$this->desk->id, 2, 3, '/home/u/web'], [$fixed['machine_id'], $fixed['holder'], $fixed['caller'], $fixed['cwd'] ?? null]);
        self::assertSame(DangerClass::Irreversible, $tool->danger($fixed));
        self::assertStringStartsWith('machine-held:', (string) $tool->grantKey($fixed));
        self::assertNull($tool->wideGrant($fixed));

        $own = $tool->prepare($asked + ['machine_shared' => true], self::member(2), self::policy('project:5'), $no);
        self::assertIsArray($own);
        self::assertSame(DangerClass::Read, $tool->danger($own), 'the mark is not the word of a model');

        self::assertIsString($tool->prepare($asked, self::member(4), self::policy('project:5', true), $no));
        self::assertIsString($tool->prepare($asked, self::member(3), self::policy('project:5', true), $no), 'a run that only reads');
        self::assertIsString($tool->prepare($asked, self::member(3), self::policy('member:3'), $no));
        self::assertIsString((new MachineTarget($this->machines, $this->hub))->fix([], 'desk', self::member(3), self::policy('project:5')), 'a tool that shares nothing: sound, net, skills');
    }

    public function testTheirOwnMachineComesFirstByName(): void {
        $mine = $this->machine(3, 5);
        $fixed = (new MachineTarget($this->machines, $this->hub, $this->shares))->fix([], 'desk', self::member(3), self::policy('project:5'));
        self::assertIsArray($fixed);
        self::assertSame($mine->id, $fixed['machine_id']);
        self::assertArrayNotHasKey('machine_shared', $fixed);
    }

    public function testTheAgentHearsOfItWithoutThePathTheHostAndTheUser(): void {
        $context = new MachineRunContext($this->machines, $this->hub);
        $text = static fn(Member $member, MemberPolicy $policy): string => implode("\n", array_map(static fn(\OpenCCK\App\Machine\MachineLine $l): string => $l->text, $context->lines($member, $policy)));
        $context->useShares($this->shares, static fn(int $id): string => 'Ann #' . $id);
        $tool = new MachinesTool($this->machines, $this->hub);
        $tool->useShares($this->shares, static fn(int $id): string => 'Ann #' . $id);
        $policy = self::policy('project:5');
        $listed = $tool->execute([], new ToolContext(1, 1, self::member(3), new NullCancellation(), $policy))->content;

        foreach ([$text(self::member(3), $policy), $listed] as $shown) {
            self::assertStringContainsString('desk', $shown);
            self::assertStringContainsString('Ann #2', $shown);
            foreach (['/home/u', 'secret-host', 'secret-user'] as $hidden) {
                self::assertStringNotContainsString($hidden, $shown);
            }
        }
        self::assertSame('', $text(self::member(4), self::policy('project:5', true)));
        self::assertStringContainsString('/home/u/web', $text(self::member(2), $policy), 'the holder sees the path');
    }
}
