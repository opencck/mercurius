<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool;

use LogicException;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\Domain\Agent\MemberPolicy;

/**
 * spec: brief/agent-loop.md#инструменты — registry entry
 */
final class ToolRegistry {
    /** @var array<string, Tool> */
    private array $tools = [];
    /** @var array<string, array<string, Tool>> context => name => a tool of an MCP connection of that context */
    private array $scoped = [];
    /** @var (\Closure(string): bool)|null whether a module service is up */
    private ?\Closure $services = null;

    /**
     * Old names of renamed tools, still accepted for one release: a call in flight or a saved list may hold them.
     *
     * spec: brief/glossary.md#имена-хранения
     */
    private const RENAMED = ['participants' => 'members', 'set_participant_policy' => 'set_member_policy', 'channel_post' => 'public_channel_post', 'worker_report' => 'subagent_report', 'memory_alias' => 'word_alias']; // glossary: old name

    /** The name a tool goes by now. */
    public static function current(string $name): string {
        return self::RENAMED[$name] ?? $name;
    }

    /**
     * Tools of module services are offered only while their service is up.
     *
     * spec: brief/skills-mcp.md#как-приложение-видит-сервисы
     * @param \Closure(string): bool $up
     */
    public function withServices(\Closure $up): void {
        $this->services = $up;
    }

    /** @throws \InvalidArgumentException the name or the schema of the tool is not one a model can call */
    public function register(Tool $tool): void {
        $definition = $tool->definition();
        $name = $definition->name;
        if (isset($this->tools[$name])) {
            throw new LogicException(sprintf('Tool "%s" is already registered', $name));
        }
        $problem = self::problem($name, $definition->parameters);
        if ($problem !== null) {
            throw new \InvalidArgumentException(sprintf('Tool "%s" is not registered: %s', mb_substr($name, 0, 80), $problem));
        }
        $this->tools[$name] = $tool;
    }

    /**
     * What is wrong with a tool for a model; null — nothing. A missing type of the root is taken as an object.
     *
     * spec: brief/agent-loop.md#инструменты — a tool is checked when it is registered (an MCP one above all)
     * ref: references/hermes-agent/tools/mcp_tool_schema.py@e96221fa:L78-L123 (_repair_object_shape) — hermes fills a
     *      missing object type; what cannot be read as an object of named properties is refused here
     * @param array<array-key, mixed> $parameters
     */
    private static function problem(string $name, array $parameters): ?string {
        if (preg_match('~^[A-Za-z0-9_-]{1,64}$~', $name) !== 1) {
            return 'the name is not 1-64 letters, digits, _ or -';
        }
        if (($parameters['type'] ?? 'object') !== 'object') {
            return 'the parameters are not an object';
        }
        $properties = $parameters['properties'] ?? [];
        if (!is_array($properties)) {
            return 'the properties are not a map';
        }
        foreach ($properties as $property => $schema) {
            if (!is_string($property) || !is_array($schema)) {
                return 'a property is not a named schema';
            }
        }
        $required = $parameters['required'] ?? [];
        if (!is_array($required)) {
            return 'required is not a list';
        }
        foreach ($required as $field) {
            if (!is_string($field) || !array_key_exists($field, $properties)) {
                return 'required names a property that is not there';
            }
        }
        return null;
    }

    /**
     * A tool of an MCP connection: offered only to runs of its context. False — the name is taken by a common tool or
     * by another connection of the context (the connection goes into the state names).
     *
     * spec: brief/skills-mcp.md#процессы-и-реестр-инструментов-по-контекстам — names are checked within the context
     * @throws \InvalidArgumentException the name or the schema of the tool is not one a model can call
     */
    public function registerIn(string $context, Tool $tool): bool {
        $definition = $tool->definition();
        $name = $definition->name;
        if (isset($this->tools[$name]) || isset($this->scoped[$context][$name])) {
            return false;
        }
        $problem = self::problem($name, $definition->parameters);
        if ($problem !== null) {
            throw new \InvalidArgumentException(sprintf('Tool "%s" is not registered: %s', mb_substr($name, 0, 80), $problem));
        }
        $this->scoped[$context][$name] = $tool;
        return true;
    }

    public function removeIn(string $context, string ...$names): void {
        foreach ($names as $name) {
            unset($this->scoped[$context][$name]);
        }
    }

    /** Takes tools out — those of an MCP server that was turned off or changed. */
    public function remove(string ...$names): void {
        foreach ($names as $name) {
            unset($this->tools[$name]);
        }
    }

    /** A tool of a context of MCP connections, whatever the context of the run: the mail tools of the core call a mailbox's. */
    public function inContext(string $context, string $name): ?Tool {
        return $this->scoped[$context][$name] ?? null;
    }

    /** A common tool, else a tool of the run's context of MCP connections. */
    public function get(string $name, ?MemberPolicy $policy = null): ?Tool {
        $name = self::current($name);
        $context = $policy?->mcpContext;
        return $this->tools[$name] ?? ($context === null ? null : ($this->scoped[$context][$name] ?? null));
    }

