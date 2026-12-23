<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Entity\LlmCall;
use DateTimeImmutable;
use OpenCCK\Domain\Repository\LlmCallRepository;
use OpenCCK\Domain\Repository\SpendRepository;

final class PostgresLlmCallRepository implements LlmCallRepository, SpendRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function record(LlmCall $call): void {
        $this->db->execute(
            'INSERT INTO llm_calls (conversation_id, purpose, model, finish_reason, error_kind, input_tokens, output_tokens,
                cache_read_tokens, cache_write_tokens, reasoning_tokens, cost_usd, duration_ms, run_id, cost_status, remote_usd, remote_tokens, fixed_tokens)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $call->conversationId, $call->purpose, $call->model, $call->finishReason, $call->errorKind,
                $call->inputTokens, $call->outputTokens, $call->cacheReadTokens, $call->cacheWriteTokens,
                $call->reasoningTokens, $call->costUsd, $call->durationMs, $call->runId,
                \OpenCCK\Domain\Agent\TraceStep::costStatusOf($call->model, $call->costUsd),
                $call->remoteUsd, $call->remoteTokens, $call->fixedTokens,
            ],
        );
    }

    public function lastPrompt(int $conversationId): ?array {
        $row = $this->db->execute(
            "SELECT model, input_tokens + cache_read_tokens + cache_write_tokens AS tokens, fixed_tokens FROM llm_calls
             WHERE conversation_id = ? AND purpose = 'agent' AND error_kind IS NULL
               AND input_tokens + cache_read_tokens + cache_write_tokens > 0
             ORDER BY id DESC LIMIT 1",
            [$conversationId],
        )->fetchRow();
        $model = $row['model'] ?? null;
        $tokens = $row['tokens'] ?? null;
        $fixed = $row['fixed_tokens'] ?? null;
        return is_string($model) && is_int($tokens) ? ['model' => $model, 'tokens' => $tokens, 'fixed' => is_int($fixed) ? $fixed : null] : null;
    }

    public function tokensUnder(int $runId): int {
        return $this->sumUnder($runId, 'c.input_tokens + c.cache_write_tokens + c.output_tokens + (c.cache_read_tokens + 9) / 10');
    }

    public function writtenUnder(int $runId): int {
        return $this->sumUnder($runId, 'c.output_tokens');
    }

    /** @param literal-string $what of a call `c` */
    private function sumUnder(int $runId, string $what): int {
        $row = $this->db->execute(
            'WITH RECURSIVE tree AS (
                 SELECT id FROM runs WHERE id = ?
                 UNION SELECT r.id FROM runs r JOIN tree t ON r.parent_run_id = t.id
             )
             SELECT coalesce(sum(' . $what . '), 0)::bigint AS tokens
             FROM llm_calls c JOIN tree t ON c.run_id = t.id',
            [$runId],
        )->fetchRow();
        $tokens = $row['tokens'] ?? 0;
        return is_int($tokens) ? $tokens : 0;
    }

    public function spentBy(int $memberId, DateTimeImmutable $since): float {
        $row = $this->db->execute(
            'SELECT coalesce(sum(c.cost_usd), 0)::float8 AS spent FROM llm_calls c JOIN conversations v ON v.id = c.conversation_id
             WHERE v.member_id = ? AND c.created_at >= to_timestamp(?)',
            [$memberId, $since->getTimestamp()],
        )->fetchRow();
        $spent = $row['spent'] ?? 0.0;
        return is_float($spent) ? $spent : 0.0;
    }

    public function spentSince(DateTimeImmutable $since): float {
        $row = $this->db->execute('SELECT coalesce(sum(cost_usd), 0)::float8 AS spent FROM llm_calls WHERE created_at >= to_timestamp(?)', [$since->getTimestamp()])->fetchRow();
        $spent = $row['spent'] ?? 0.0;
        return is_float($spent) ? $spent : 0.0;
    }
}
