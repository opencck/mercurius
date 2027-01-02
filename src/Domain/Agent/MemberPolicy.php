<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

use InvalidArgumentException;

/**
 * What a member may do: tools, run limits, sandbox limits, whether their runs may ask for approval.
 * No value may exceed the owner's.
 *
 * spec: brief/agent-loop.md#политика-участника
 */
final class MemberPolicy {
    private const RUN_KEYS = ['max_turns' => true, 'token_budget' => true, 'run_timeout' => true, 'tool_timeout' => true];
    private const SANDBOX_KEYS = ['disk_bytes' => true, 'processes' => true, 'cpu_seconds' => true, 'memory_bytes' => true, 'concurrent_commands' => true];

    /**
     * @param list<string>|null $tools allowed tool names; null — every tool
     */
    public function __construct(
        public readonly ?array $tools,
        public readonly RunLimits $run,
        public readonly ?SandboxLimits $sandbox,
        public readonly bool $mayRequestApproval,
        /** only calls that read run: the danger is judged per call, by its arguments (a POST is not a read) */
        public readonly bool $readOnly = false,
        /** irreversible calls may run (by approval or a saved grant); a subagent has not: it runs them only by a saved grant */
        public readonly bool $irreversible = true,
        /** USD a UTC day of this member may cost; 0 — no cap of their own (spec: brief/members.md#несколько-пользователей) */
        public readonly float $dailySpendUsd = 0.0,
        /**
         * The context whose MCP connections the run gets: owners, member:<id> or project:<id>; null — none.
         *
         * spec: brief/skills-mcp.md#процессы-и-реестр-инструментов-по-контекстам
         */
        public readonly ?string $mcpContext = null,
        /**
         * The run is the place itself (a member's private chat, a chat or job of a project): every connection of its
         * context comes without a place on the tools list. Any narrowing closes it — a subagent, the self-review, a
         * visitor in the group get connection tools only by their list.
         */
        public readonly bool $mcpOpen = false,
        /**
         * Whose folder the run works in: 0 — the root (the shared context), a member, the holder of a project; null —
         * the caller's own.
         *
         * spec: brief/agent-loop.md#папка-контекста
         */
        public readonly ?int $holder = null,
        /**
         * Saved grants let calls run. Not once somebody who may not ask for an approval wrote in the run: their words would
         * spend what the owner allowed to another person.
         *
         * spec: brief/channels.md#права-запуска-в-группе
         */
        public readonly bool $savedGrants = true,
    ) {}

    /**
     * The same policy in a context of MCP connections; $open — the run is the place itself. The folder follows the
     * context: the root for the owners', the member's for theirs; a project's is given, its owner is not in the name.
     */
    public function withMcpContext(?string $context, bool $open = false, ?int $holder = null): self {
        $holder ??= match (true) {
            $context === WorkContext::GLOBAL => 0,
            $context !== null && preg_match('/^member:(\d+)$/', $context, $m) === 1 => (int) $m[1],
            default => null,
        };
        return new self($this->tools, $this->run, $this->sandbox, $this->mayRequestApproval, $this->readOnly, $this->irreversible, $this->dailySpendUsd, $context, $context !== null && $open, $holder, $this->savedGrants);
    }

    /** The same policy with one more tool; every tool already — the same. */
    /** @param list<string> $names tools taken out */
    public function without(array $names): self {
        if ($this->tools === null || array_intersect($this->tools, $names) === []) {
            return $this;
        }
        return new self(array_values(array_diff($this->tools, $names)), $this->run, $this->sandbox, $this->mayRequestApproval, $this->readOnly, $this->irreversible, $this->dailySpendUsd, $this->mcpContext, $this->mcpOpen, $this->holder, $this->savedGrants);
    }

    public function withTool(string $name): self {
        if ($this->tools === null || in_array($name, $this->tools, true) || $name === '') {
            return $this;
        }
        return new self([...$this->tools, $name], $this->run, $this->sandbox, $this->mayRequestApproval, $this->readOnly, $this->irreversible, $this->dailySpendUsd, $this->mcpContext, $this->mcpOpen, $this->holder, $this->savedGrants);
    }

