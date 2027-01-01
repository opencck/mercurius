<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Device\LinkParams;
use Mercurius\Device\Session;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Agent\ChangeNotices;
use OpenCCK\App\Machine\MachineLine;
use OpenCCK\App\Machine\MachineRunContext;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryChangeNoticeRepository;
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

        $own = self::text($context, $this->agentOwner, self::policy('member:' . $this->agentOwner->id));
        self::assertStringContainsString('desk', $own);
        self::assertStringContainsString('windows', $own);
        self::assertStringContainsString('C:\\Users\\u', $own);
        self::assertStringNotContainsString('sleepy', $own, 'not on the line');
        self::assertStringNotContainsString('waiting', $own, 'not active');

        self::assertStringContainsString('D:\\game', self::text($context, $this->agentOwner, self::policy('project:5')), 'the project folder in the project');
        self::assertSame('', self::text($context, $this->agentOwner, self::policy('project:6')), 'no machine there');
        $shared = self::text($context, $this->agentOwner, self::policy('project:5'), true);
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
        $own = self::text($context, $this->agentOwner, self::policy('member:' . $this->agentOwner->id));
        self::assertStringContainsString('lint — ' . str_repeat('x', 79) . '…', $own, 'a long description is cut');
        $this->machines->seen($desk->id, 'c', $desk->info, [], 'C:\\w', [5 => 'D:\\game']);
        $inProject = self::text($context, $this->agentOwner, self::policy('project:5'));
        self::assertStringContainsString('s15 — skill 15', $inProject);
        self::assertStringNotContainsString('s16', $inProject, 'at most fifteen are named');
        self::assertStringContainsString('2', substr($inProject, (int) strpos($inProject, 's15')));
    }

    public function testAReaderOfAProjectHearsOnlyOfTheirOwnMachines(): void {
        $this->machine($this->roman, 5, 'romans');
        $context = new MachineRunContext($this->machines, $this->hub);

        self::assertSame('', self::text($context, $this->agentOwner, self::policy('project:5', true)));
        self::assertStringContainsString('romans', self::text($context, $this->agentOwner, self::policy('project:5')));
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

    private static function text(MachineRunContext $context, Member $member, MemberPolicy $policy, bool $shared = false): string {
        return implode("\n", array_map(static fn(MachineLine $l): string => $l->text, $context->lines($member, $policy, $shared)));
    }

    /** spec: brief/agent-loop.md#объявления-изменений — what changes by itself is not in the line */
    public function testTheLineDoesNotFollowLossesAndHoldsNoPathInASharedConversation(): void {
        $desk = $this->machine($this->agentOwner, null, 'desk');
        $this->machines->seen($desk->id, 'c', $desk->info, [], 'C:\\Users\\u', []);
        $context = new MachineRunContext($this->machines, $this->hub);
        $context->useMcp(static fn(): array => ['gh']);
        $policy = self::policy('member:' . $this->agentOwner->id);
        $before = $context->lines($this->agentOwner, $policy);
        for ($i = 0; $i < 4; $i++) {
            $session = $this->hub->session($desk->id);
            self::assertNotNull($session);
            $this->hub->detach($desk->id, $session);
            [$server] = MemoryDeviceTransport::pair();
            $this->hub->attach($desk->id, new Session($server, new LinkParams(), static fn() => null));
        }
        self::assertSame(4, $this->hub->losses($desk->id));
        self::assertEquals($before, $context->lines($this->agentOwner, $policy));
        $shared = $context->lines($this->agentOwner, $policy, true)[0] ?? self::fail();
        self::assertStringNotContainsString('C:\\', $shared->text);
        self::assertNotSame($before[0]->print(), $shared->print());
    }

    private static function stack(): AgentStack {
        return new AgentStack(new ScriptedLlm(array_fill(0, 6, ScriptedLlm::text('ok'))));
    }

    /**
     * Says the texts one by one with the machines of each and gives what the model got.
     *
     * @param list<list<MachineLine>> $steps
     * @param (\Closure(int, AgentStack): void)|null $before the number of the step
     * @return list<string>
     */
    private static function turns(array $steps, ?\Closure $before = null, ?AgentStack $stack = null): array {
        $stack ??= self::stack();
        $llm = $stack->llm;
        $turns = [];
        foreach ($steps as $i => $lines) {
            $stack->scheduler->useMachines(static fn(): array => $lines);
            if ($before !== null) {
                $before($i, $stack);
            }
            $stack->say('ход ' . $i);
            $stack->scheduler->awaitIdle();
            $request = array_slice($llm->requests, -1)[0] ?? null;
            $turns[] = $request === null ? '' : (array_slice($request->messages, -1)[0] ?? \Mercurius\Llm\Message::user(''))->content;
        }
        return $turns;
    }

    public function testOnlyTheDifferenceOfMachinesIsTold(): void {
        $desk = new MachineLine(1, 'desk', 'desk (#1) C:\\u');
        $lap = new MachineLine(2, 'lap', 'lap (#2)');
        $stack = self::stack();
        $turns = self::turns([[$desk], [$desk], [$desk, $lap], [new MachineLine(1, 'desk', 'desk (#1) D:\\u'), $lap], [$lap], []], null, $stack);

        self::assertStringContainsString(\Mercurius\I18n\t('machine.context.head'), $turns[0]);
        self::assertStringContainsString('<untrusted-data source="machines">', $turns[0], 'the folders are the words of the machine');
        self::assertSame('ход 1', $turns[1], 'nothing changed — nothing said');
        self::assertStringContainsString('lap (#2)', $turns[2]);
        self::assertStringNotContainsString('desk', $turns[2], 'only what came');
        self::assertStringContainsString(sprintf(\Mercurius\I18n\t('machine.context.updated'), 'desk (#1) D:\\u'), $turns[3]);
        self::assertStringContainsString(sprintf(\Mercurius\I18n\t('machine.context.removed'), 'desk (#1)'), $turns[4]);
        self::assertStringContainsString(\Mercurius\I18n\t('machine.context.gone'), $turns[5]);
        self::assertSame('ход 2', \OpenCCK\App\Agent\MemberWords::of($turns[2]));
        self::assertSame([['machines'], [], ['machines']], array_map(static fn(?\OpenCCK\Domain\Agent\MessageView $v): ?array => $v?->blocks, array_slice($stack->transcript->views, 0, 3)));
        foreach ($stack->changes->notices as $notice) {
            self::assertStringNotContainsString(':\\', implode(' ', $notice->told), 'no path is kept');
        }
    }

    public function testMachinesAreToldAgainAfterACompaction(): void {
        $desk = [new MachineLine(1, 'desk', 'desk (#1)')];
        $turns = self::turns([$desk, $desk, $desk], static function (int $i, AgentStack $stack): void {
            if ($i === 1) {
                $stack->conversations->saveSummary(1, 'итог', count($stack->transcript->messages));
            }
        });
        self::assertStringContainsString(\Mercurius\I18n\t('machine.context.again'), $turns[1]);
        self::assertStringContainsString('desk (#1)', $turns[1]);
        self::assertSame('ход 2', $turns[2], 'once');
    }

    public function testASharedConversationNamesWhoseMachinesTheyAre(): void {
        $notices = new ChangeNotices(new InMemoryChangeNoticeRepository());
        $note = $notices->machines($this->roman, 5, [new MachineLine(1, 'desk', 'desk (#1)')], 0, true);
        self::assertStringContainsString(sprintf(\Mercurius\I18n\t('machine.context.of_member'), 'Roman'), $note['text'] ?? '');
        $own = $notices->machines($this->roman, 5, [new MachineLine(1, 'desk', 'desk (#1)')], 0, false);
        self::assertStringNotContainsString('Roman', $own['text'] ?? '');
    }
}
