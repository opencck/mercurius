<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use DomainException;
use OpenCCK\App\Service\PolicyService;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Permission;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemoryPolicyRepository;
use PHPUnit\Framework\TestCase;

final class PolicyServiceTest extends TestCase {
    private InMemoryPolicyRepository $repository;
    private PolicyService $service;

    protected function setUp(): void {
        $this->repository = new InMemoryPolicyRepository();
        $this->service = new PolicyService($this->repository, new RunLimits(30, 400_000, 900, 120));
    }

    /** @param positive-int $id */
    private function member(Role $role, int $id = 2): Member {
        return new Member($id, MemberType::Human, $role, null);
    }

    public function testAgentOwnerHasAllToolsAndAgentOwnerLimits(): void {
        $policy = $this->service->forMember($this->member(Role::admin(), 1));

        self::assertNull($policy->tools);
        self::assertSame(30, $policy->run->maxTurns);
        self::assertTrue($policy->mayRequestApproval);
    }

    public function testUserHasNoToolsByDefault(): void {
        $policy = $this->service->forMember($this->member(Role::user()));

        // spec: brief/models.md#команды-model-и-effort — only the tool of the permission models, which a user has
        self::assertSame(['chat_model'], $policy->tools);
        self::assertFalse($policy->mayRequestApproval);
        self::assertFalse($policy->allowsTool('http_request'));
    }

    public function testARoleGivesItsTemplateAndThePersonalSettingsLieOnTop(): void {
        // spec: brief/members.md#свои-роли
        $trader = Role::define('trader', 'Трейдер', 15, [\OpenCCK\Domain\Entity\Permission::Tools]);
        $mute = Role::define('mute', 'Без инструментов', 16, []);
        $service = new PolicyService($this->repository, new RunLimits(30, 400_000, 900, 120), template: static fn(Role $role): array => match ($role->value) {
            'trader', 'mute' => ['tools' => ['web_search', 'http_request'], 'max_turns' => 5],
            default => [],
        });
        try {
            $byRole = $service->forMember($this->member($trader));
            self::assertSame(['web_search', 'http_request'], $byRole->tools);
            self::assertSame(5, $byRole->run->maxTurns);

            $this->repository->save(3, ['tools' => ['web_search']]);
            self::assertSame(['web_search'], $service->forMember($this->member($trader, 3))->tools, 'the personal settings lie on top');

            self::assertSame([], $service->forMember($this->member($mute))->tools, 'a role without the permission of tools gets none');
        } finally {
            Role::reset();
        }
    }

    public function testToolsOfAPowerStayOutOfARoleWithoutIt(): void {
        // spec: brief/members.md#свои-роли — publishing and managing members are permissions of a role
        $this->repository->save(2, ['tools' => ['public_channel_post', 'members', 'web_search']]);

        self::assertSame(['web_search', 'chat_model'], $this->service->forMember($this->member(Role::user()))->tools);
        $manager = Role::define('manager', '', 15, [Permission::Tools, Permission::Publish, Permission::Members]);
        try {
            self::assertSame(['public_channel_post', 'members', 'web_search'], $this->service->forMember($this->member($manager))->tools);
        } finally {
            Role::reset();
        }
    }

    /** spec: brief/agent-loop.md#чего-у-собеседника-нет-и-как-это-получить — a tool the owner gives only with a permission */
    public function testThePermissionAToolComesWith(): void {
        self::assertSame(Permission::Members, PolicyService::permissionOf('set_member_policy'));
        self::assertSame(Permission::Mail, PolicyService::permissionOf('mcp_mail_mail_send'));
        self::assertNull(PolicyService::permissionOf('read_file'));
    }

    /** spec: brief/connections.md#права-и-принадлежность — the permission machines brings the tools of machines */
    public function testMachinesComeWithTheirPermission(): void {
        self::assertSame(Permission::Machines, PolicyService::permissionOf('machine_connect'));
        self::assertSame(Permission::Machines, PolicyService::permissionOf('machines'));
        $this->repository->save(2, ['tools' => ['machine_connect', 'web_search']]);
        self::assertSame(['web_search', 'chat_model'], $this->service->forMember($this->member(Role::user()))->tools, 'not without the permission');
        $maker = Role::define('maker', '', 15, [Permission::Tools, Permission::Machines]);
        try {
            $tools = $this->service->forMember($this->member($maker, 3))->tools ?? [];
            self::assertContains('machine_connect', $tools);
            self::assertContains('machines', $tools);
        } finally {
            Role::reset();
        }
    }

    public function testUpdateIsStoredAndCapped(): void {
        $user = $this->member(Role::user());
        $policy = $this->service->update($user, ['tools' => ['http_request'], 'max_turns' => 100]);

        self::assertSame(['http_request'], $policy->tools);
        self::assertSame(30, $policy->run->maxTurns);
        self::assertSame(['tools' => ['http_request'], 'max_turns' => 100], $this->repository->find(2));
        self::assertSame(['http_request', 'chat_model'], $this->service->forMember($user)->tools, 'the tool of the permission models comes beside');
    }

    public function testUpdateMergesWithEarlierOverrides(): void {
        $user = $this->member(Role::user());
        $this->service->update($user, ['tools' => ['http_request']]);
        $policy = $this->service->update($user, ['max_turns' => 5]);

        self::assertSame(['http_request'], $policy->tools);
        self::assertSame(5, $policy->run->maxTurns);
    }

    public function testAgentOwnerPolicyCannotBeChanged(): void {
        $this->expectException(DomainException::class);
        $this->service->update($this->member(Role::admin(), 1), ['max_turns' => 5]);
    }
}
