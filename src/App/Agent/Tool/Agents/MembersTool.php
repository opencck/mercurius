<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Agents;

use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Service\PolicyService;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Entity\Permission;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Repository\MemberRepository;

use function Mercurius\I18n\t;

/**
 * Who is in the system: people and agents with their number, role, status and current rights. The owner asks "what
 * can I change for Sergey" — the agent finds him here, then changes his rights by the number.
 *
 * spec: brief/members.md#роли-и-распределение-прав — the owner manages members in the dialog
 */
final class MembersTool implements Tool, GrantKeyed {
    /**
     * The roles of the owner's list by name, «talk» for the visitor and «rejected».
     *
     * spec: brief/members.md#свои-роли
     *
     * @return array<string, array{Role, MemberStatus}> role argument => [role, status]
     */
    private static function decisions(): array {
        $decisions = ['talk' => [Role::reader(), MemberStatus::Active]];
        // spec: brief/members.md#свои-роли — an owner is added by /owner only, so decide does not offer that role
        foreach (Role::grantable() as $role) {
            $decisions[$role->value] = [$role, MemberStatus::Active];
        }
        $decisions['rejected'] = [Role::reader(), MemberStatus::Rejected];
        return $decisions;
    }

    /** The owner, or a member whose role has the permission over members. */
    private static function manages(Member $sender): bool {
        return $sender->isAgentOwner() || $sender->role->may(Permission::Members);
    }

    public const NAME = 'members';

    /** @param (\Closure(): list<array{name: string, fingerprint: string, member: int, revoked: bool}>)|null $keys the keys of agents */
    public function __construct(
        private readonly MemberRepository $members,
        private readonly PolicyService $policies,
        private readonly ?\Closure $keys = null,
        /** @var (\Closure(int): bool)|null whether a conversation is the owner's private chat; null — not checked */
        private readonly ?\Closure $privateChat = null,
        /** @var (\Closure(int): void)|null a member is no longer active: their open connections end */
        private readonly ?\Closure $left = null,
    ) {}

