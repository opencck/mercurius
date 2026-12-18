<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use InvalidArgumentException;
use OpenCCK\App\Service\PolicyService;
use OpenCCK\App\Service\ProjectPolicy;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Test\Support\InMemoryPolicyRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryProjectPolicyRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The rights of a project: never above its owner's, changed only within them, narrowed when the owner loses a right.
 *
 * spec: brief/members.md#политика-проекта
 */
final class ProjectPolicyTest extends TestCase {
    private const TOOLS = ['read_file', 'web_read', 'ssh_run', 'http_request'];

    private InMemoryProjectRepository $projects;
    private InMemoryMemberRepository $members;
    private InMemoryProjectPolicyRepository $stored;
    private PolicyService $policies;
    private ProjectPolicy $rights;
    private Member $alice;
    private Member $bob;
    private Project $project;

    protected function setUp(): void {
        $this->projects = new InMemoryProjectRepository();
        $this->members = new InMemoryMemberRepository();
        $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->policies = new PolicyService(new InMemoryPolicyRepository(), new RunLimits(30, 1_000_000, 900, 120));
        $this->alice = $this->member('51', 'Алиса');
        $this->bob = $this->member('52', 'Боб');
        $this->policies->update($this->alice, ['tools' => ['read_file', 'web_read', 'ssh_run'], 'token_budget' => 200_000]);
        $this->policies->update($this->bob, ['tools' => ['read_file']]);
        $this->stored = new InMemoryProjectPolicyRepository();
        $this->rights = new ProjectPolicy(
            $this->stored,
            $this->projects,
            $this->members,
            $this->policies,
            static fn(MemberPolicy $p): array => array_values(array_filter(self::TOOLS, $p->allowsTool(...))),
            new NullLogger(),
        );
        $this->project = $this->projects->create('Новости', '', $this->alice->id);
    }

    private static function memory(MemberPolicy $policy): ?int {
        $sandbox = $policy->sandbox;
        return $sandbox === null ? null : $sandbox->memoryBytes;
    }

    private function member(string $id, string $name): Member {
        $visitor = $this->members->createVisitor('telegram', $id, $name);
        return $this->members->decideVisitor($visitor->id, Role::user(), MemberStatus::Active) ?? throw new \RuntimeException('no member');
    }

    public function testANewProjectHasTheRightsOfItsAgentOwner(): void {
        $policy = $this->rights->of($this->project);

        // the agent owner's tools: chat_model comes with the permission models
        self::assertSame(['read_file', 'web_read', 'ssh_run', 'chat_model'], $policy->tools);
        self::assertSame(200_000, $policy->run->tokenBudget);
    }

    /** spec: brief/client-app.md#чтения-разделов-управления — the rights as rows for the page of the project */
    public function testTheRightsAreRowsOfToolsAndLimits(): void {
        $this->rights->limit($this->project, 'token_budget', 50_000);

        $rows = $this->rights->entries($this->project);

        self::assertSame(['key' => 'tools', 'value' => 'read_file, web_read, ssh_run'], $rows[0]);
        self::assertContains(['key' => 'token_budget', 'value' => '50000'], $rows);
    }

    public function testAProjectDoesNotGetAToolItsAgentOwnerHasNot(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('http_request');

        $this->rights->grant($this->project, 'http_request');
    }

    public function testTheAgentOwnerNarrowsTheProjectAndALimitAboveTheirOwnIsRefused(): void {
        $this->rights->revoke($this->project, 'ssh_run');
        $this->rights->limit($this->project, 'token_budget', 50_000);

        $policy = $this->rights->of($this->project);
        self::assertSame(['read_file', 'web_read'], $policy->tools);
        self::assertSame(50_000, $policy->run->tokenBudget);
        try {
            $this->rights->limit($this->project, 'token_budget', 300_000);
            self::fail('a limit above the owner\'s is refused');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('200000', $e->getMessage());
        }
        $this->rights->grant($this->project, 'ssh_run');
        self::assertContains('ssh_run', $this->rights->of($this->project)->tools ?? []);
    }

    public function testAnAgentOwnerWithoutALimitOfAddressSpaceChangesTheProjectAndSetsOne(): void {
        // the sandbox of the agent's owner has memory_bytes 0 — no limit of the address space; the first change of the
        // project's rights starts from them and must not fail on that 0
        $policies = new PolicyService(new InMemoryPolicyRepository(), new RunLimits(30, 1_000_000, 900, 120), new \OpenCCK\Domain\Agent\SandboxLimits(1_000_000_000, 64, 600, 0, 4));
        $rights = new ProjectPolicy(
            new InMemoryProjectPolicyRepository(),
            $this->projects,
            $this->members,
            $policies,
            static fn(MemberPolicy $p): array => self::TOOLS,
            new NullLogger(),
        );
        $project = $this->projects->create('Сайт', '', null);

        $rights->revoke($project, 'http_request');
        self::assertNotContains('http_request', $rights->of($project)->tools ?? []);
        self::assertSame(0, self::memory($rights->of($project)), 'still no limit');
        $rights->grant($project, 'http_request');
        self::assertContains('http_request', $rights->of($project)->tools ?? []);

        $rights->limit($project, 'sandbox.memory_bytes', 2_000_000_000);
        self::assertSame(2_000_000_000, self::memory($rights->of($project)), 'an owner without a limit may give the project one');
    }

