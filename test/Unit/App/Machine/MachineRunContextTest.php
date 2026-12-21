<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Device\LinkParams;
use Mercurius\Device\Session;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Machine\MachineRunContext;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\MemoryDeviceTransport;
use OpenCCK\Test\Support\ScriptedLlm;

/**
 * spec: brief/connections.md#рабочий-каталог-машины — the agent knows of the machines it can work on from the context
 *       of the run: one line per usable machine, its system and default folder, as data
 */
final class MachineRunContextTest extends AsyncTestCase {
    private InMemoryMachineRepository $machines;
    private MachineHub $hub;
    private Member $agentOwner;
    private Member $roman;

    protected function setUp(): void {
        parent::setUp();
        $this->machines = new InMemoryMachineRepository();
        $this->hub = new MachineHub();
        $members = new InMemoryMemberRepository();
        $this->agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $roman = $members->createVisitor('telegram', '77', 'Roman');
        $this->roman = $members->decideVisitor($roman->id, Role::user(), MemberStatus::Active) ?? $roman;
    }

    private function machine(Member $holder, ?int $project, string $name, bool $online = true, string $status = Machine::ACTIVE): Machine {
        $m = $this->machines->add($holder->id, $project, $name, Machine::TYPE_MACHINE, 'SHA256:' . bin2hex(random_bytes(32)), 'k', ['os' => 'windows', 'arch' => 'amd64', 'host' => $name, 'user' => 'u'], $status, '42', null);
        if ($online) {
            [$server] = MemoryDeviceTransport::pair();
            $this->hub->attach($m->id, new Session($server, new LinkParams(), static fn() => null));
        }
        return $m;
    }

    private static function policy(string $context, bool $readOnly = false): MemberPolicy {
        return (new MemberPolicy(null, new RunLimits(10, 1000, 60, 30), null, true, readOnly: $readOnly))->withMcpContext($context);
    }

    public function testOneLinePerUsableMachineWithItsDefaultFolder(): void {
        $desk = $this->machine($this->agentOwner, null, 'desk');
        $this->machines->seen($desk->id, 'c', $desk->info, [], 'C:\\Users\\u', [5 => 'D:\\game']);
        $this->machine($this->agentOwner, null, 'sleepy', online: false);
        $this->machine($this->agentOwner, null, 'waiting', status: Machine::PENDING);
        $context = new MachineRunContext($this->machines, $this->hub);

        $own = $context->text($this->agentOwner, self::policy('member:' . $this->agentOwner->id));
        self::assertStringContainsString('desk', $own);
        self::assertStringContainsString('windows', $own);
        self::assertStringContainsString('C:\\Users\\u', $own);
        self::assertStringContainsString('<untrusted-data source="machines">', $own, 'the folders are the words of the machine');
        self::assertStringNotContainsString('sleepy', $own, 'not on the line');
        self::assertStringNotContainsString('waiting', $own, 'not active');

        self::assertStringContainsString('D:\\game', $context->text($this->agentOwner, self::policy('project:5')), 'the project folder in the project');
        self::assertSame('', $context->text($this->agentOwner, self::policy('project:6')), 'no machine there');
        $shared = $context->text($this->agentOwner, self::policy('project:5'), true);
        self::assertStringContainsString('desk', $shared);
        self::assertStringNotContainsString('D:\game', $shared, 'a shared chat does not see the paths of a member');
    }

    /** spec: brief/skills-mcp.md#раскрытие-по-проводу — the skills of a machine come next to its line, as data */
    public function testTheSkillsOfAMachineComeNextToItsLine(): void {
        $desk = $this->machine($this->agentOwner, null, 'desk');
        $context = new MachineRunContext($this->machines, $this->hub);
        $many = [];
        for ($i = 1; $i <= 17; $i++) {
            $many[] = ['name' => 's' . $i, 'description' => 'skill ' . $i];
        }
        $context->useSkills(static fn(Member $m, ?int $project): array => $project === null
            ? [$desk->id => [['name' => 'lint', 'description' => str_repeat('x', 100)]]]
            : [$desk->id => $many]);
        $own = $context->text($this->agentOwner, self::policy('member:' . $this->agentOwner->id));
        self::assertStringContainsString('lint — ' . str_repeat('x', 79) . '…', $own, 'a long description is cut');
        self::assertLessThan(strpos($own, '</untrusted-data>'), strpos($own, 'lint'), 'the skills are inside the data of the machines');
        $this->machines->seen($desk->id, 'c', $desk->info, [], 'C:\\w', [5 => 'D:\\game']);
        $inProject = $context->text($this->agentOwner, self::policy('project:5'));
        self::assertStringContainsString('s15 — skill 15', $inProject);
        self::assertStringNotContainsString('s16', $inProject, 'at most fifteen are named');
        self::assertStringContainsString('2', substr($inProject, (int) strpos($inProject, 's15')));
    }

    public function testAReaderOfAProjectHearsOnlyOfTheirOwnMachines(): void {
        $this->machine($this->roman, 5, 'romans');
        $context = new MachineRunContext($this->machines, $this->hub);

        self::assertSame('', $context->text($this->agentOwner, self::policy('project:5', true)));
        self::assertStringContainsString('romans', $context->text($this->agentOwner, self::policy('project:5')));
    }

    public function testTheToolShowsTheFolders(): void {
        $desk = $this->machine($this->agentOwner, null, 'desk');
        self::assertStringNotContainsString('C:\\', MachineRunContext::folders($desk, null));
        $this->machines->seen($desk->id, 'c', $desk->info, [], 'C:\\Users\\u', [5 => 'D:\\game']);
        $desk = $this->machines->byId($desk->id);
        self::assertNotNull($desk);

        $line = MachineRunContext::folders($desk, 5);
        self::assertStringContainsString('D:\\game', $line);
        self::assertStringContainsString('C:\\Users\\u', $line);
        self::assertStringContainsString('#5', $line);
    }

    public function testTheRunIsToldWhenTheMachinesChange(): void {
        $llm = new ScriptedLlm([ScriptedLlm::text('ok'), ScriptedLlm::text('ok'), ScriptedLlm::text('ok')]);
        $stack = new AgentStack($llm);
        $lines = 'MACHINE desk C:\\Users\\u';
        $stack->scheduler->useMachines(static function () use (&$lines): string {
            return $lines;
        });

        $turns = [];
        foreach (['первый', 'второй', 'третий'] as $i => $text) {
            if ($i === 2) {
                $lines = '';
            }
            $stack->say($text);
            $stack->scheduler->awaitIdle();
            $requests = $llm->requests;
            $last = end($requests);
            self::assertNotFalse($last);
            $messages = $last->messages;
            $turn = end($messages);
            self::assertNotFalse($turn);
            $turns[] = $turn->content;
        }

        self::assertStringContainsString('MACHINE desk', $turns[0], 'the first run hears of the machine');
        self::assertStringNotContainsString('MACHINE desk', $turns[1], 'nothing changed — nothing said');
        self::assertStringContainsString(\Mercurius\I18n\t('machine.context.gone'), $turns[2], 'the machine went away');
    }
}
