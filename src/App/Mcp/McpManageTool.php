<?php

declare(strict_types=1);

namespace OpenCCK\App\Mcp;

use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Entity\Permission;

use function Mercurius\I18n\t;

/**
 * mcp_manage: the installed MCP servers — the list, an update next to the revision in use, a rollback, removal, and
 * which contexts may run them. An update and a removal wait for the owner's card; an update may be allowed for good.
 *
 * spec: brief/skills-mcp.md#установка-и-обновление
 */
final class McpManageTool implements Tool, GrantKeyed {
    public const NAME = 'mcp_manage';

    public function __construct(private readonly McpInstaller $installer) {}

    /** @var (\Closure(string, string, array<array-key, mixed>, \OpenCCK\Domain\Entity\Member): array{bool, string})|null writes an entry into a context's .mcp.json */
    private ?\Closure $entries = null;

    /**
     * spec: brief/skills-mcp.md#запись-агентом-и-состояние-подключений — an entry is written into the file of a context and
     *       waits for its card
     *
     * @param \Closure(string, string, array<array-key, mixed>, \OpenCCK\Domain\Entity\Member): array{bool, string} $entries context, name, entry, who — whether it was written and the answer
     */
    public function useEntries(\Closure $entries): void {
        $this->entries = $entries;
    }

    private ?\OpenCCK\Domain\Repository\McpServerRepository $connections = null;

    /**
     * spec: brief/skills-mcp.md#запись-агентом-и-состояние-подключений — list shows the connections of this chat's context and,
     *       to an owner, of the owners' one: the state and why one fails (a missing secret, an entry waiting for a card),
     *       so the agent tells the owner what to do instead of guessing
     */
    public function useConnections(\OpenCCK\Domain\Repository\McpServerRepository $connections): void {
        $this->connections = $connections;
    }

    /** The connections of the contexts the caller may see, one line each. */
    private function connectionsOf(string $here, \OpenCCK\Domain\Entity\Member $sender): string {
        if ($this->connections === null) {
            return '';
        }
        $lines = [];
        foreach (array_unique([$here, ...($sender->isAgentOwner() ? [\OpenCCK\Domain\Agent\WorkContext::GLOBAL] : [])]) as $context) {
            foreach ($this->connections->inContext($context) as $server) {
                $note = trim($server->note);
                $lines[] = sprintf('- %s: %s — %s%s', $context, $server->name, $server->status, $note === '' ? '' : ': ' . mb_substr($note, 0, 300));
            }
        }
        return $lines === [] ? '' : "\n\n" . t('tool.mcp_manage.connections') . "\n" . implode("\n", $lines);
    }

    /** @var (\Closure(string, string, \OpenCCK\Domain\Entity\Member): array{bool, string})|null takes an entry out of a context's .mcp.json */
    private ?\Closure $removal = null;

    /**
     * spec: brief/skills-mcp.md#запись-агентом-и-состояние-подключений — an entry goes out of its file by the right it came in
     *
     * @param \Closure(string, string, \OpenCCK\Domain\Entity\Member): array{bool, string} $removal context, name, who — whether it was taken out and the answer
     */
    public function useEntryRemoval(\Closure $removal): void {
        $this->removal = $removal;
    }

    /** @var (\Closure(string, string, \OpenCCK\Domain\Entity\Member): array{bool, string})|null connects an installed MCP in a context */
    private ?\Closure $connect = null;

