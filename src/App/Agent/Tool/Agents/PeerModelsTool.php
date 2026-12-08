<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Agents;

use DomainException;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Peer\Models\PeerModelAdmin;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Entity\Permission;

use function Mercurius\I18n\t;

/**
 * The models given to neighbours and received from them, for the agent: reading by the permission peers; a change
 * (give, take, alias, limit, rename) by the permission share and with the owner's confirmation. A grant for good is per
 * action, so allowing to give does not allow to change a limit.
 *
 * spec: brief/network.md#предоставление-и-пределы
 * spec: brief/agent-loop.md#разрешения-навсегда — the key of a grant names the action
 */
final class PeerModelsTool implements Tool, GrantKeyed {
    public const NAME = 'peer_models';
    private const READS = ['given', 'received', 'usage'];
    private const CHANGES = ['give', 'take', 'alias', 'limit', 'rename'];

    public function __construct(private readonly PeerModelAdmin $admin) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.peer_models.about'), [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => [...self::READS, ...self::CHANGES]],
                'peer' => ['type' => 'string', 'maxLength' => 60],
                'what' => ['type' => 'string', 'maxLength' => 200],
                'alias' => ['type' => 'string', 'maxLength' => 100],
                'limit' => ['type' => 'string', 'maxLength' => 100],
                'name' => ['type' => 'string', 'maxLength' => 40],
                'period' => ['type' => 'string', 'enum' => ['day', 'week', 'month']],
            ],
            'required' => ['action'],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        return in_array(Args::string($args, 'action'), self::CHANGES, true) ? DangerClass::Irreversible : DangerClass::Read;
    }

    public function grantKey(array $args): ?string {
        $action = Args::string($args, 'action') ?? '';
        return in_array($action, self::CHANGES, true) ? 'peer-models:' . $action : null;
    }

    public function describe(array $args): string {
        $what = array_filter([Args::string($args, 'peer'), Args::string($args, 'what'), Args::string($args, 'alias'), Args::string($args, 'limit'), Args::string($args, 'name')], static fn(?string $v): bool => $v !== null && $v !== '');
        return sprintf(t('tool.peer_models.describe'), Args::string($args, 'action') ?? '', implode(' ', $what));
    }

    public function untrusted(): bool {
        // the list of a neighbour and its count are its own words
        return true;
    }

    public function timeout(): int {
        return 30;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $action = Args::string($args, 'action') ?? 'given';
        $sender = $context->member;
        if (!$sender->role->may(Permission::Peers)) {
            return ToolResult::error(t('tool.peer_models.need_peers'));
        }
        if (in_array($action, self::CHANGES, true) && !$sender->role->may(Permission::Share)) {
            return ToolResult::error(t('tool.peer_models.need_share'));
        }
        $peer = Args::string($args, 'peer') ?? '';
        $what = Args::string($args, 'what') ?? '';
        try {
            return ToolResult::ok(match ($action) {
                'received' => $this->admin->received(),
                'usage' => $this->admin->usage($peer, Args::string($args, 'period') ?? 'day'),
                'give' => $this->admin->give($sender, $peer, $what),
                'take' => $this->admin->take($peer, $what),
                'alias' => $this->admin->alias($what, Args::string($args, 'alias') ?? ''),
                'limit' => $this->admin->limit($peer, Args::string($args, 'limit') ?? ''),
                'rename' => $this->admin->rename($sender, $peer, Args::string($args, 'name') ?? ''),
                default => $this->admin->given($peer === '' ? null : $peer),
            });
        } catch (DomainException $e) {
            return ToolResult::error($e->getMessage());
        }
    }
}
