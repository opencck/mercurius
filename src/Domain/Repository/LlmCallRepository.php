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
     * in a conversation that went through; null — none recorded.
     *
     * spec: brief/client-app.md#сведения-для-шапки-чата
     *
     * @return array{model: string, tokens: int}|null
     */
    public function lastPrompt(int $conversationId): ?array;
}
