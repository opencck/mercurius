<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use Mercurius\Messenger\StepInfo;
use OpenCCK\Domain\Agent\RunStep;
use OpenCCK\Domain\Messenger\AppChat;
use OpenCCK\Domain\Repository\RunStepRepository;
use UnexpectedValueException;

/**
 * spec: brief/client-app.md#подробности-шага
 */
final class PostgresRunStepRepository implements RunStepRepository {
    /** a page holds a hundred messages: more steps than this between them are not sent anyway */
    private const BETWEEN_MAX = 5000;
    private const HEAD = 'id, run_id, call_id, chat_id, pos, failed, info::text AS info, scope';
    /** the runs of subagents; the conversation of each is named by the call that gave the work (SubagentRunner::attempts) */
    private const GIVEN = 'FROM runs r JOIN conversations c ON c.id = r.conversation_id';
    private const GIVEN_BY = "starts_with(c.chat_id, 'run' || r.parent_run_id || '-' || ?::text || '-')";
    private const LINE = self::HEAD . ', NULL AS detail, detail IS NOT NULL AS kept';
    private const WHOLE = self::HEAD . ', detail::text AS detail';

    public function __construct(private readonly PostgresLink $db) {}

    public function add(int $runId, string $callId, string $chatId, string $streamId, bool $failed, array $info, ?string $scope, ?array $detail, bool $inFeed = true): ?int {
        $row = $this->db->execute(
            'INSERT INTO run_steps (run_id, call_id, chat_id, stream_id, failed, info, scope, detail, pos)'
            . " SELECT ?::bigint, ?::text, ?::text, ?::text, ?::boolean, ?::jsonb, ?::text, ?::jsonb, CASE WHEN ?::boolean THEN nextval('app_messages_id_seq') END"
            . " WHERE (SELECT count(*) FROM run_steps WHERE run_id = ?::bigint AND (COALESCE(info->>'kind', '') IN ('thought', 'report')) = ?::boolean) < ?::int"
            // a run may outlive the chat it was asked in: what goes on after the chat is deleted is not kept
            . ' AND (?::bigint IS NULL OR EXISTS (SELECT 1 FROM app_chats WHERE id = ?::bigint)) RETURNING id',
            [
                $runId, $callId, $chatId, $streamId, $failed, self::json($info), $scope, $detail === null ? null : self::json($detail), $inFeed,
                $runId, in_array($info['kind'] ?? null, [StepInfo::THOUGHT, StepInfo::REPORT], true), self::OF_RUN_MAX, AppChat::idOf($chatId), AppChat::idOf($chatId),
            ],
        )->fetchRow();
        /** @var mixed $id */
        $id = $row['id'] ?? null;
        return is_int($id) ? $id : null;
    }

    public function find(string $chatId, int $id): ?RunStep {
        $row = $this->db->execute(
            'SELECT ' . self::WHOLE . ' FROM run_steps WHERE chat_id = ? AND id = ?',
            [$chatId, $id],
        )->fetchRow();
        return $row === null ? null : self::step($row);
    }

    public function between(string $chatId, int $after, ?int $before): array {
        $rows = $this->db->execute(
            'SELECT ' . self::LINE . ' FROM run_steps WHERE chat_id = ? AND pos >= ?' . ($before === null ? '' : ' AND pos < ?') . ' ORDER BY pos DESC, id DESC LIMIT ' . self::BETWEEN_MAX,
            $before === null ? [$chatId, $after] : [$chatId, $after, $before],
        );
        return array_reverse(self::lines($rows));
    }

    public function ofRun(int $runId): array {
        return self::lines($this->db->execute('SELECT ' . self::LINE . ' FROM run_steps WHERE run_id = ? ORDER BY id LIMIT ?', [$runId, 2 * self::OF_RUN_MAX]));
    }

