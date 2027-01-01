<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * What is kept of a request beside its tokens: fingerprints of its parts, where it stopped repeating the request
 * before, why the prompt cache was missed and how large it was in characters. No text of the request.
 *
 * spec: brief/operations.md#наблюдение-запроса-и-причина-промаха-кеша
 */
final class RequestObservation {
    /**
     * @param int|null $divergedAt the first message that differs: 0 — the system text, 1 — the next one; -1 — the
     *        request before is repeated whole; null — there was nothing to compare with
     * @param list<RequestPart>|null $diff the parts that differ from the request before; null — not compared
     */
    public function __construct(
        public readonly string $requestModel,
        public readonly ?string $effort,
        public readonly RequestKind $kind,
        public readonly ?string $fpTools,
        public readonly ?string $fpSystem,
        public readonly ?string $fpHead,
        public readonly ?string $fpAll,
        public readonly int $messages,
        public readonly int $headMessages,
        public readonly int $fixedAscii,
        public readonly int $fixedOther,
        public readonly int $msgAscii,
        public readonly int $msgOther,
        public readonly ?int $predicted = null,
        public readonly ?bool $anchored = null,
        public readonly ?int $divergedAt = null,
        public readonly ?array $diff = null,
        public readonly ?CacheMissCause $miss = null,
        public readonly ?int $idleMs = null,
    ) {}

    /** The names of the parts that differ, joined; null — not compared. */
    public function diffNames(): ?string {
        return $this->diff === null ? null : implode(',', array_map(static fn(RequestPart $p): string => $p->value, $this->diff));
    }

    /**
     * What a step of a trace keeps.
     *
     * @return array<string, int|string>
     */
    public function notes(): array {
        $notes = [
            'cache_miss' => $this->miss?->value,
            'request_diff' => $this->diff === [] ? null : $this->diffNames(),
            'diverged_at' => $this->divergedAt === -1 ? null : $this->divergedAt,
            'idle_ms' => $this->miss === null ? null : $this->idleMs,
        ];
        return array_filter($notes, static fn(int|string|null $v): bool => $v !== null);
    }
}