    /** The same policy where only calls that read run. */
    public function readOnlyCopy(): self {
        return new self($this->tools, $this->run, $this->sandbox, $this->mayRequestApproval, true, $this->irreversible, $this->dailySpendUsd, $this->mcpContext, $this->mcpOpen, $this->holder, $this->savedGrants);
    }

    public function allowsTool(string $name): bool {
        return $this->tools === null || in_array($name, $this->tools, true);
    }

    /** Every value at most the owner's: tools intersected, limits by minimum, approval only when both allow. */
    public function capTo(self $ceiling): self {
        $tools = match (true) {
            $ceiling->tools === null => $this->tools,
            $this->tools === null => $ceiling->tools,
            default => array_values(array_intersect($this->tools, $ceiling->tools)),
        };
        $sandbox = $ceiling->sandbox === null ? null : ($this->sandbox?->min($ceiling->sandbox) ?? $ceiling->sandbox);
        $cap = match (true) {
            $ceiling->dailySpendUsd <= 0.0 => $this->dailySpendUsd,
            $this->dailySpendUsd <= 0.0 => $ceiling->dailySpendUsd,
            default => min($this->dailySpendUsd, $ceiling->dailySpendUsd),
        };
        return new self(
            $tools,
            $this->run->min($ceiling->run),
            $sandbox,
            $this->mayRequestApproval && $ceiling->mayRequestApproval,
            readOnly: $this->readOnly || $ceiling->readOnly,
            irreversible: $this->irreversible && $ceiling->irreversible,
            dailySpendUsd: $cap,
            mcpContext: $this->mcpContext,
            mcpOpen: false,
            holder: $this->holder,
            savedGrants: $this->savedGrants && $ceiling->savedGrants,
        );
    }

    /**
     * Narrowed by another member of a group: tools, sandbox and rights as capTo. A run of the owner keeps its own
     * turns, tokens and time — the others cannot make the owner's work stop halfway — and the right to ask for a card:
     * the card shows the owner the exact call, and nothing runs without the owner's press.
     *
     * spec: brief/channels.md#права-запуска-в-группе — in a group the rights of the weakest active member
     */
    public function narrowedBy(self $other, bool $agentOwnersRun = false): self {
        $narrowed = $this->capTo($other);
        $grants = $narrowed->savedGrants && $other->mayRequestApproval;
        $run = $agentOwnersRun ? $this->run : $narrowed->run;
        $approval = $narrowed->mayRequestApproval || ($agentOwnersRun && $this->mayRequestApproval);
        return new self($narrowed->tools, $run, $narrowed->sandbox, $approval, $narrowed->readOnly, $narrowed->irreversible, $narrowed->dailySpendUsd, $narrowed->mcpContext, holder: $narrowed->holder, savedGrants: $grants);
    }

    /**
     * Applies stored overrides to the base policy of the role.
     *
     * @param array<array-key, mixed> $overrides
     * @throws InvalidArgumentException on unknown keys or bad values
     */
    public static function fromArray(array $overrides, self $base): self {
        $known = ['tools' => true, 'may_request_approval' => true, 'sandbox' => true, 'daily_spend_usd' => true] + self::RUN_KEYS;
        foreach (array_keys($overrides) as $key) {
            if (!isset($known[$key])) {
                throw new InvalidArgumentException(sprintf('Unknown policy key "%s"', $key));
            }
        }

        $tools = array_key_exists('tools', $overrides) ? self::tools($overrides['tools']) : $base->tools;
        $approval = $base->mayRequestApproval;
        if (array_key_exists('may_request_approval', $overrides)) {
            if (!is_bool($overrides['may_request_approval'])) {
                throw new InvalidArgumentException('may_request_approval must be a boolean');
            }
            $approval = $overrides['may_request_approval'];
        }
        $sandbox = array_key_exists('sandbox', $overrides) ? self::sandbox($overrides['sandbox'], $base->sandbox) : $base->sandbox;
        $run = new RunLimits(
            self::pick($overrides, 'max_turns', $base->run->maxTurns),
            self::pick($overrides, 'token_budget', $base->run->tokenBudget),
            self::pick($overrides, 'run_timeout', $base->run->runTimeout),
            self::pick($overrides, 'tool_timeout', $base->run->toolTimeout),
        );

        $cap = $base->dailySpendUsd;
        if (array_key_exists('daily_spend_usd', $overrides)) {
            $value = $overrides['daily_spend_usd'];
            if (!(is_int($value) || is_float($value)) || $value < 0 || $value > 10_000) {
                throw new InvalidArgumentException('daily_spend_usd must be a number of USD from 0 (no cap) to 10000');
            }
            $cap = (float) $value;
        }

        return new self($tools, $run, $sandbox, $approval, dailySpendUsd: $cap);
    }

