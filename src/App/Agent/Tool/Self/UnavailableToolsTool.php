<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Self;

use Closure;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\Agents\RequestToolTool;
use OpenCCK\App\Agent\Tool\OfferedWithTools;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolRegistry;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Service\ServiceReport;
use OpenCCK\App\Service\PolicyService;
use OpenCCK\Domain\Agent\DangerClass;

use function Mercurius\I18n\t;

/**
 * What the one the agent talks to lacks now and how it could come: tools out of their rights (ask the owner), tools of
 * a permission of a role (the owner changes the role), tools the agent has switched off (a module down, a category of
 * models empty) and MCP connections of the run's context that do not work. The owner hears where to switch each on;
 * the others only that it is there and who switches it on. Tools, modules and servers are named, projects and places
 * never.
 *
 * spec: brief/agent-loop.md#чего-у-собеседника-нет-и-как-это-получить
 * ref: references/hermes-agent/tools/registry.py@e96221fa:L1212-L1224 (check_tool_availability) — hermes lists the
 *      toolsets that are unavailable with the variables they need, for the operator only (banner, doctor); here the
 *      model hears it, per member, because a member has limits the owner may lift
 */
final class UnavailableToolsTool implements Tool, OfferedWithTools {
    public const NAME = 'unavailable_tools';
    /** the most lines of one section: a member who only talks may lack a hundred tools */
    private const LINES_MAX = 120;

    /** @param Closure(string): list<array{name: string, status: string, note: string}> $connections the MCP connections of a context */
    public function __construct(
        private readonly ToolRegistry $registry,
        private readonly Closure $connections,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.unavailable_tools.about'));
    }

    public function danger(array $args): DangerClass {
        return DangerClass::Read;
    }

    public function untrusted(): bool {
        return false;
    }

    public function timeout(): int {
        return 20;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $policy = $context->policy;
        if ($policy === null) {
            return ToolResult::ok(t('tool.unavailable_tools.none'));
        }
        $isAgentOwner = $context->member->isAgentOwner();
        [$rights, $roles, $off] = [[], [], []];
        foreach ($this->registry->unavailable($policy) as $name => $why) {
            $line = '- ' . $name . ': ' . $this->firstSentence($name, $policy);
            $switched = array_values(array_filter($why, static fn(string $w): bool => $w !== 'rights'));
            if ($switched !== []) {
                $how = array_map(fn(string $w): string => $isAgentOwner ? $this->how($w) : t('tool.unavailable_tools.off_short'), $switched);
                $off[] = $line . ' — ' . implode('; ', array_unique($how)) . (in_array('rights', $why, true) ? t('tool.unavailable_tools.also_rights') : '');
                continue;
            }
            $permission = PolicyService::permissionOf($name);
            if ($permission !== null) {
                $roles[] = '- ' . $name . ' (' . $permission->value . '): ' . $this->firstSentence($name, $policy);
            } else {
                $rights[] = $line;
            }
        }
        $servers = [];
        foreach ($policy->mcpContext === null ? [] : ($this->connections)($policy->mcpContext) as $server) {
            if ($server['status'] !== 'connected') {
                $servers[] = '- ' . $server['name'] . ': ' . t('service.mcp_commands.state.' . $server['status'])
                    . ($isAgentOwner && $server['note'] !== '' ? ' (' . mb_substr($server['note'], 0, 160) . ')' : '');
            }
        }
        $asks = $this->registry->allows($policy, RequestToolTool::NAME);
        $sections = array_filter([
            t('tool.unavailable_tools.rights') . ' ' . t($asks ? 'tool.unavailable_tools.rights_ask' : 'tool.unavailable_tools.rights_tell') => $rights,
            t('tool.unavailable_tools.roles') => $roles,
            t($isAgentOwner ? 'tool.unavailable_tools.off_owner' : 'tool.unavailable_tools.off') => $off,
            t('tool.unavailable_tools.mcp') => $servers,
        ]);
        if ($sections === []) {
            return ToolResult::ok(t('tool.unavailable_tools.none'));
        }
        $text = [t('tool.unavailable_tools.head')];
        foreach ($sections as $title => $lines) {
            $text[] = $title . "\n" . implode("\n", array_slice($lines, 0, self::LINES_MAX))
                . (count($lines) > self::LINES_MAX ? "\n" . sprintf(t('tool.unavailable_tools.more'), count($lines) - self::LINES_MAX) : '');
        }
        return ToolResult::ok(implode("\n\n", $text));
    }

    /** Where the owner switches a thing on. */
    private function how(string $why): string {
        if (str_starts_with($why, 'service:')) {
            $module = substr($why, 8);
            return sprintf(t('tool.unavailable_tools.module_how'), $module, ServiceReport::KNOWN[$module] ?? '');
        }
        return t($why === 'machine' ? 'tool.unavailable_tools.machine_how' : 'tool.unavailable_tools.model_how');
    }

    /** The first sentence of the description of a tool, as in the topic of tools of self_info. */
    private function firstSentence(string $name, \OpenCCK\Domain\Agent\MemberPolicy $policy): string {
        $description = $this->registry->get($name, $policy)?->definition()->description ?? '';
        $first = preg_split('~(?<=[.!?])\s~u', $description, 2)[0] ?? $description;
        return mb_substr($first, 0, 160);
    }
}
