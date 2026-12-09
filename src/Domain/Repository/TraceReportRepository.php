<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use DateTimeImmutable;

/**
 * Read-only figures for the owner's reports: spend by model and day, recent and costliest runs.
 *
 * spec: brief/operations.md#команды-и-отчёты-владельца-агента — /usage, /runs
 */
interface TraceReportRepository {
    /**
     * remoteTokens and remote — for a model of a neighbour: what the neighbour counted and what the calls cost it there
     * (null — the price of a call was not told); this agent pays nothing for them.
     *
     * spec: brief/network.md#расход-и-стоимость-моделей-соседа
     * @return list<array{model: string, calls: int, input: int, output: int, cost: float, remoteTokens?: int, remote?: ?float}> costliest first
     */
    public function usageByModel(DateTimeImmutable $since): array;

    /**
     * Spend split as the query says, the costliest first. chat — the group's title (null for a private chat), chatId
     * and thread — where, project — the project of that topic or chat, person — the member, label — the model or
     * the day.
     *
     * @return list<array{chat: ?string, chatId: ?string, thread: string, project: ?string, person: ?string, label: string, calls: int, input: int, output: int, cost: float, remoteTokens?: int, remote?: ?float}>
     *         remoteTokens and remote — as in usageByModel
     */
    public function breakdown(\OpenCCK\Domain\Agent\SpendQuery $query): array;

    /** @return list<array{day: string, calls: int, cost: float}> newest first */
    public function usageByDay(DateTimeImmutable $since): array;

    /** @return list<array{id: int, cost: float, tokens: int}> */
    public function costliestRuns(DateTimeImmutable $since, int $limit): array;

    /**
     * Top-level runs, newest first; with $ids — those runs, a subagent's spend in its parent's.
     *
     * @param list<int> $ids
     * @return list<array{id: int, status: string, reason: ?string, model: string, turns: int, tokens: int, active_ms: int, cost: float, started: string, helpers?: list<array{model: string, tokens: int, cost: float}>}>
     *         helpers — the other models the run called (search, vision, a fallback): their tokens and money
     */
    public function recentRuns(int $limit, ?string $status = null, array $ids = []): array;

    /**
     * Why the model of a run was chosen: the decisions taken for it, oldest first.
     *
     * @return list<array{method: string, class: string, model: string, reason: string}>
     */
    public function decisions(int $runId): array;

    /**
     * How the agent delegated: top-level runs and those that delegated, subagent runs, cascade retries, reviewers and
     * their rejections, background delegations.
     *
     * spec: brief/orchestration.md#часть-4--проверяющий-и-данные-трасс — /delegation
     *
     * @return array{top: int, delegating: int, subagents: int, cascades: int, reviewers: int, rejected: int, background: int}
     */
    public function delegation(DateTimeImmutable $since): array;

    /** @return list<array{model: string, runs: int, answered: int, failed: int, tokens: int, cost: float, active_ms: int}> subagent runs by model, most used first */
    public function subagentModels(DateTimeImmutable $since): array;

    /**
     * Tool calls by tool: how many, how many failed, the average time; from the trace steps.
     *
     * spec: brief/operations.md#команды-и-отчёты-владельца-агента — /usage: tools
     *
     * @return list<array{name: string, calls: int, errors: int, avg_ms: int}> most called first
     */
    public function toolsUsage(DateTimeImmutable $since): array;

    /**
     * The longest steps of the period (not whole runs): which run, what kind, what, how long.
     *
     * @return list<array{run: int, kind: string, name: string, ms: int}> longest first
     */
    public function longestSteps(DateTimeImmutable $since, int $limit): array;

    /**
     * Tokens of the runs that delegated, split into their own and their subagents'.
     *
     * spec: brief/operations.md#команды-и-отчёты-владельца-агента — /delegation: the orchestrator's share of tokens
     *
     * @return array{orchestrator: int, subagents: int}
     */
    public function delegationTokens(DateTimeImmutable $since): array;

    /**
     * Spend by the version of the system prompt of the conversation a call was made in: runs, calls and cost; null —
     * a conversation opened before versions were kept, or a call without one.
     *
     * spec: brief/operations.md#команды-и-отчёты-владельца-агента — /usage by prompt_version
     *
     * @return list<array{version: ?int, runs: int, calls: int, cost: float}> newest version first
     */
    public function usageByPromptVersion(DateTimeImmutable $since): array;

    /**
     * Delegation by the version of the orchestrator's system prompt: its top-level runs, those that delegated, their
     * subagent runs (retries and reviewers too) and what the subagents cost.
     *
     * spec: brief/operations.md#команды-и-отчёты-владельца-агента — /delegation by prompt_version
     *
     * @return list<array{version: ?int, top: int, delegating: int, subagents: int, cost: float}> newest version first
     */
    public function delegationByPromptVersion(DateTimeImmutable $since): array;
}
