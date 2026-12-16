<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Agent\RunStep;
use OpenCCK\Domain\Repository\RunStepRepository;
use UnexpectedValueException;

/**
 * spec: brief/client-app.md#подробности-шага
 */
final class PostgresRunStepRepository implements RunStepRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function add(int $runId, string $callId, string $chatId, string $streamId, bool $failed, array $info, ?string $scope, ?array $detail): ?int {
        $row = $this->db->execute(
            'INSERT INTO run_steps (run_id, call_id, chat_id, stream_id, failed, info, scope, detail)'
            . ' SELECT ?::bigint, ?::text, ?::text, ?::text, ?::boolean, ?::jsonb, ?::text, ?::jsonb'
            . ' WHERE (SELECT count(*) FROM run_steps WHERE run_id = ?::bigint AND message_id IS NULL) < ?::int RETURNING id',
            [$runId, $callId, $chatId, $streamId, $failed, self::json($info), $scope, $detail === null ? null : self::json($detail), $runId, self::OF_RUN_MAX],
        )->fetchRow();
        /** @var mixed $id */
        $id = $row['id'] ?? null;
        return is_int($id) ? $id : null;
    }

    public function answered(string $chatId, string $streamId, string $messageId): void {
        // a run that waited for a card went on in another stream: all its steps lead to this answer
        $this->db->execute(
            'UPDATE run_steps SET message_id = ? WHERE message_id IS NULL AND chat_id = ? AND run_id IN (SELECT run_id FROM run_steps WHERE chat_id = ? AND stream_id = ? AND message_id IS NULL)',
            [$messageId, $chatId, $chatId, $streamId],
        );
    }

    public function find(string $chatId, int $id): ?RunStep {
        $row = $this->db->execute(
            'SELECT id, run_id, chat_id, message_id, failed, info::text AS info, scope, detail::text AS detail FROM run_steps WHERE chat_id = ? AND id = ?',
            [$chatId, $id],
        )->fetchRow();
        return $row === null ? null : self::step($row);
    }

    public function ofMessages(string $chatId, array $messageIds): array {
        if ($messageIds === []) {
            return [];
        }
        $out = [];
        $rows = $this->db->execute(
            'SELECT id, run_id, chat_id, message_id, failed, info::text AS info, scope, NULL AS detail, detail IS NOT NULL AS kept FROM run_steps'
            . ' WHERE chat_id = ? AND message_id IN (' . implode(', ', array_fill(0, count($messageIds), '?')) . ') ORDER BY id',
            [$chatId, ...$messageIds],
        );
        foreach ($rows as $row) {
            $step = self::step($row);
            // the number is asked by only while there is something behind it
            $info = ['detail' => ($row['kept'] ?? false) === true ? $step->id : null] + $step->info;
            $out[(string) $step->messageId][] = new RunStep($step->id, $step->runId, $step->chatId, $step->failed, $info, $step->scope, null, $step->messageId);
        }
        return $out;
    }

    public function ofRun(int $runId): array {
        $out = [];
        $rows = $this->db->execute(
            'SELECT id, run_id, chat_id, message_id, failed, info::text AS info, scope, NULL AS detail, detail IS NOT NULL AS kept FROM run_steps WHERE run_id = ? ORDER BY id LIMIT ?',
            [$runId, self::OF_RUN_MAX],
        );
        foreach ($rows as $row) {
            $step = self::step($row);
            $out[] = new RunStep($step->id, $step->runId, $step->chatId, $step->failed, ['detail' => ($row['kept'] ?? false) === true ? $step->id : null] + $step->info, $step->scope, null, $step->messageId);
        }
        return $out;
    }

    public function findOfRun(int $runId, int $id): ?RunStep {
        $row = $this->db->execute(
            'SELECT id, run_id, chat_id, message_id, failed, info::text AS info, scope, detail::text AS detail FROM run_steps WHERE run_id = ? AND id = ?',
            [$runId, $id],
        )->fetchRow();
        return $row === null ? null : self::step($row);
    }

    public function changedOfRun(int $runId, int $limit): array {
        $out = [];
        $rows = $this->db->execute(
            'SELECT id, run_id, chat_id, message_id, failed, info::text AS info, scope, detail::text AS detail FROM run_steps'
            . " WHERE run_id = ? AND detail IS NOT NULL AND detail->'files' <> '[]'::jsonb ORDER BY id LIMIT ?",
            [$runId, $limit],
        );
        foreach ($rows as $row) {
            $out[] = self::step($row);
        }
        return $out;
    }

    public function lastChanged(string $chatId): ?int {
        $row = $this->db->execute(
            "SELECT run_id FROM run_steps WHERE chat_id = ? AND detail IS NOT NULL AND detail->'files' <> '[]'::jsonb ORDER BY id DESC LIMIT 1",
            [$chatId],
        )->fetchRow();
        /** @var mixed $run */
        $run = $row['run_id'] ?? null;
        return is_int($run) ? $run : null;
    }

    public function forget(string $chatId): void {
        $this->db->execute('DELETE FROM run_steps WHERE chat_id = ?', [$chatId]);
    }

    public function forgetMessage(string $chatId, string $messageId): void {
        $this->db->execute('DELETE FROM run_steps WHERE chat_id = ? AND message_id = ?', [$chatId, $messageId]);
    }

    public function prune(int $days): int {
        return $this->db->execute("UPDATE run_steps SET detail = NULL WHERE detail IS NOT NULL AND created_at < now() - make_interval(days => ?::int)", [$days])->getRowCount() ?? 0;
    }

    /** @param array<string, mixed> $value */
    private static function json(array $value): string {
        // a zero byte is legal JSON and no value of jsonb: the step would be lost for it
        array_walk_recursive($value, static function (mixed &$v): void {
            if (is_string($v)) {
                $v = str_replace("\0", '', $v);
            }
        });
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** @param array<string, mixed> $row */
    private static function step(array $row): RunStep {
        ['id' => $id, 'run_id' => $run, 'chat_id' => $chat, 'message_id' => $message, 'failed' => $failed, 'info' => $info, 'scope' => $scope, 'detail' => $detail] = $row;
        if (!is_int($id) || !is_int($run) || !is_string($chat) || !is_bool($failed) || !is_string($info) || ($message !== null && !is_string($message))
            || ($scope !== null && !is_string($scope)) || ($detail !== null && !is_string($detail))) {
            throw new UnexpectedValueException('Broken run_steps row');
        }
        return new RunStep($id, $run, $chat, $failed, self::map($info), $scope, $detail === null ? null : self::map($detail), $message);
    }

    /** @return array<string, mixed> */
    private static function map(string $json): array {
        /** @var mixed $value */
        $value = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($value)) {
            throw new UnexpectedValueException('Broken run_steps json');
        }
        /** @var array<string, mixed> $value */
        return $value;
    }
}
