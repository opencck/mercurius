<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use DateTimeImmutable;
use OpenCCK\Domain\Agent\BackgroundCommand;
use OpenCCK\Domain\Repository\BackgroundCommandRepository;
use UnexpectedValueException;

/** spec: brief/agent-loop.md#фоновые-команды */
final class PostgresBackgroundCommandRepository implements BackgroundCommandRepository {
    private const COLUMNS = 'id, context, holder, member_id, conversation_id, run_id, call_id, key, command_hash, wakes, depth, state, reason, exit_code, life_seconds,
        extract(epoch FROM started_at)::bigint AS started, extract(epoch FROM ended_at)::bigint AS ended, result_path, delivered_at IS NOT NULL AS delivered, machine_id';

    public function __construct(private readonly PostgresLink $db) {}

    public function add(string $context, int $holder, int $memberId, int $conversationId, int $runId, string $callId, string $key, string $commandHash, bool $wakes, int $depth, int $lifeSeconds, int $startedAgo, ?int $machineId = null): BackgroundCommand {
        $this->db->execute(
            'INSERT INTO background_commands (context, holder, member_id, conversation_id, run_id, call_id, key, command_hash, wakes, depth, life_seconds, machine_id, started_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, now() - make_interval(secs => ?)) ON CONFLICT (key) DO NOTHING',
            [$context, $holder, $memberId, $conversationId, $runId, $callId, $key, $commandHash, $wakes, $depth, $lifeSeconds, $machineId, $startedAgo],
        );
        return $this->byKey($key) ?? throw new UnexpectedValueException('A background command was not saved');
    }

    public function find(int $id): ?BackgroundCommand {
        return $this->all('WHERE id = ?', [$id])[0] ?? null;
    }

    public function byKey(string $key): ?BackgroundCommand {
        return $this->all('WHERE key = ?', [$key])[0] ?? null;
    }

    public function running(): array {
        return $this->all("WHERE state = 'running' ORDER BY id", []);
    }

    public function of(string $context, int $limit): array {
        return $this->all("WHERE context = ? ORDER BY state = 'running' DESC, id DESC LIMIT ?", [$context, $limit]);
    }

    public function end(int $id, string $state, string $reason, ?int $exitCode, ?string $resultPath): bool {
        return $this->db->execute(
            "UPDATE background_commands SET state = ?, reason = ?, exit_code = ?, result_path = ?, ended_at = now() WHERE id = ? AND state = 'running' RETURNING id",
            [$state, $reason, $exitCode, $resultPath, $id],
        )->fetchRow() !== null;
    }

    public function undelivered(): array {
        return $this->all("WHERE delivered_at IS NULL AND state <> 'running' ORDER BY id", []);
    }

    public function delivered(int $id, ?int $runId): void {
        $this->db->execute('UPDATE background_commands SET delivered_at = now(), delivered_run_id = ? WHERE id = ? AND delivered_at IS NULL', [$runId, $id]);
    }

    public function depthOf(int $runId): int {
        $depth = $this->db->execute('SELECT max(depth) + 1 AS n FROM background_commands WHERE delivered_run_id = ?', [$runId])->fetchRow()['n'] ?? null;
        return is_int($depth) ? $depth : 0;
    }

    public function prune(int $days): void {
        $this->db->execute("DELETE FROM background_commands WHERE state <> 'running' AND ended_at < now() - make_interval(days => ?)", [$days]);
    }

    /**
     * @param literal-string $where
     * @param list<int|string> $values
     * @return list<BackgroundCommand>
     */
    private function all(string $where, array $values): array {
        $found = [];
        foreach ($this->db->execute('SELECT ' . self::COLUMNS . ' FROM background_commands ' . $where, $values) as $row) {
            $int = static fn(string $k): int => isset($row[$k]) && is_int($row[$k]) ? $row[$k] : throw new UnexpectedValueException('Malformed background command: ' . $k);
            $str = static fn(string $k): string => isset($row[$k]) && is_string($row[$k]) ? $row[$k] : throw new UnexpectedValueException('Malformed background command: ' . $k);
            $found[] = new BackgroundCommand(
                $int('id'),
                $str('context'),
                $int('holder'),
                $int('member_id'),
                $int('conversation_id'),
                isset($row['run_id']) ? $int('run_id') : null,
                $str('call_id'),
                $str('key'),
                $str('command_hash'),
                ($row['wakes'] ?? false) === true,
                $int('depth'),
                $str('state'),
                $str('reason'),
                isset($row['exit_code']) ? $int('exit_code') : null,
                $int('life_seconds'),
                new DateTimeImmutable(sprintf('@%d', $int('started'))),
                isset($row['ended']) ? new DateTimeImmutable(sprintf('@%d', $int('ended'))) : null,
                isset($row['result_path']) ? $str('result_path') : null,
                ($row['delivered'] ?? false) === true,
                isset($row['machine_id']) ? $int('machine_id') : null,
            );
        }
        return $found;
    }
}
