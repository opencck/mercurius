<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Agent\ObservedRequest;
use OpenCCK\Domain\Agent\RequestKind;
use OpenCCK\Domain\Agent\RequestsBefore;
use OpenCCK\Domain\Entity\LlmCall;
use DateTimeImmutable;
use OpenCCK\Domain\Repository\LlmCallRepository;
use OpenCCK\Domain\Repository\SpendRepository;

final class PostgresLlmCallRepository implements LlmCallRepository, SpendRepository {
    private const COLUMNS = 'conversation_id, purpose, model, finish_reason, error_kind, input_tokens, output_tokens,
        cache_read_tokens, cache_write_tokens, reasoning_tokens, cost_usd, duration_ms, run_id, cost_status, remote_usd, remote_tokens, fixed_tokens';
    private const OBSERVED = 'request_model, effort, request_kind, fp_tools, fp_system, fp_head, fp_all, messages, head_messages,
        diverged_at, request_diff, cache_miss, idle_ms, fixed_ascii, fixed_other, msg_ascii, msg_other, predicted_tokens, anchored';
    /** calls of a conversation looked through for the request before */
    private const LOOK_BACK = 50;

    public function __construct(private readonly PostgresLink $db, private readonly \Psr\Log\LoggerInterface $logger = new \Psr\Log\NullLogger()) {}

    /** @var (\Closure(): void)|null */
    private ?\Closure $recorded = null;

    /** @param \Closure(): void $recorded told of every call written */
    public function watch(\Closure $recorded): void {
        $this->recorded = $recorded;
    }

    public function record(LlmCall $call): void {
        $this->write($call);
        if ($this->recorded !== null) {
            ($this->recorded)();
        }
    }

    private function write(LlmCall $call): void {
        $seen = $call->observation;
        if ($seen !== null) {
            try {
                $this->insert($call, ', ' . self::OBSERVED, [
                    $seen->requestModel, $seen->effort, $seen->kind->value, $seen->fpTools, $seen->fpSystem, $seen->fpHead, $seen->fpAll,
                    $seen->messages, $seen->headMessages, $seen->divergedAt, $seen->diffNames(), $seen->miss?->value, $seen->idleMs,
                    $seen->fixedAscii, $seen->fixedOther, $seen->msgAscii, $seen->msgOther, $seen->predicted, $seen->anchored,
                ]);
                return;
            } catch (\Throwable $e) {
                // spec: brief/operations.md#наблюдение-запроса-и-причина-промаха-кеша — the row of the spend matters more than what was
                //       seen of the request: it is written without that
                $this->logger->warning('The observation of a call was not written', ['error' => $e::class]);
            }
        }
        $this->insert($call, '', []);
    }

