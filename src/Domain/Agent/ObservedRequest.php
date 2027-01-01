<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * The last usual request of a conversation to a model, as far as the next one is compared with it.
 *
 * spec: brief/operations.md#наблюдение-запроса-и-причина-промаха-кеша
 */
final class ObservedRequest {
    /**
     * @param string $digests 16 bytes of each message, joined; '' — only the fingerprints are known
     * @param float|null $endedAt seconds of the wall clock
     */
    public function __construct(
        public readonly string $tools,
        public readonly string $system,
        public readonly string $head,
        public readonly string $all,
        public readonly int $messages,
        public readonly int $headMessages,
        public readonly ?string $effort,
        public readonly int $read,
        public readonly int $written,
        public readonly int $prompt,
        public readonly ?float $endedAt,
        public readonly string $digests = '',
    ) {}
}