    /** @return array<string, mixed> every value, in the form fromArray() accepts */
    public function toArray(): array {
        $array = [
            'tools' => $this->tools,
            'max_turns' => $this->run->maxTurns,
            'token_budget' => $this->run->tokenBudget,
            'run_timeout' => $this->run->runTimeout,
            'tool_timeout' => $this->run->toolTimeout,
            'may_request_approval' => $this->mayRequestApproval,
            'daily_spend_usd' => $this->dailySpendUsd,
        ];
        if ($this->sandbox !== null) {
            $array['sandbox'] = [
                'disk_bytes' => $this->sandbox->diskBytes,
                'processes' => $this->sandbox->processes,
                'cpu_seconds' => $this->sandbox->cpuSeconds,
                'memory_bytes' => $this->sandbox->memoryBytes,
                'concurrent_commands' => $this->sandbox->concurrentCommands,
            ];
        }
        return $array;
    }

    /** @return list<string>|null */
    private static function tools(mixed $value): ?array {
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException('tools must be a list of tool names or null');
        }
        $tools = [];
        foreach ($value as $name) {
            if (!is_string($name) || $name === '') {
                throw new InvalidArgumentException('tools must be a list of tool names or null');
            }
            $tools[] = $name;
        }
        return array_values(array_unique($tools));
    }

    private static function sandbox(mixed $value, ?SandboxLimits $base): SandboxLimits {
        if (!is_array($value)) {
            throw new InvalidArgumentException('sandbox must be an object');
        }
        if ($base === null) {
            throw new InvalidArgumentException('Sandbox limits are not configured');
        }
        foreach (array_keys($value) as $key) {
            if (!is_string($key) || !isset(self::SANDBOX_KEYS[$key])) {
                throw new InvalidArgumentException(sprintf('Unknown sandbox key "%s"', (string) $key));
            }
        }
        return new SandboxLimits(
            self::pick($value, 'disk_bytes', $base->diskBytes),
            self::pick($value, 'processes', $base->processes),
            self::pick($value, 'cpu_seconds', $base->cpuSeconds),
            // 0 is no limit of the address space: what toArray() writes for such sandboxes reads back
            array_key_exists('memory_bytes', $value) && $value['memory_bytes'] === 0 ? 0 : self::pick($value, 'memory_bytes', $base->memoryBytes),
            self::pick($value, 'concurrent_commands', $base->concurrentCommands),
        );
    }

    /**
     * @param array<array-key, mixed> $values
     * @param non-negative-int $default the base; 0 only for the address space, where it is no limit
     * @return non-negative-int
     */
    private static function pick(array $values, string $key, int $default): int {
        return array_key_exists($key, $values) ? self::positive($key, $values[$key]) : $default;
    }

    /** @return positive-int */
    private static function positive(string $key, mixed $value): int {
        if (!is_int($value) || $value < 1) {
            throw new InvalidArgumentException(sprintf('%s must be a positive integer', $key));
        }
        return $value;
    }
}
