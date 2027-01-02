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

    public function sizes(int $conversationId, string $model, string $fpTools, string $fpSystem): array {
        $sizes = [];
        foreach ($this->calls as $c) {
            $seen = $c->observation;
            $tokens = $c->inputTokens + $c->cacheReadTokens + $c->cacheWriteTokens;
            if ($c->conversationId === $conversationId && $c->errorKind === null && $tokens > 0 && $seen !== null && $seen->requestModel === $model && $seen->fpTools === $fpTools && $seen->fpSystem === $fpSystem) {
                $sizes[] = ['tokens' => $tokens, 'chars' => $seen->msgAscii + $seen->msgOther];
            }
        }
        return $sizes;
    }

    /** set by a test: the store does not answer */
    public bool $failObserved = false;

    public function requestsBefore(int $conversationId, string $model): \OpenCCK\Domain\Agent\RequestsBefore {
        if ($this->failObserved) {
            throw new \RuntimeException('The store does not answer');
        }
        $last = null;
        $any = $other = false;
        foreach (array_reverse($this->calls) as $c) {
            if ($c->conversationId !== $conversationId || $c->purpose !== self::AGENT) {
                continue;
            }
            $any = true;
            $seen = $c->observation;
            if ($seen === null || $seen->fpTools === null || $seen->fpSystem === null || $seen->fpHead === null || $seen->fpAll === null) {
                continue;
            }
            $other = $other || $seen->requestModel !== $model;
            if ($last === null && $seen->requestModel === $model && $seen->kind === \OpenCCK\Domain\Agent\RequestKind::Turn && $c->errorKind === null) {
                $last = new \OpenCCK\Domain\Agent\ObservedRequest($seen->fpTools, $seen->fpSystem, $seen->fpHead, $seen->fpAll, $seen->messages, $seen->headMessages, $seen->effort, $c->cacheReadTokens, $c->cacheWriteTokens, $c->inputTokens + $c->cacheReadTokens + $c->cacheWriteTokens, null);
            }
        }
        return new \OpenCCK\Domain\Agent\RequestsBefore($last, $any, $other);
    }

    public function tokensUnder(int $runId): int {
        $sum = 0;
        foreach ($this->calls as $c) {
            $sum += $c->runId === $runId ? $c->inputTokens + 2 * $c->cacheWriteTokens + $c->outputTokens + intdiv($c->cacheReadTokens + 9, 10) : 0;
        }
        return $sum;
    }

    public function writtenUnder(int $runId): int {
        return array_sum(array_map(static fn(LlmCall $c): int => $c->runId === $runId ? $c->outputTokens : 0, $this->calls));
    }

    /** @var array<int, float> what each member spent today, set by a test */
    public array $spentBy = [];

    public function spentIn(int $conversationId): array {
        $own = array_filter($this->calls, static fn(LlmCall $c): bool => $c->conversationId === $conversationId);
        return ['usd' => array_sum(array_map(static fn(LlmCall $c): float => $c->costUsd ?? 0.0, $own)), 'unknown' => count(array_filter($own, static fn(LlmCall $c): bool => $c->costUsd === null))];
    }

    public function spentBy(int $memberId, \DateTimeImmutable $since): float {
        return $this->spentBy[$memberId] ?? 0.0;
    }

    /** Every recorded call counts as recent. */
    public function spentSince(\DateTimeImmutable $since): float {
        return array_sum(array_map(static fn(LlmCall $c): float => $c->costUsd ?? 0.0, $this->calls));
    }
}