    /**
     * spec: brief/skills-mcp.md#подключение-установленного-mcp — the entry is the install's own; its card approves it
     *
     * @param \Closure(string, string, \OpenCCK\Domain\Entity\Member): array{bool, string} $connect context, name, who — whether the entry is in the file and the answer
     */
    public function useConnect(\Closure $connect): void {
        $this->connect = $connect;
    }

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.mcp_manage.about') . ' ' . t('tool.mcp_manage.connect'), [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => ['list', 'connect', 'entry', 'remove_entry', 'update', 'rollback', 'rebuild', 'remove', 'allow', 'disallow']],
                'name' => ['type' => 'string', 'maxLength' => 24],
                'context' => ['type' => 'string', 'maxLength' => 40],
                'entry' => ['type' => 'object', 'description' => t('tool.mcp_manage.entry')],
            ],
            'required' => ['action'],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        return match (Args::string($args, 'action')) {
            'list' => DangerClass::Read,
            // an entry is approved by its own card when it is written
            'allow', 'disallow', 'rollback', 'rebuild', 'entry', 'connect', 'remove_entry' => DangerClass::Write,
            default => DangerClass::Irreversible,
        };
    }

    public function grantKey(array $args): ?string {
        // a grant names the action and the install (and the context): «update for good» of one MCP reaches no other
        $action = Args::string($args, 'action') ?? '';
        return $action === 'list' ? null : trim(sprintf('mcp-%s:%s %s', $action, Args::string($args, 'name') ?? '', Args::string($args, 'context') ?? ''));
    }

    public function describe(array $args): string {
        return trim(sprintf('mcp_manage %s %s %s', Args::string($args, 'action') ?? '', Args::string($args, 'name') ?? '', Args::string($args, 'context') ?? ''));
    }

    public function untrusted(): bool {
        // an update lists the tools of a new revision: the server's words
        return true;
    }

    public function timeout(): int {
        return 900;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $sender = $context->member;
        // mine — the caller's own file, whatever project the chat is in
        $here = $context->policy->mcpContext ?? \OpenCCK\Domain\Agent\WorkContext::member($sender->id);
        $where = Args::string($args, 'context') ?? $here;
        // the shared context was named «owners» before: the word is still read
        $where = match ($where) {
            'mine' => \OpenCCK\Domain\Agent\WorkContext::member($sender->id),
            \OpenCCK\Domain\Agent\WorkContext::OLD_GLOBAL => \OpenCCK\Domain\Agent\WorkContext::GLOBAL,
            default => $where,
        };
        if (Args::string($args, 'action') === 'connect') {
            if ($this->connect === null) {
                return ToolResult::error(t('tool.mcp_manage.entry_needed'));
            }
            [$connected, $answer] = ($this->connect)($where, Args::string($args, 'name') ?? '', $sender);
            if ($connected && $where !== $here) {
                $answer .= ' ' . sprintf(t('tool.mcp_manage.entry_elsewhere'), $where, $here);
            }
            return new ToolResult($answer, !$connected);
        }
        if (Args::string($args, 'action') === 'remove_entry') {
            if ($this->removal === null) {
                return ToolResult::error(t('tool.mcp_manage.entry_needed'));
            }
            [$removed, $answer] = ($this->removal)($where, Args::string($args, 'name') ?? '', $sender);
            return new ToolResult($answer, !$removed);
        }
        if (Args::string($args, 'action') === 'entry') {
            // spec: brief/skills-mcp.md#одобрение-записи — a member writes an entry of an allowed MCP with their own secrets
            $entry = isset($args['entry']) && is_array($args['entry']) ? $args['entry'] : null;
            if ($this->entries === null || $entry === null) {
                return ToolResult::error(t('tool.mcp_manage.entry_needed'));
            }
            // a refusal is an error: wrapped as data, it read as a written entry
            [$written, $answer] = ($this->entries)($where, Args::string($args, 'name') ?? '', $entry, $sender);
            // spec: brief/skills-mcp.md#процессы-и-реестр-инструментов-по-контекстам — a chat is served the MCP of its own context only
            if ($written && $where !== $here) {
                $answer .= ' ' . sprintf(t('tool.mcp_manage.entry_elsewhere'), $where, $here);
            }
            return new ToolResult($answer, !$written);
        }
        if (!$sender->role->may(Permission::Mcp)) {
            return ToolResult::error(t('tool.mcp_manage.no_right'));
        }
        $name = Args::string($args, 'name') ?? '';
        $target = Args::string($args, 'context') ?? '';
        return new ToolResult(match (Args::string($args, 'action')) {
            'update' => $this->installer->update($sender, $name),
            'rollback' => $this->installer->rollback($sender, $name),
            'rebuild' => $this->installer->rebuild($sender, $name),
            'remove' => $this->installer->remove($sender, $name),
            'allow' => $this->installer->allow($sender, $name, $target, true),
            'disallow' => $this->installer->allow($sender, $name, $target, false),
            default => $this->installer->list() . $this->connectionsOf($here, $sender),
        });
    }
}
