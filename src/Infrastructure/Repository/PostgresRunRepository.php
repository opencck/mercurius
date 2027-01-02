<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use Amp\Sql\SqlQueryError;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\RunStatus;
use OpenCCK\Domain\Agent\StopReason;
use OpenCCK\Domain\Repository\RunRepository;
use UnexpectedValueException;

/**
 * spec: brief/agent-loop.md#лимиты — the budget is reserved by one conditional UPDATE, never checked afterwards
 * ref: docs/backendbytes-multi-agent-orchestrator-backend.md:L324-L342 (fetched 2026-11-16) — reserve the worst case,
 *      reconcile with the actual spend; a compare-and-swap there, a conditional UPDATE here
 */
final class PostgresRunRepository implements RunRepository {
    private const COLUMNS = 'id, conversation_id, member_id, parent_run_id, model, status, stop_reason, max_turns, token_budget,
        run_timeout, tool_timeout, turns, tokens_used, tokens_reserved, active_ms, prompt_anchor, warned, outside, fallback_model, loop_history, role, reasoning_effort, effort_scope, narrowed_by, anchor_messages, response_limit, part_rights';

    public function __construct(private readonly PostgresLink $db) {}

    public function start(int $conversationId, int $memberId, string $model, RunLimits $limits, ?int $parentRunId = null, ?string $outside = null, ?string $role = null, ?string $reasoningEffort = null, ?string $effortScope = null, array $narrowedBy = []): ?Run {
        try {
            $row = $this->db->execute(
                'INSERT INTO runs (conversation_id, member_id, parent_run_id, model, status, max_turns, token_budget, run_timeout, tool_timeout, outside, role, reasoning_effort, effort_scope, narrowed_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb)
                 RETURNING ' . self::COLUMNS,
                [$conversationId, $memberId, $parentRunId, $model, RunStatus::Running->value, $limits->maxTurns, $limits->tokenBudget, $limits->runTimeout, $limits->toolTimeout, $outside, $role, $reasoningEffort, $effortScope, json_encode($narrowedBy, JSON_THROW_ON_ERROR)],
            )->fetchRow();
        } catch (SqlQueryError $e) {
            if (str_contains($e->getMessage(), 'runs_one_active_per_conversation')) {
                return null;
            }
            throw $e;
        }
        return $row === null ? null : self::run($row);
    }

    public function find(int $id): ?Run {
        $row = $this->db->execute('SELECT ' . self::COLUMNS . ' FROM runs WHERE id = ?', [$id])->fetchRow();
        return $row === null ? null : self::run($row);
    }

    public function setPartRights(int $runId, array $tools, string $mode, string $memory): void {
        $this->db->execute('UPDATE runs SET part_rights = ?::jsonb WHERE id = ?', [json_encode(['tools' => $tools, 'mode' => $mode, 'memory' => $memory], JSON_THROW_ON_ERROR), $runId]);
    }

    public function runsIn(int $conversationId): int {
        $n = $this->db->execute('SELECT count(*)::int AS n FROM runs WHERE conversation_id = ?', [$conversationId])->fetchRow()['n'] ?? 0;
        return is_int($n) ? $n : 0;
    }

    public function active(int $conversationId): ?Run {
        $row = $this->db->execute(
            'SELECT ' . self::COLUMNS . " FROM runs WHERE conversation_id = ? AND status IN ('running', 'waiting_approval')",
            [$conversationId],
        )->fetchRow();
        return $row === null ? null : self::run($row);
    }

    public function beganAt(int $runId): ?\DateTimeImmutable {
        /** @var mixed $at */
        $at = $this->db->execute('SELECT created_at::text AS at FROM runs WHERE id = ?', [$runId])->fetchRow()['at'] ?? null;
        return is_string($at) ? new \DateTimeImmutable($at) : null;
    }

    public function spans(array $runIds): array {
        if ($runIds === []) {
            return [];
        }
        $found = [];
        $iso = "'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"'";
        $rows = $this->db->execute(
            "SELECT id, to_char(created_at AT TIME ZONE 'UTC', $iso) AS began,
                CASE WHEN status IN ('running', 'waiting_approval') THEN NULL ELSE to_char(updated_at AT TIME ZONE 'UTC', $iso) END AS ended
             FROM runs WHERE id = ANY(?::bigint[])",
            ['{' . implode(',', $runIds) . '}'],
        );
        foreach ($rows as $row) {
            /** @var array{id: int, began: string, ended: ?string} $row */
            $found[$row['id']] = ['began' => $row['began'], 'ended' => $row['ended']];
        }
        return $found;
    }

