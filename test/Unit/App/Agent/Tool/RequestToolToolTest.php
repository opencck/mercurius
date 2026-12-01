<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Tool\Agents\RequestToolTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolRegistry;
use OpenCCK\App\Service\PolicyService;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\ParticipantPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberKind;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeTool;
use OpenCCK\App\Service\ProjectPolicies;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryPolicyRepository;
use OpenCCK\Test\Support\InMemoryProjectPolicyRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use Psr\Log\NullLogger;

/**
 * A participant without a tool asks the owner for it: a card, and the tool is theirs for good once the owner agrees.
 */
final class RequestToolToolTest extends AsyncTestCase {
    private ToolRegistry $registry;
    private PolicyService $policies;
    private RequestToolTool $tool;
    private Member $agent;

    protected function setUp(): void {
        parent::setUp();
        $this->registry = new ToolRegistry();
        $this->registry->register(new FakeTool('peer_links'));
        $this->registry->register(new FakeTool('read_file'));
        $this->policies = new PolicyService(new InMemoryPolicyRepository(), new RunLimits(30, 100_000, 900, 120));
        $this->tool = new RequestToolTool($this->registry, $this->policies);
        $this->registry->register($this->tool);
        $this->agent = new Member(7, MemberKind::Agent, Role::admin(), 'mercurius-second');
    }

    private function context(): ToolContext {
        return new ToolContext(1, 1, $this->agent, new NullCancellation(), $this->policies->forPrincipal($this->agent), approved: true);
    }

    public function testItAsksTheOwnerWithACardAndTheReason(): void {
        $args = ['tool' => 'peer_links', 'reason' => 'открыть подключение к neighbour'];

        self::assertSame(DangerClass::Irreversible, $this->tool->danger($args));
        self::assertSame('tool-grant:peer_links', $this->tool->grantKey($args), 'the grant is for this tool, not for asking for any');
        self::assertStringContainsString('peer_links', $this->tool->describe($args));
        self::assertStringContainsString('открыть подключение к neighbour', $this->tool->describe($args));
        /** @var array{properties: array{tool: array{enum: list<string>}}} $schema */
        $schema = $this->tool->definition()->parameters;
        self::assertSame(['peer_links', 'read_file'], $schema['properties']['tool']['enum'], 'any tool but itself');
    }

    public function testTheToolIsTheParticipantsForGoodOnceApproved(): void {
        self::assertFalse($this->policies->forPrincipal($this->agent)->allowsTool('peer_links'));

        $result = $this->tool->execute(['tool' => 'peer_links', 'reason' => 'нужно'], $this->context());

        self::assertFalse($result->isError);
        self::assertTrue($this->policies->forPrincipal($this->agent)->allowsTool('peer_links'));
        self::assertSame('peer_links', $this->tool->grantedTool(['tool' => 'peer_links']));
        $this->tool->execute(['tool' => 'read_file', 'reason' => 'ещё'], $this->context());
        self::assertTrue($this->policies->forPrincipal($this->agent)->allowsTool('peer_links'), 'earlier grants stay');
    }

    public function testAnUnknownOrHeldToolIsNotAsked(): void {
        self::assertTrue($this->tool->execute(['tool' => 'rm_rf', 'reason' => 'x'], $this->context())->isError);
        $this->policies->update($this->agent, ['tools' => ['read_file']]);
        self::assertStringContainsString('read_file', $this->tool->execute(['tool' => 'read_file', 'reason' => 'x'], $this->context())->content);
    }

    /**
     * spec: brief/network.md#участник-просит-инструмент — in a project a run works with the project's rights: the tool
     *       goes there, not to the participant's own rights the run does not read
     */
    public function testInAProjectTheToolGoesToTheProjectsRights(): void {
        $projects = new InMemoryProjectRepository();
        $project = $projects->create('Сайты', '');
        $rights = new ProjectPolicies(new InMemoryProjectPolicyRepository(), $projects, new InMemoryMemberRepository(), $this->policies, $this->registry->names(...), new NullLogger());
        $rights->revoke($project, 'peer_links');
        $this->tool->useProjects($rights, $projects);
        // the participant has the tool for themselves; the project does not
        $this->policies->update($this->agent, ['tools' => ['peer_links', 'read_file']]);
        $run = $rights->of($project)->withMcpContext('project:' . $project->id);
        self::assertFalse($run->allowsTool('peer_links'));
        $context = new ToolContext(1, 1, $this->agent, new NullCancellation(), $run, approved: true);

        $result = $this->tool->execute(['tool' => 'peer_links', 'reason' => 'нужно'], $context);

        self::assertFalse($result->isError);
        self::assertStringContainsString('Сайты', $result->content, 'the answer names where the tool went');
        self::assertTrue($rights->of($project)->allowsTool('peer_links'), 'the next run of the project has it too');
    }

    /** A tool the participant has but this run lacks is not "available already": the answer says it is added now. */
    public function testAToolHiddenFromTheRunIsAddedNotAvailableAlready(): void {
        $this->policies->update($this->agent, ['tools' => ['peer_links']]);
        $run = new ParticipantPolicy([], new RunLimits(30, 1000, 900, 120), null, false);
        $hidden = $this->tool->execute(['tool' => 'peer_links', 'reason' => 'x'], new ToolContext(1, 1, $this->agent, new NullCancellation(), $run, approved: true));
        $there = $this->tool->execute(['tool' => 'peer_links', 'reason' => 'x'], $this->context());

        self::assertNotSame($there->content, $hidden->content);
        self::assertSame(sprintf(\Mercurius\I18n\t('tool.request_tool.in_run'), 'peer_links'), $hidden->content);
        self::assertSame(sprintf(\Mercurius\I18n\t('tool.request_tool.already'), 'peer_links'), $there->content);
    }

    public function testEveryParticipantSeesItButTheOwner(): void {
        self::assertContains(RequestToolTool::NAME, $this->registry->names(new ParticipantPolicy([], new RunLimits(30, 1000, 900, 120), null, false)));
        self::assertNotContains(RequestToolTool::NAME, $this->registry->names(new ParticipantPolicy(null, new RunLimits(30, 1000, 900, 120), null, true)), 'the owner has every tool');
    }
}
