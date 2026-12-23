<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Entity\LlmCall;
use OpenCCK\Domain\Repository\LlmCallRepository;

final class InMemoryLlmCallRepository implements LlmCallRepository, \OpenCCK\Domain\Repository\SpendRepository {
    /** @var list<LlmCall> */
    public array $calls = [];

    public function record(LlmCall $call): void {
        $this->calls[] = $call;
    }

    public function lastPrompt(int $conversationId): ?array {
        foreach (array_reverse($this->calls) as $c) {
            $tokens = $c->inputTokens + $c->cacheReadTokens + $c->cacheWriteTokens;
            if ($c->conversationId === $conversationId && $c->purpose === self::AGENT && $c->errorKind === null && $tokens > 0) {
                return ['model' => $c->model, 'tokens' => $tokens, 'fixed' => $c->fixedTokens];
            }
        }
        return null;
    }

    public function tokensUnder(int $runId): int {
        $sum = 0;
        foreach ($this->calls as $c) {
            $sum += $c->runId === $runId ? $c->inputTokens + $c->cacheWriteTokens + $c->outputTokens + intdiv($c->cacheReadTokens + 9, 10) : 0;
        }
        return $sum;
    }

    public function writtenUnder(int $runId): int {
        return array_sum(array_map(static fn(LlmCall $c): int => $c->runId === $runId ? $c->outputTokens : 0, $this->calls));
    }

    /** @var array<int, float> what each member spent today, set by a test */
    public array $spentBy = [];

    public function spentBy(int $memberId, \DateTimeImmutable $since): float {
        return $this->spentBy[$memberId] ?? 0.0;
    }

    /** Every recorded call counts as recent. */
    public function spentSince(\DateTimeImmutable $since): float {
        return array_sum(array_map(static fn(LlmCall $c): float => $c->costUsd ?? 0.0, $this->calls));
    }
}