    /**
     * Tools the member may use: those of the core in registration order, then those of MCP servers by name. A server
     * comes and goes with its connection, and the tools before the conversation must stay the same for the prompt cache.
     *
     * spec: brief/agent-loop.md#порядок-инструментов
     * ref: references/hermes-agent/tools/mcp_tool_agent.py@e96221fa:L372-L402 (_merge_preserving_prefix) — a name sent to
     *      the model keeps its place; hermes keeps the list of a session, here the order follows from the names: a kept
     *      list would outlive a taken right
     *
     * @return list<string>
     */
    public function names(MemberPolicy $policy): array {
        $context = $policy->mcpContext;
        // a common tool registered after a connection took its name (the mail module came back) is offered once
        $scoped = $context === null ? [] : array_keys(array_diff_key($this->scoped[$context] ?? [], $this->tools));
        $names = [...array_keys($this->tools), ...$scoped];
        return self::ordered(array_values(array_filter($names, fn(string $name): bool => $this->allows($policy, $name))));
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private static function ordered(array $names): array {
        $mcp = array_values(array_filter($names, ToolSearch::deferrable(...)));
        sort($mcp, SORT_STRING);
        return [...array_values(array_filter($names, static fn(string $n): bool => !ToolSearch::deferrable($n))), ...$mcp];
    }

    /**
     * The tools the rights of the run hold that the agent itself does not offer now, with the first reason:
     * `service:<module>`, `machine`, `model`.
     *
     * spec: brief/agent-loop.md#редкие-инструменты--за-мостом
     * @return array<string, string>
     */
    public function offFor(MemberPolicy $policy): array {
        $off = [];
        foreach ($this->tools as $name => $tool) {
            $why = $this->off($tool);
            if ($why !== [] && $this->granted($policy, $name, $tool)) {
                $off[$name] = $why[0];
            }
        }
        return $off;
    }

    /** @return list<ToolDefinition> the tools of offFor() */
    public function offDefinitions(MemberPolicy $policy): array {
        return array_values(array_filter(array_map(fn(string $name): ?ToolDefinition => $this->get($name)?->definition(), array_keys($this->offFor($policy)))));
    }

    /**
     * Whether the member may call the tool: by the policy, and a tool that asks the owner for access to anyone
     * but the owner (the owner has every tool already).
     *
     * spec: brief/network.md#участник-просит-инструмент
     */
    public function allows(MemberPolicy $policy, string $name): bool {
        $name = self::current($name);
        $tool = $this->get($name, $policy);
        return $tool !== null && $this->off($tool) === [] && $this->granted($policy, $name, $tool);
    }

    /**
     * Every tool the run is not offered — the common ones and those of its own context of MCP connections, never of
     * another — with why: `service:<module>` (its module is not up), `machine` (no machine is
     * connected), `model` (its category of models is empty),
     * `rights` (not in the rights of the run).
     *
     * spec: brief/agent-loop.md#чего-у-собеседника-нет-и-как-это-получить
     * @return array<string, list<string>>
     */
    public function unavailable(MemberPolicy $policy): array {
        $context = $policy->mcpContext;
        $tools = $this->tools + ($context === null ? [] : $this->scoped[$context] ?? []);
        $missing = [];
        foreach ($tools as $name => $tool) {
            $why = $this->off($tool);
            if (!$this->granted($policy, $name, $tool)) {
                $why[] = 'rights';
            }
            // the tools about tools are not missing: they come with the rest or are no use alone
            if ($why !== [] && !($tool instanceof OfferedWithTools || $tool instanceof RequestsAccess || $tool instanceof ToolSearchTool)) {
                $missing[$name] = $why;
            }
        }
        return $missing;
    }

    /** @return list<string> why the agent itself does not offer the tool now, whoever asks */
    private function off(Tool $tool): array {
        $why = [];
        if ($tool instanceof NeedsService && ($this->services === null || !($this->services)($tool->service()))) {
            $why[] = 'service:' . $tool->service();
        }
        if ($tool instanceof Available && !$tool->available()) {
            // spec: brief/models.md#пустая-категория-и-провайдер-модели — a tool of an empty category is not offered
            $why[] = $tool instanceof NeedsMachine ? 'machine' : 'model';
        }
        return $why;
    }

    /**
     * The tool whose right and whose ban cover this one: writing a text onto a machine is a part of its files.
     *
     * spec: brief/connections.md#запись-содержимого-и-точечная-правка
     */
    public static function comesWith(string $name): ?string {
        return in_array($name, [Machines\MachineWriteTool::NAME, Machines\MachineEditTool::NAME], true) ? Machines\MachineFileTool::NAME : null;
    }

    /** Whether the rights of the run let it have the tool. */
    private function granted(MemberPolicy $policy, string $name, Tool $tool): bool {
        if ($tool instanceof OfferedWithTools) {
            // spec: brief/agent-loop.md#чего-у-собеседника-нет-и-как-это-получить — to the owner and to a run with tools
            return $policy->tools !== [];
        }
        if ($tool instanceof RequestsAccess) {
            // a subagent cannot ask the owner (spec: brief/orchestration.md#часть-1--синхронное-делегирование)
            return $policy->tools !== null && $policy->irreversible;
        }
        if ($tool instanceof ToolSearchTool) {
            // spec: brief/skills-mcp.md#mcp-ресурсы-и-поиск-инструментов — the bridge shows only the tools the member may use, so anyone may search
            return true;
        }
        if (!isset($this->tools[$name]) && $policy->mcpOpen) {
            // spec: brief/skills-mcp.md#процессы-и-реестр-инструментов-по-контекстам — a connection of the run's context
            //       was approved by the owner of that context: whoever works in the place uses it, without a place on
            //       their list; a narrowed run (a subagent, the self-review, a visitor in the group) goes by its list
            return true;
        }
        $with = self::comesWith($name);
        return $policy->allowsTool($name) || ($with !== null && $policy->allowsTool($with));
    }

    /** @return list<string> every registered tool */
    public function all(): array {
        return array_keys($this->tools);
    }

    /** @return list<ToolDefinition> */
    public function definitions(MemberPolicy $policy): array {
        return array_values(array_filter(array_map(fn(string $name): ?ToolDefinition => $this->get($name, $policy)?->definition(), $this->names($policy))));
    }
}