    /**
     * @param literal-string $columns more columns, with a comma before them
     * @param list<string|int|bool|null> $values of those columns
     */
    private function insert(LlmCall $call, string $columns, array $values): void {
        $this->db->execute(
            'INSERT INTO llm_calls (' . self::COLUMNS . $columns . ')
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?' . str_repeat(', ?', count($values)) . ')',
            [
                $call->conversationId, $call->purpose, $call->model, $call->finishReason, $call->errorKind,
                $call->inputTokens, $call->outputTokens, $call->cacheReadTokens, $call->cacheWriteTokens,
                $call->reasoningTokens, $call->costUsd, $call->durationMs, $call->runId,
                \OpenCCK\Domain\Agent\TraceStep::costStatusOf($call->model, $call->costUsd),
                $call->remoteUsd, $call->remoteTokens, $call->fixedTokens,
                ...$values,
            ],
        );
    }

    public function requestsBefore(int $conversationId, string $model): RequestsBefore {
        $last = null;
        $any = $other = false;
        $rows = $this->db->execute(
            "SELECT request_model, effort, request_kind, error_kind, fp_tools, fp_system, fp_head, fp_all, messages, head_messages,
                    cache_read_tokens AS read, cache_write_tokens AS written, input_tokens AS plain,
                    extract(epoch FROM created_at)::float8 AS ended_at
             FROM llm_calls WHERE conversation_id = ? AND purpose = 'agent' ORDER BY id DESC LIMIT " . self::LOOK_BACK,
            [$conversationId],
        );
        foreach ($rows as $row) {
            $any = true;
            $text = static function (string $name) use ($row): ?string {
                $value = $row[$name] ?? null;
                return is_string($value) ? $value : null;
            };
            $number = static function (string $name) use ($row): int {
                $value = $row[$name] ?? null;
                return is_int($value) ? $value : 0;
            };
            [$tools, $system, $head, $all] = [$text('fp_tools'), $text('fp_system'), $text('fp_head'), $text('fp_all')];
            if ($tools === null || $system === null || $head === null || $all === null) {
                continue;
            }
            if ($text('request_model') !== $model) {
                $other = true;
            } elseif ($last === null && $text('request_kind') === RequestKind::Turn->value && $text('error_kind') === null) {
                $ended = $row['ended_at'] ?? null;
                $last = new ObservedRequest(
                    $tools, $system, $head, $all, $number('messages'), $number('head_messages'), $text('effort'),
                    $number('read'), $number('written'), $number('plain') + $number('read') + $number('written'),
                    is_float($ended) || is_int($ended) ? (float) $ended : null,
                );
            }
        }
        return new RequestsBefore($last, $any, $other);
    }

    public function sizes(int $conversationId, string $model, string $fpTools, string $fpSystem): array {
        $sizes = [];
        foreach ($this->db->execute(
            "WITH same AS (
                 SELECT input_tokens + cache_read_tokens + cache_write_tokens AS tokens, msg_ascii + msg_other AS chars FROM llm_calls
                 WHERE conversation_id = ? AND purpose = 'agent' AND error_kind IS NULL AND request_model = ? AND fp_tools = ? AND fp_system = ?
                   AND input_tokens + cache_read_tokens + cache_write_tokens > 0 AND msg_ascii IS NOT NULL AND msg_other IS NOT NULL
             )
             (SELECT tokens, chars FROM same ORDER BY chars LIMIT 1) UNION (SELECT tokens, chars FROM same ORDER BY chars DESC LIMIT 1)",
            [$conversationId, $model, $fpTools, $fpSystem],
        ) as $row) {
            [$tokens, $chars] = [$row['tokens'] ?? null, $row['chars'] ?? null];
            if (is_int($tokens) && is_int($chars)) {
                $sizes[] = ['tokens' => $tokens, 'chars' => $chars];
            }
        }
        return $sizes;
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
        return $this->sumUnder($runId, 'c.input_tokens + 2 * c.cache_write_tokens + c.output_tokens + (c.cache_read_tokens + 9) / 10');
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

    public function spentIn(int $conversationId): array {
        $row = $this->db->execute(
            "WITH RECURSIVE tree AS (
                 SELECT id FROM runs WHERE conversation_id = ?
                 UNION SELECT r.id FROM runs r JOIN tree t ON r.parent_run_id = t.id
             ), calls AS (
                 SELECT c.cost_usd, c.cost_status FROM llm_calls c JOIN tree t ON c.run_id = t.id
                 UNION ALL SELECT cost_usd, cost_status FROM llm_calls WHERE conversation_id = ? AND run_id IS NULL
             )
             SELECT coalesce(sum(cost_usd), 0)::float8 AS usd, count(*) FILTER (WHERE cost_status = 'unknown')::bigint AS unknown FROM calls",
            [$conversationId, $conversationId],
        )->fetchRow();
        [$usd, $unknown] = [$row['usd'] ?? null, $row['unknown'] ?? null];
        return ['usd' => is_float($usd) ? $usd : 0.0, 'unknown' => is_int($unknown) ? $unknown : 0];
    }

    public function spentSince(DateTimeImmutable $since): float {
        $row = $this->db->execute('SELECT coalesce(sum(cost_usd), 0)::float8 AS spent FROM llm_calls WHERE created_at >= to_timestamp(?)', [$since->getTimestamp()])->fetchRow();
        $spent = $row['spent'] ?? 0.0;
        return is_float($spent) ? $spent : 0.0;
    }
}
