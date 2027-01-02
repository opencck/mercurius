<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use OpenCCK\Domain\Entity\LlmCall;

interface LlmCallRepository {
    /** the purpose of a call of the agent's own loop, as AgentLoop records it */
    public const AGENT = 'agent';

    public function record(LlmCall $call): void;

    /**
     * The model and the prompt tokens (input, cache read and cache write together) of the last call of the agent's loop
     * in a conversation that went through, and how much of them the system prompt and the tools were (null — not
     * measured); null — none recorded.
     *
     * spec: brief/client-app.md#сведения-для-шапки-чата
     *
     * @return array{model: string, tokens: int, fixed: ?int}|null
     */
    public function lastPrompt(int $conversationId): ?array;

    /**
     * The tokens the recorded calls of a run and of every run below it took, as the budget weighs them
     * (AgentLoop::budgetTokens): a subagent that goes on counts too.
     *
     * spec: brief/client-app.md#токены-хода
     */
    public function tokensUnder(int $runId): int;

    /**
     * The tokens the models wrote for a run and for every run below it.
     *
     * spec: brief/client-app.md#токены-хода
     */
    public function writtenUnder(int $runId): int;

    /**
     * What is known of the calls of the loop in a conversation before this one: the last usual request to $model that
     * went through, and whether there were any at all.
     *
     * spec: brief/operations.md#наблюдение-запроса-и-причина-промаха-кеша
     */
    public function requestsBefore(int $conversationId, string $model): \OpenCCK\Domain\Agent\RequestsBefore;

    /**
     * The smallest and the largest request of a conversation by the characters of its messages, among those with this
     * model, these tools and this system text: the tokens the provider counted and the characters.
     *
     * spec: brief/agent-loop.md#постоянная-часть-отрезком
     *
     * @return list<array{tokens: int, chars: int}>
     */
    public function sizes(int $conversationId, string $model, string $fpTools, string $fpSystem): array;
}