    public function startedAt(int $conversationId): ?\DateTimeImmutable {
        $row = $this->db->execute("SELECT created_at::text AS at FROM runs WHERE conversation_id = ? AND status IN ('running', 'waiting_approval')", [$conversationId])->fetchRow();
        /** @var mixed $at */
        $at = $row['at'] ?? null;
        return is_string($at) ? new \DateTimeImmutable($at) : null;
    }

    public function unfinished(): array {
        $runs = [];
        foreach ($this->db->query('SELECT ' . self::COLUMNS . " FROM runs WHERE status = 'running' ORDER BY id") as $row) {
            $runs[] = self::run($row);
        }
        return $runs;
    }

    public function reserve(int $runId, int $tokens): bool {
        $row = $this->db->execute(
            'UPDATE runs SET tokens_reserved = tokens_reserved + ?, updated_at = now()
             WHERE id = ? AND tokens_used + tokens_reserved + ? <= token_budget
             RETURNING id',
            [$tokens, $runId, $tokens],
        )->fetchRow();
        return $row !== null;
    }

    public function settle(int $runId, int $reserved, int $actual, ?int $promptAnchor = null, ?int $anchorMessages = null): void {
        $this->db->execute(
            'UPDATE runs SET tokens_reserved = GREATEST(0, tokens_reserved - ?), tokens_used = tokens_used + ?, turns = turns + 1, updated_at = now(),
                prompt_anchor = COALESCE(?::integer, prompt_anchor), anchor_messages = CASE WHEN ?::integer IS NULL THEN anchor_messages ELSE ?::integer END
             WHERE id = ?',
            [$reserved, $actual, $promptAnchor, $promptAnchor, $anchorMessages, $runId],
        );
    }

    public function settleAuxiliary(int $runId, int $reserved, int $actual): void {
        $this->db->execute(
            'UPDATE runs SET tokens_reserved = GREATEST(0, tokens_reserved - ?), tokens_used = tokens_used + ?, updated_at = now()
             WHERE id = ?',
            [$reserved, $actual, $runId],
        );
    }

    public function capReserve(int $runId, int $held): void {
        $this->db->execute('UPDATE runs SET tokens_reserved = LEAST(tokens_reserved, ?) WHERE id = ?', [max(0, $held), $runId]);
    }

    public function resetAnchor(int $runId): void {
        $this->db->execute('UPDATE runs SET prompt_anchor = 0, anchor_messages = NULL, updated_at = now() WHERE id = ?', [$runId]);
    }

    public function keepResponseLimit(int $runId, int $limit): void {
        $this->db->execute('UPDATE runs SET response_limit = ?, updated_at = now() WHERE id = ?', [$limit, $runId]);
    }

    public function addActiveTime(int $runId, int $ms): void {
        $this->db->execute('UPDATE runs SET active_ms = active_ms + ?, updated_at = now() WHERE id = ?', [$ms, $runId]);
    }

    public function markOutside(int $runId, string $source): void {
        $this->db->execute(
            "UPDATE runs SET outside = CASE WHEN outside IS NULL THEN ? ELSE outside || ', ' || ? END, updated_at = now()
             WHERE id = ? AND (outside IS NULL OR NOT (? = ANY (string_to_array(outside, ', '))))",
            [$source, $source, $runId, $source],
        );
    }

    public function narrow(int $runId, int $memberId): void {
        $member = json_encode([$memberId], JSON_THROW_ON_ERROR);
        $this->db->execute(
            'UPDATE runs SET narrowed_by = narrowed_by || ?::jsonb, updated_at = now() WHERE id = ? AND NOT narrowed_by @> ?::jsonb',
            [$member, $runId, $member],
        );
    }

    public function switchModel(int $runId, string $model): void {
        $this->db->execute('UPDATE runs SET fallback_model = ?, updated_at = now() WHERE id = ?', [$model, $runId]);
    }

    public function saveLoopHistory(int $runId, array $history): void {
        $this->db->execute('UPDATE runs SET loop_history = ?::jsonb WHERE id = ?', [json_encode($history, JSON_THROW_ON_ERROR), $runId]);
    }

    public function markWarned(int $runId): void {
        $this->db->execute('UPDATE runs SET warned = true, updated_at = now() WHERE id = ?', [$runId]);
    }

    public function finish(int $runId, RunStatus $status, ?StopReason $reason): void {
        $this->db->execute(
            'UPDATE runs SET status = ?, stop_reason = ?, tokens_reserved = 0, updated_at = now() WHERE id = ?',
            [$status->value, $reason?->value, $runId],
        );
    }

    public function setStatus(int $runId, RunStatus $status): void {
        $this->db->execute('UPDATE runs SET status = ?, updated_at = now() WHERE id = ?', [$status->value, $runId]);
    }

