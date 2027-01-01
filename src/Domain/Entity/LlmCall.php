<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Entity;

/**
 * A model call, as it is accounted: tokens, cost, duration, outcome — a row of llm_calls.
 *
 * spec: brief/operations.md#расход-что-знает-агент
 */
final class LlmCall {
    /**
     * @param non-empty-string $purpose why the call was made: chat, compaction, ...
     * @param non-negative-int $inputTokens
     * @param non-negative-int $outputTokens
     * @param non-negative-int $cacheReadTokens
     * @param non-negative-int $cacheWriteTokens
     * @param non-negative-int $reasoningTokens
     * @param non-negative-int $durationMs
     */
    public function __construct(
        public readonly ?int $conversationId,
        public readonly string $purpose,
        public readonly string $model,
        public readonly ?string $finishReason,
        public readonly ?string $errorKind,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
        public readonly int $cacheReadTokens,
        public readonly int $cacheWriteTokens,
        public readonly int $reasoningTokens,
        public readonly ?float $costUsd,
        public readonly int $durationMs,
        public readonly ?int $runId = null,
        /** what the call cost the peer that served it; null — not a model of a peer */
        public readonly ?float $remoteUsd = null,
        /** the tokens the peer counted for the call; null — not a model of a peer */
        public readonly ?int $remoteTokens = null,
        /** of the prompt: the system prompt and the tools offered, which no compaction shortens; null — not measured */
        public readonly ?int $fixedTokens = null,
        /** what was seen of the request of the loop; null — not a call of the loop */
        public readonly ?\OpenCCK\Domain\Agent\RequestObservation $observation = null,
    ) {}
}