    /**
     * The key an agent connects with: two agents may share a name, never a key. An agent without a key cannot connect.
     *
     * @return array<int, string> member => «SHA256:… (revoked)»
     */
    private function keysByAgent(): array {
        $found = [];
        foreach ($this->keys === null ? [] : ($this->keys)() as $key) {
            $found[$key['member']] = $key['fingerprint'] . ($key['revoked'] ? t('tool.members.key_revoked') : '');
        }
        return $found;
    }

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.members.uchastniki_lyudi_i_agenty_kotorye')
            . t('tool.members.instrumenty_i_limity_query_chast') . t('tool.members.decide_about'), [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => ['list', 'decide']],
                'query' => ['type' => 'string', 'maxLength' => 100],
                'id' => ['type' => 'integer', 'minimum' => 1],
                'role' => ['type' => 'string', 'enum' => array_keys(self::decisions())],
            ],
            'additionalProperties' => false,
        ]);
    }

    /**
     * spec: brief/agent-loop.md#разрешения-навсегда — "always" on a role decision covers this member and this role,
     *       not every later decision about anyone
     */
    public function grantKey(array $args): ?string {
        if (Args::string($args, 'action') !== 'decide') {
            return null;
        }
        $id = Args::int($args, 'id');
        $target = $id !== null ? (string) $id : 'q:' . mb_strtolower(trim(Args::string($args, 'query') ?? ''));
        return 'member-role:' . $target . ':' . (Args::string($args, 'role') ?? '');
    }

    public function describe(array $args): string {
        $id = Args::int($args, 'id');
        return sprintf(t('tool.members.describe'), $id !== null ? '#' . $id : (Args::string($args, 'query') ?? ''), Args::string($args, 'role') ?? '');
    }

    public function danger(array $args): DangerClass {
        // spec: brief/members.md#выдача-прав-и-владение — granting rights is always a card, in the owner's private chat
        return Args::string($args, 'action') === 'decide' ? DangerClass::Irreversible : DangerClass::Read;
    }

    public function untrusted(): bool {
        return false;
    }

    public function timeout(): int {
        return 10;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        if (!self::manages($context->member)) {
            return ToolResult::error(t('tool.members.spisok_uchastnikov_vidit_tolko_vladelets'));
        }
        $query = mb_strtolower(trim(Args::string($args, 'query') ?? ''));
        if (Args::string($args, 'action') === 'decide') {
            if ($this->privateChat !== null && !($this->privateChat)($context->conversationId)) {
                return ToolResult::error(t('tool.members.private_chat_only'));
            }
            return $this->decide($context->member, Args::int($args, 'id'), $query, Args::string($args, 'role') ?? '');
        }
        $keys = $this->keysByAgent();
        $found = array_values(array_filter($this->members->all(), static fn(Member $p): bool => $query === ''
            || (string) $p->id === $query
            || str_contains(mb_strtolower($p->displayName ?? ''), $query)
            || str_contains(mb_strtolower($keys[$p->id] ?? ''), $query)));
        if ($found === []) {
            return ToolResult::ok($query === '' ? t('tool.members.uchastnikov_net') : sprintf(t('tool.members.uchastnika_net'), $query));
        }
        return ToolResult::ok(implode("\n", array_map(fn(Member $p): string => $this->line($p, $keys), $found)));
    }

    /**
     * What a member may do, decided by the owner in the dialog — also without the card: someone seen in a group
     * gets rights before they write to the bot, and a lost card does not leave them waiting.
     *
     * spec: brief/members.md#роли-и-распределение-прав — roles are the owner's decision
     */
    private function decide(Member $sender, ?int $id, string $query, string $role): ToolResult {
        if (in_array($role, Role::agentOwnerRoles(), true)) {
            return ToolResult::error(t('tool.members.owner_by_command'));
        }
        $decision = self::decisions()[$role] ?? null;
        if ($decision === null) {
            return ToolResult::error(t('tool.members.bad_role'));
        }
        $found = array_values(array_filter($this->members->all(), static fn(Member $p): bool => $id !== null
            ? $p->id === $id
            : $query !== '' && str_contains(mb_strtolower($p->displayName ?? ''), $query)));
        if (count($found) !== 1) {
            return ToolResult::error(t('tool.members.not_found'));
        }
        // spec: brief/members.md#свои-роли — an owner takes another owner's role away, never their own (and never
        //       the last owner's: setRole refuses)
        if ($found[0]->isAgentOwner() && (!$sender->isAgentOwner() || $found[0]->id === $sender->id)) {
            return ToolResult::error(t('tool.members.owner_stays'));
        }
        // spec: brief/members.md#свои-роли — a holder of the permission changes others, not themselves, and
        //       gives no role with a permission they do not have
        if (!$sender->isAgentOwner() && ($found[0]->id === $sender->id || array_diff(self::names($decision[0]->permissions()), self::names($sender->role->permissions())) !== [])) {
            return ToolResult::error(t('tool.members.above_own'));
        }
        $decided = $this->members->setRole($found[0]->id, $decision[0], $decision[1]);
        if ($decided === null) {
            return ToolResult::error(t('tool.members.owner_stays'));
        }
        // spec: brief/members.md#политика-проекта — a new role may take rights the member's projects use
        $this->policies->changed();
        // spec: brief/client-app.md#протокол-клиентского-приложения — a member who is no longer active hears nothing more:
        //       the app keeps pushing to an open connection otherwise
        if ($decided->status !== \OpenCCK\Domain\Entity\MemberStatus::Active && $this->left !== null) {
            ($this->left)($decided->id);
        }
        return ToolResult::ok(sprintf(t('tool.members.decided'), $decided->id, $decided->displayName ?? '', $decided->role->value, $decided->status->value));
    }

    /**
     * @param list<Permission> $permissions
     * @return list<string>
     */
    private static function names(array $permissions): array {
        return array_map(static fn(Permission $p): string => $p->value, $permissions);
    }

    /** @param array<int, string> $keys */
    private function line(Member $p, array $keys = []): string {
        $head = sprintf(
            t('tool.members.rol'),
            $p->id,
            $p->displayName ?? t('tool.members.bez_imeni'),
            $p->type === MemberType::Agent ? t('tool.members.agent') : t('tool.members.chelovek'),
            $p->role->value,
            $p->status->value,
        );
        if ($p->type === MemberType::Agent && $this->keys !== null) {
            $head .= isset($keys[$p->id]) ? sprintf(t('tool.members.key'), $keys[$p->id]) : t('tool.members.no_key');
        }
        if ($p->isAgentOwner()) {
            return $head . t('tool.members.vladelets_vse_prava');
        }
        $policy = $this->policies->forMember($p);
        $tools = $policy->tools === null ? t('tool.members.vse') : ($policy->tools === [] ? t('tool.members.net') : implode(', ', $policy->tools));
        if ($p->type === MemberType::Agent) {
            // spec: brief/agent-loop.md#политика-участника — these serve the agent's requests; its own tools over A2A and
            //       /mcp are a fixed set, so the owner is not told the agent can now call them itself
            $tools .= t('tool.members.agent_tools');
        }
        return sprintf(
            t('tool.members.line'),
            $head,
            $tools,
            $policy->run->maxTurns,
            $policy->run->tokenBudget,
            $policy->run->runTimeout,
            $policy->mayRequestApproval ? t('tool.members.mozhet_prosit_podtverzhdeniya') : '',
        );
    }
}