    public function testWhenTheAgentOwnerLosesAToolTheProjectLosesItAndTheLimitGoesDown(): void {
        $this->rights->limit($this->project, 'token_budget', 150_000);
        $this->policies->update($this->alice, ['tools' => ['read_file'], 'token_budget' => 100_000]);

        self::assertSame(['read_file'], $this->rights->of($this->project)->tools, 'capped at once, before any reconcile');
        $changes = $this->rights->reconcile($this->project);

        self::assertCount(2, $changes);
        self::assertStringContainsString('web_read, ssh_run', $changes[0]);
        self::assertStringContainsString('150000 → 100000', $changes[1]);
        self::assertSame(['read_file'], $this->stored->find($this->project->id)['tools'] ?? null, 'the stored rights are narrowed too');
        self::assertSame([], $this->rights->reconcile($this->project), 'nothing more to narrow');
        $this->policies->update($this->alice, ['tools' => ['read_file', 'web_read', 'ssh_run']]);
        self::assertSame(['read_file'], $this->rights->of($this->project)->tools, 'a right the owner gets back does not come back to the project by itself');
    }

    public function testAMemberWorksWithTheRightsOfTheProjectAndAReaderOnlyReads(): void {
        $this->projects->share($this->project->id, $this->bob->id, 'write', $this->alice->id);
        $carol = $this->member('53', 'Кэрол');
        $this->projects->share($this->project->id, $carol->id, 'read', $this->alice->id);
        $visitor = $this->member('54', 'Дэйв');

        $bob = $this->rights->forRun($this->project, $this->bob);
        $reader = $this->rights->forRun($this->project, $carol);

        self::assertNotNull($bob);
        self::assertSame(['read_file', 'web_read', 'ssh_run', 'chat_model', ...ProjectPolicy::OWN_TOOLS], $bob->tools, 'more than Bob has of his own, and the tools of the project itself');
        self::assertFalse($bob->readOnly);
        self::assertNotNull($reader);
        self::assertTrue($reader->readOnly);
        self::assertNull($this->rights->forRun($this->project, $visitor), 'no access — the usual rights');
    }

    public function testTheOwnerAndAWriterManageTheProjectWithoutAGrantAndAReaderDoesNot(): void {
        // spec: brief/members.md#политика-проекта — the project and its jobs are managed by its level, not by a grant
        $this->projects->share($this->project->id, $this->bob->id, 'write', $this->alice->id);
        $carol = $this->member('53', 'Кэрол');
        $this->projects->share($this->project->id, $carol->id, 'read', $this->alice->id);

        foreach ([$this->alice, $this->bob] as $member) {
            $policy = $this->rights->forRun($this->project, $member);
            self::assertNotNull($policy);
            foreach (ProjectPolicy::OWN_TOOLS as $tool) {
                self::assertTrue($policy->allowsTool($tool), $tool . ' for ' . ($member->displayName ?? $member->id));
            }
        }
        $reader = $this->rights->forRun($this->project, $carol);
        self::assertNotNull($reader);
        self::assertFalse($reader->allowsTool('project_edit'), 'a reader reads');
        self::assertFalse($this->rights->of($this->project)->allowsTool('project_edit'), 'the rights of the project itself do not grow');
    }

    public function testOutsideAProjectWhoWritesInOneHasItsToolsAndAReaderOrSomeoneWithoutProjectsHasNot(): void {
        // spec: brief/members.md#политика-проекта — a member binds their chat or answers an offer from a private chat too
        $carol = $this->member('53', 'Кэрол');
        $this->projects->share($this->project->id, $carol->id, 'read', $this->alice->id);
        $dave = $this->member('54', 'Дэйв');

        $alice = $this->rights->outside($this->alice, $this->policies->forMember($this->alice));
        foreach (ProjectPolicy::OWN_TOOLS as $tool) {
            self::assertTrue($alice->allowsTool($tool), $tool . ' of the owner of a project');
        }
        self::assertFalse($this->rights->outside($carol, $this->policies->forMember($carol))->allowsTool('project_edit'), 'a reader');
        self::assertFalse($this->rights->outside($dave, $this->policies->forMember($dave))->allowsTool('project_edit'), 'no project');
    }

    public function testAProjectPassedOnIsNarrowedToItsNewAgentOwner(): void {
        $this->rights->revoke($this->project, 'ssh_run');
        $this->projects->setProjectOwner($this->project->id, $this->bob->id);
        $moved = $this->projects->find($this->project->id);
        self::assertNotNull($moved);

        $changes = $this->rights->reconcile($moved);

        self::assertSame(['read_file'], $this->rights->of($moved)->tools);
        self::assertStringContainsString('web_read', implode(' ', $changes));
    }
}