    public function givenInContext(string $context, int $limit): array {
        return self::lines($this->db->execute(
            'SELECT ' . self::LINE . ' FROM run_steps WHERE id IN (SELECT s.id FROM run_steps s JOIN runs r ON r.id = s.run_id JOIN conversations c ON c.id = r.conversation_id'
            . " WHERE s.info->>'kind' = 'delegate' AND s.created_at > now() - interval '7 days' AND jsonb_array_length(COALESCE(s.info->'parts', '[]'::jsonb)) > 0"
            . " AND COALESCE(c.context, 'member:' || c.member_id) = ? AND NOT EXISTS (SELECT 1 FROM delegations d WHERE d.run_id = s.run_id AND d.call_id = s.call_id)"
            . ' ORDER BY s.id DESC LIMIT ?) ORDER BY id DESC',
            [$context, max(1, min($limit, 100))],
        ));
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     * @return list<RunStep>
     */
    private static function lines(iterable $rows): array {
        $out = [];
        foreach ($rows as $row) {
            $step = self::step($row);
            // the number is asked by only while there is something behind it
            $info = ['detail' => ($row['kept'] ?? false) === true ? $step->id : null] + $step->info;
            $out[] = new RunStep($step->id, $step->runId, $step->chatId, $step->failed, $info, $step->scope, null, $step->callId, $step->pos);
        }
        return $out;
    }

    public function findOfRun(int $runId, int $id): ?RunStep {
        $row = $this->db->execute(
            'SELECT ' . self::WHOLE . ' FROM run_steps WHERE run_id = ? AND id = ?',
            [$runId, $id],
        )->fetchRow();
        return $row === null ? null : self::step($row);
    }

    public function changedOfRun(int $runId, int $limit): array {
        $out = [];
        $rows = $this->db->execute(
            'SELECT ' . self::WHOLE . ' FROM run_steps'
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
            "SELECT run_id FROM run_steps WHERE chat_id = ? AND pos IS NOT NULL AND detail IS NOT NULL AND detail->'files' <> '[]'::jsonb ORDER BY id DESC LIMIT 1",
            [$chatId],
        )->fetchRow();
        /** @var mixed $run */
        $run = $row['run_id'] ?? null;
        return is_int($run) ? $run : null;
    }

    public function forget(string $chatId): void {
        $this->db->execute('DELETE FROM run_steps WHERE chat_id = ?', [$chatId]);
    }

    public function setParts(int $runId, string $callId, array $parts): bool {
        return ($this->db->execute("UPDATE run_steps SET info = info || jsonb_build_object('parts', ?::jsonb) WHERE run_id = ? AND call_id = ?", [self::json($parts), $runId, $callId])->getRowCount() ?? 0) > 0;
    }

    public function forgetParts(int $runId, string $callId): void {
        $this->db->execute('DELETE FROM run_steps WHERE pos IS NULL AND run_id IN (SELECT r.id ' . self::GIVEN . ' WHERE r.parent_run_id = ? AND ' . self::GIVEN_BY . ')', [$runId, $callId]);
    }

    public function forgetBetween(string $chatId, int $after, int $before): void {
        $this->db->execute(
            'DELETE FROM run_steps WHERE chat_id = ? AND pos IS NULL AND run_id IN (SELECT r.id ' . self::GIVEN . ' JOIN run_steps s ON s.run_id = r.parent_run_id AND ' . str_replace('?::text', 's.call_id', self::GIVEN_BY)
            . " WHERE s.chat_id = ? AND s.pos >= ? AND s.pos < ? AND s.info->>'kind' = 'delegate')",
            [$chatId, $chatId, $after, $before],
        );
        $this->db->execute('DELETE FROM run_steps WHERE chat_id = ? AND pos >= ? AND pos < ?', [$chatId, $after, $before]);
    }

    public function prune(int $days): int {
        return $this->db->execute("UPDATE run_steps SET detail = NULL WHERE detail IS NOT NULL AND created_at < now() - make_interval(days => ?::int)", [$days])->getRowCount() ?? 0;
    }

    /** @param array<array-key, mixed> $value */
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
        ['id' => $id, 'run_id' => $run, 'chat_id' => $chat, 'call_id' => $call, 'pos' => $pos, 'failed' => $failed, 'info' => $info, 'scope' => $scope, 'detail' => $detail] = $row;
        if (!is_int($id) || !is_int($run) || !is_string($chat) || !is_bool($failed) || !is_string($info) || !is_string($call) || ($pos !== null && !is_int($pos))
            || ($scope !== null && !is_string($scope)) || ($detail !== null && !is_string($detail))) {
            throw new UnexpectedValueException('Broken run_steps row');
        }
        return new RunStep($id, $run, $chat, $failed, self::map($info), $scope, $detail === null ? null : self::map($detail), $call, $pos);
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