    public function transition(int $runId, RunStatus $from, RunStatus $to): ?Run {
        $row = $this->db->execute(
            'UPDATE runs SET status = ?, updated_at = now() WHERE id = ? AND status = ? RETURNING ' . self::COLUMNS,
            [$to->value, $runId, $from->value],
        )->fetchRow();
        return $row === null ? null : self::run($row);
    }

    public function childCount(int $parentRunId): int {
        $row = $this->db->execute('SELECT count(*)::int AS n FROM runs WHERE parent_run_id = ?', [$parentRunId])->fetchRow();
        $n = $row['n'] ?? 0;
        return is_int($n) ? $n : 0;
    }

    public function waitingApproval(): array {
        $runs = [];
        foreach ($this->db->query('SELECT ' . self::COLUMNS . " FROM runs WHERE status = 'waiting_approval' ORDER BY id") as $row) {
            $runs[] = self::run($row);
        }
        return $runs;
    }

    /** @param array<string, mixed> $row */
    private static function run(array $row): Run {
        return new Run(
            id: self::int($row, 'id'),
            conversationId: self::int($row, 'conversation_id'),
            memberId: self::int($row, 'member_id'),
            parentRunId: isset($row['parent_run_id']) ? self::int($row, 'parent_run_id') : null,
            model: self::string($row, 'model'),
            status: RunStatus::from(self::string($row, 'status')),
            stopReason: isset($row['stop_reason']) ? StopReason::from(self::string($row, 'stop_reason')) : null,
            limits: new RunLimits(self::int($row, 'max_turns'), self::int($row, 'token_budget'), self::int($row, 'run_timeout'), self::int($row, 'tool_timeout')),
            turns: self::int($row, 'turns'),
            tokensUsed: self::int($row, 'tokens_used'),
            tokensReserved: self::int($row, 'tokens_reserved'),
            activeMs: self::int($row, 'active_ms'),
            promptAnchor: self::int($row, 'prompt_anchor'),
            warned: ($row['warned'] ?? false) === true,
            outside: isset($row['outside']) ? self::string($row, 'outside') : null,
            fallbackModel: isset($row['fallback_model']) ? self::string($row, 'fallback_model') : null,
            loopHistory: self::strings($row['loop_history'] ?? '[]'),
            role: isset($row['role']) ? self::string($row, 'role') : null,
            reasoningEffort: isset($row['reasoning_effort']) ? self::string($row, 'reasoning_effort') : null,
            effortScope: isset($row['effort_scope']) ? self::string($row, 'effort_scope') : null,
            narrowedBy: self::members($row['narrowed_by'] ?? null),
            anchorMessages: isset($row['anchor_messages']) ? self::int($row, 'anchor_messages') : null,
            responseLimit: isset($row['response_limit']) ? max(1, self::int($row, 'response_limit')) : null,
            partRights: self::rights($row['part_rights'] ?? null),
        );
    }

    /** @return array{tools: list<string>, mode: string, memory: string}|null */
    private static function rights(mixed $json): ?array {
        /** @var mixed $rights */
        $rights = is_string($json) ? json_decode($json, true, 4) : $json;
        if (!is_array($rights) || !isset($rights['tools'], $rights['mode'], $rights['memory']) || !is_string($rights['mode']) || !is_string($rights['memory'])) {
            return null;
        }
        return ['tools' => self::strings($rights['tools']), 'mode' => $rights['mode'], 'memory' => $rights['memory']];
    }

    /**
     * A value that cannot be read narrows to the rights of somebody unknown instead of giving full rights.
     *
     * @return list<int>
     */
    private static function members(mixed $json): array {
        /** @var mixed $list */
        $list = is_string($json) ? json_decode($json, true, 4) : $json;
        if (!is_array($list)) {
            return [0];
        }
        $ids = [];
        /** @var mixed $id */
        foreach ($list as $id) {
            $ids[] = is_int($id) ? $id : 0;
        }
        return $ids;
    }

    /** @return list<string> */
    private static function strings(mixed $json): array {
        /** @var mixed $list */
        $list = is_string($json) ? json_decode($json, true, 4, JSON_THROW_ON_ERROR) : $json;
        if (!is_array($list)) {
            return [];
        }
        /** @var list<string> $strings */
        $strings = array_values(array_filter($list, is_string(...)));
        return $strings;
    }

    /** @param array<string, mixed> $row */
    private static function int(array $row, string $key): int {
        $value = $row[$key] ?? null;
        if (!is_int($value)) {
            throw new UnexpectedValueException(sprintf('Malformed runs row: %s', $key));
        }
        return $value;
    }

    /** @param array<string, mixed> $row */
    private static function string(array $row, string $key): string {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            throw new UnexpectedValueException(sprintf('Malformed runs row: %s', $key));
        }
        return $value;
    }
}
