<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Agent\BackgroundDelegation;
use OpenCCK\Domain\Agent\BackgroundPart;
use OpenCCK\Domain\Repository\DelegationRepository;
use Throwable;
use UnexpectedValueException;

/**
 * spec: brief/orchestration.md#часть-3--фоновое-делегирование
 */
final class PostgresDelegationRepository implements DelegationRepository {
    private const COLUMNS = 'id, conversation_id, run_id, member_id, call_id, reserved, status, report, delivered_at IS NOT NULL AS delivered, '
        . 'floor(extract(epoch FROM deadline_at - now()))::integer AS seconds_left, stop_requested';
    private const PART_COLUMNS = 'delegation_id, position, part::text AS part, share, run_id, retry_run_id, report::text AS report, review_run_id';

    public function __construct(private readonly PostgresLink $db) {}

    public function create(int $conversationId, int $runId, int $memberId, string $callId, int $reserved, array $parts, int $seconds): BackgroundDelegation {
        $transaction = $this->db->beginTransaction();
        try {
            $row = $transaction->execute(
                "INSERT INTO delegations (conversation_id, run_id, member_id, call_id, reserved, deadline_at) VALUES (?, ?, ?, ?, ?, now() + make_interval(secs => ?)) RETURNING " . self::COLUMNS,
                [$conversationId, $runId, $memberId, $callId, $reserved, $seconds],
            )->fetchRow();
            if ($row === null) {
                throw new UnexpectedValueException('Delegation was not created');
            }
            $delegation = self::delegation($row);
            foreach ($parts as $i => $part) {
                $transaction->execute(
                    'INSERT INTO delegation_parts (delegation_id, position, part, share) VALUES (?, ?, ?::jsonb, ?)',
                    [$delegation->id, $i + 1, json_encode($part['part'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $part['share']],
                );
            }
            $transaction->commit();
            return $delegation;
        } catch (Throwable $e) {
            if ($transaction->isActive()) {
                $transaction->rollback();
            }
            throw $e;
        }
    }

    public function find(int $id): ?BackgroundDelegation {
        $row = $this->db->execute('SELECT ' . self::COLUMNS . ' FROM delegations WHERE id = ?', [$id])->fetchRow();
        return $row === null ? null : self::delegation($row);
    }

    public function parts(int $delegationId): array {
        $parts = [];
        foreach ($this->db->execute('SELECT ' . self::PART_COLUMNS . ' FROM delegation_parts WHERE delegation_id = ? ORDER BY position', [$delegationId]) as $row) {
            $parts[] = self::part($row);
        }
        return $parts;
    }

    public function inContext(string $context, int $limit): array {
        $columns = 'd.id, d.conversation_id, d.run_id, d.member_id, d.call_id, d.reserved, d.status, d.report, d.delivered_at IS NOT NULL AS delivered, '
            . 'floor(extract(epoch FROM d.deadline_at - now()))::integer AS seconds_left, d.stop_requested';
        $result = $this->db->execute(
            'SELECT ' . $columns . ' FROM delegations d JOIN conversations c ON c.id = d.conversation_id
             WHERE COALESCE(c.context, \'member:\' || c.member_id) = ? AND (d.status = \'running\' OR d.created_at > now() - interval \'7 days\')
             ORDER BY d.id DESC LIMIT ?',
            [$context, max(1, min($limit, 100))],
        );
        $delegations = [];
        foreach ($result as $row) {
            $delegations[] = self::delegation($row);
        }
        return $delegations;
    }

    public function runningCount(int $memberId): int {
        $row = $this->db->execute("SELECT count(*) AS n FROM delegations WHERE member_id = ? AND status = 'running'", [$memberId])->fetchRow();
        return $row === null ? 0 : self::int($row, 'n');
    }

    public function running(?int $conversationId = null): array {
        $result = $conversationId === null
            ? $this->db->execute("SELECT " . self::COLUMNS . " FROM delegations WHERE status = 'running' ORDER BY id")
            : $this->db->execute("SELECT " . self::COLUMNS . " FROM delegations WHERE status = 'running' AND conversation_id = ? ORDER BY id", [$conversationId]);
        $delegations = [];
        foreach ($result as $row) {
            $delegations[] = self::delegation($row);
        }
        return $delegations;
    }

    public function undelivered(): array {
        $delegations = [];
        foreach ($this->db->execute("SELECT " . self::COLUMNS . " FROM delegations WHERE status = 'done' AND delivered_at IS NULL ORDER BY id") as $row) {
            $delegations[] = self::delegation($row);
        }
        return $delegations;
    }

    public function setPartRun(int $delegationId, int $position, int $attempt, int $runId): void {
        $column = match ($attempt) {
            1 => 'run_id',
            2 => 'retry_run_id',
            default => 'review_run_id',
        };
        $this->db->execute("UPDATE delegation_parts SET {$column} = ? WHERE delegation_id = ? AND position = ?", [$runId, $delegationId, $position]);
    }

    public function finishPart(int $delegationId, int $position, array $report): void {
        $this->db->execute(
            'UPDATE delegation_parts SET report = ?::jsonb WHERE delegation_id = ? AND position = ?',
            [json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $delegationId, $position],
        );
    }

    public function finish(int $id, string $status, ?string $report): bool {
        $row = $this->db->execute(
            "UPDATE delegations SET status = ?, report = ?, finished_at = now() WHERE id = ? AND status = 'running' RETURNING id",
            [$status, $report, $id],
        )->fetchRow();
        return $row !== null;
    }

    public function requestStop(int $id): void {
        $this->db->execute('UPDATE delegations SET stop_requested = true WHERE id = ?', [$id]);
    }

    public function markDelivered(int $id, int $runId): void {
        $this->db->execute('UPDATE delegations SET delivered_at = now(), delivered_run_id = ? WHERE id = ? AND delivered_at IS NULL', [$runId, $id]);
    }

    public function deliveredInto(int $runId): bool {
        return $this->db->execute('SELECT 1 AS found FROM delegations WHERE delivered_run_id = ? LIMIT 1', [$runId])->fetchRow() !== null;
    }

    public function ownsRun(int $runId): bool {
        $row = $this->db->execute('SELECT 1 AS found FROM delegation_parts WHERE run_id = ? OR retry_run_id = ? OR review_run_id = ? LIMIT 1', [$runId, $runId, $runId])->fetchRow();
        return $row !== null;
    }

    /** @param array<string, mixed> $row */
    private static function delegation(array $row): BackgroundDelegation {
        return new BackgroundDelegation(
            self::int($row, 'id'),
            self::int($row, 'conversation_id'),
            self::int($row, 'run_id'),
            self::int($row, 'member_id'),
            self::string($row, 'call_id'),
            self::int($row, 'reserved'),
            self::string($row, 'status'),
            isset($row['report']) ? self::string($row, 'report') : null,
            ($row['delivered'] ?? false) === true,
            self::int($row, 'seconds_left'),
            ($row['stop_requested'] ?? false) === true,
        );
    }

    /** @param array<string, mixed> $row */
    private static function part(array $row): BackgroundPart {
        return new BackgroundPart(
            self::int($row, 'delegation_id'),
            self::int($row, 'position'),
            self::json(self::string($row, 'part')) ?? [],
            self::int($row, 'share'),
            isset($row['run_id']) ? self::int($row, 'run_id') : null,
            isset($row['retry_run_id']) ? self::int($row, 'retry_run_id') : null,
            isset($row['report']) ? self::json(self::string($row, 'report')) : null,
            isset($row['review_run_id']) ? self::int($row, 'review_run_id') : null,
        );
    }

    /** @return array<string, mixed>|null */
    private static function json(string $json): ?array {
        /** @var mixed $decoded */
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            return null;
        }
        return array_combine(array_map('strval', array_keys($decoded)), array_values($decoded));
    }

    /** @param array<string, mixed> $row */
    private static function int(array $row, string $key): int {
        $value = $row[$key] ?? null;
        if (!is_int($value)) {
            throw new UnexpectedValueException(sprintf('Malformed delegations row: %s', $key));
        }
        return $value;
    }

    /** @param array<string, mixed> $row */
    private static function string(array $row, string $key): string {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            throw new UnexpectedValueException(sprintf('Malformed delegations row: %s', $key));
        }
        return $value;
    }
}
