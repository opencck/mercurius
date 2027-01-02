<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Config;

use OpenCCK\Domain\Agent\RunLimits;

/**
 * Limits of one agent run. They are the owner's limits and the ceiling for every other member.
 *
 * spec: brief/agent-loop.md#лимиты — defaults and what each limit bounds
 */
final class AgentSettings {
    /**
     * @param positive-int $maxTurns model calls per run
     * @param positive-int $tokenBudget input + output tokens per run
     * @param positive-int $runTimeout seconds per run, approval waits excluded
     * @param positive-int $toolTimeout seconds per tool call, at most 600
     * @param positive-int $approvalTimeout seconds the owner has to answer an approval card; silence is a denial
     * @param positive-int $subagentMaxTurns model calls of one subagent
     * @param positive-int $subagentTokenBudget tokens of one subagent at most, taken from the orchestrator's budget
     * @param positive-int $maxSubagentsPerRun subagent runs (retries and reviewers included) one run may start
     * @param float $dailySpendCap USD a UTC day may cost over all runs; 0 — no cap
     * @param float $monthlySpendCap USD a UTC month may cost; 0 — no cap
     * @param positive-int $questionTimeout seconds a question with options waits for the person (spec: brief/agent-loop.md#вопрос-с-вариантами)
     */
    private function __construct(
        public readonly int $maxTurns,
        public readonly int $tokenBudget,
        public readonly int $runTimeout,
        public readonly int $toolTimeout,
        public readonly int $approvalTimeout,
        public readonly int $subagentMaxTurns,
        public readonly int $subagentTokenBudget,
        public readonly int $maxSubagentsPerRun = 10,
        public readonly float $dailySpendCap = 0.0,
        public readonly float $monthlySpendCap = 0.0,
        public readonly int $questionTimeout = 90,
    ) {}

    /**
     * @param array<array-key, mixed> $env
     * @throws ConfigException
     */
    public static function fromEnv(array $env): self {
        return new self(
            // spec: brief/agent-loop.md#значения-по-умолчанию — 750 turns, 1 million tokens, 8 hours; a subagent 375 turns
            maxTurns: Env::positiveInt($env, 'AGENT_MAX_TURNS', 750, 10_000),
            tokenBudget: Env::positiveInt($env, 'AGENT_TOKEN_BUDGET', 5_000_000, 50_000_000),
            runTimeout: Env::positiveInt($env, 'AGENT_RUN_TIMEOUT', 28_800, 86_400),
            toolTimeout: Env::positiveInt($env, 'AGENT_TOOL_TIMEOUT', 225, 600),
            approvalTimeout: Env::positiveInt($env, 'AGENT_APPROVAL_TIMEOUT', 1800, 86_400),
            subagentMaxTurns: Env::positiveInt($env, 'AGENT_SUBAGENT_MAX_TURNS', 375, 5_000),
            subagentTokenBudget: Env::positiveInt($env, 'AGENT_SUBAGENT_TOKEN_BUDGET', 1_500_000, 10_000_000),
            maxSubagentsPerRun: Env::positiveInt($env, 'AGENT_MAX_SUBAGENTS_PER_RUN', 13, 100),
            dailySpendCap: self::usd($env, 'AGENT_DAILY_SPEND_CAP'),
            monthlySpendCap: self::usd($env, 'AGENT_MONTHLY_SPEND_CAP'),
            // spec: brief/agent-loop.md#вопрос-с-вариантами — decided by the owner 2026-12-15: briefly, 90 seconds
            questionTimeout: Env::positiveInt($env, 'AGENT_QUESTION_TIMEOUT', 90, 540),
        );
    }

    /**
     * @param array<array-key, mixed> $env
     * @throws ConfigException
     */
    private static function usd(array $env, string $name): float {
        $value = Env::raw($env, $name);
        if ($value === null) {
            return 0.0;
        }
        if (!is_numeric($value) || (float) $value < 0.0) {
            throw ConfigException::invalid($name, 'a sum in USD, 0 or more');
        }
        return (float) $value;
    }

    public function agentOwnerLimits(): RunLimits {
        return new RunLimits($this->maxTurns, $this->tokenBudget, $this->runTimeout, $this->toolTimeout);
    }
}
