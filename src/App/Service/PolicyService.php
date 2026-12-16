<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use DomainException;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Permission;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Repository\PolicyRepository;

/**
 * Policy of a member: defaults of the role, then the member's overrides, capped by the owner.
 *
 * spec: brief/agent-loop.md#политика-участника
 */
final class PolicyService {
    public function __construct(
        private readonly PolicyRepository $repository,
        private readonly RunLimits $agentOwnerLimits,
        private readonly ?SandboxLimits $agentOwnerSandbox = null,
        /** @var (\Closure(Role): array<string, mixed>)|null the policy template of a role: the personal settings lie on top */
        private readonly ?\Closure $template = null,
    ) {}

    /** @var list<\Closure(): void> */
    private array $listeners = [];

    /**
     * spec: brief/members.md#политика-проекта — whoever depends on a member's rights hears of a change
     *
     * @param \Closure(): void $listener
     */
    public function onChange(\Closure $listener): void {
        $this->listeners[] = $listener;
    }

    /** Someone's rights changed: a policy, a role or a role's template. */
    public function changed(): void {
        foreach ($this->listeners as $listener) {
            $listener();
        }
    }

    /** tools that are a permission of a role, not only a tool */
    private const POWER_TOOLS = [
        'public_channel_post' => Permission::Publish,
        'members' => Permission::Members,
        'set_member_policy' => Permission::Members,
        'mailbox_edit' => Permission::Mail,
        'mcp_install' => Permission::Mcp,
        'mcp_manage' => Permission::Mcp,
        'mcp_mail_mail_folders' => Permission::Mail,
        'mcp_mail_mail_list' => Permission::Mail,
        'mcp_mail_mail_read' => Permission::Mail,
        'mcp_mail_mail_attachment' => Permission::Mail,
        'mcp_mail_mail_send' => Permission::Mail,
        // spec: brief/network.md#справочник-сети — the directory of the network comes with its permission
        'peer_directory' => Permission::Peers,
        // spec: brief/network.md#предоставление-и-пределы — the models of peers are read by peers; a change needs share
        'peer_models' => Permission::Peers,
        // spec: brief/connections.md#права-и-принадлежность — machines are connected and listed with their permission
        'machine_connect' => Permission::Machines,
        'machines' => Permission::Machines,
        // spec: brief/models.md#команды-model-и-effort — the model and the effort of a chat are chosen with their permission
        'chat_model' => Permission::Models,
    ];

    /**
     * The permission of a role a tool comes only with; null — a plain tool, given by the list of tools.
     *
     * spec: brief/agent-loop.md#чего-у-собеседника-нет-и-как-это-получить — such a tool is not asked for, the role is changed
     */
    public static function permissionOf(string $tool): ?Permission {
        return self::POWER_TOOLS[$tool] ?? null;
    }

    /** permissions whose tools a role gets with the permission itself, whatever its list of tools says */
    private const BRINGS_TOOLS = [Permission::Mail, Permission::Peers, Permission::Machines, Permission::Models];

    /**
     * Mail and the directory of the network come with their permissions, whatever the list of tools of the role says.
     *
     * spec: brief/skills-mcp.md#ящики-участников-и-проектов — who has the permission of mail uses IMAP and SMTP
     * spec: brief/network.md#справочник-сети — who has the permission peers reads the directory of the network
     */
    private static function withPowers(Member $member, MemberPolicy $policy): MemberPolicy {
        foreach (self::POWER_TOOLS as $tool => $permission) {
            if (in_array($permission, self::BRINGS_TOOLS, true) && $member->role->may($permission)) {
                $policy = $policy->withTool($tool);
            }
        }
        return $policy;
    }

    public function agentOwner(): MemberPolicy {
        return new MemberPolicy(null, $this->agentOwnerLimits, $this->agentOwnerSandbox, true);
    }

    /** What a visitor — or anyone the agent does not know — may do: talk, nothing more. */
    public function visitor(): MemberPolicy {
        return (new MemberPolicy([], $this->agentOwnerLimits, $this->agentOwnerSandbox, false))->capTo($this->agentOwner());
    }

    public function forMember(Member $member): MemberPolicy {
        $agentOwner = $this->agentOwner();
        if ($member->isAgentOwner()) {
            return $agentOwner;
        }
        $base = new MemberPolicy([], $this->agentOwnerLimits, $this->agentOwnerSandbox, false);
        // spec: brief/members.md#свои-роли — without the permission of tools a role talks, nothing more
        if (!$member->role->may(Permission::Tools)) {
            return self::withPowers($member, $base)->capTo($agentOwner);
        }
        $policy = MemberPolicy::fromArray(array_replace($this->templateOf($member->role), $this->repository->find($member->id) ?? []), $base)->capTo($agentOwner);
        // spec: brief/members.md#свои-роли — a tool of a permission stays out of a role without it
        return self::withPowers($member, $policy)->without(array_keys(array_filter(self::POWER_TOOLS, static fn(Permission $p): bool => !$member->role->may($p))));
    }

    /** @return array<string, mixed> */
    private function templateOf(Role $role): array {
        return $this->template === null ? [] : ($this->template)($role);
    }

    /**
     * Merges new overrides into the stored ones. The owner's policy comes from the environment and is not changed here.
     *
     * @param array<string, mixed> $overrides
     * @throws DomainException when the target is the owner
     * @throws \InvalidArgumentException on bad overrides
     */
    public function update(Member $target, array $overrides): MemberPolicy {
        if ($target->isAgentOwner()) {
            throw new DomainException('The owner policy is set in the environment and cannot be changed');
        }
        $merged = array_replace($this->repository->find($target->id) ?? [], $overrides);
        $base = new MemberPolicy([], $this->agentOwnerLimits, $this->agentOwnerSandbox, false);
        $policy = MemberPolicy::fromArray(array_replace($this->templateOf($target->role), $merged), $base)->capTo($this->agentOwner());
        $this->repository->save($target->id, $merged);
        $this->changed();
        return $policy;
    }
}
