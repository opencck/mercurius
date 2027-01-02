<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use Mercurius\Llm\Message;
use Mercurius\Llm\ToolCall;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MessageView;
use OpenCCK\Domain\Agent\SteeringNote;
use OpenCCK\Domain\Agent\StoredToolCall;
use OpenCCK\Domain\Agent\TranscriptEntry;
use OpenCCK\Domain\Agent\ToolCallStatus;
use OpenCCK\Domain\Repository\TranscriptRepository;
use Throwable;
use UnexpectedValueException;

/**
 * spec: brief/agent-loop.md#запуск-и-цикл — the answer with its calls is saved in one transaction before any tool runs
 * ref: references/hermes-agent/agent/turn_tool_round.py@e96221fa:L130-L153 — persist the assistant message before side effects
 */
final class PostgresTranscriptRepository implements TranscriptRepository {
    private const PREVIEW_CHARS = 1500;

    public function __construct(private readonly PostgresLink $db) {}

    public function appendUser(int $conversationId, ?int $runId, string $content, ?string $externalId = null, ?MessageView $view = null, ?string $words = null): int {
        $row = $this->db->execute(
            "INSERT INTO messages (conversation_id, run_id, role, content, external_message_id, view, words) VALUES (?, ?, 'user', ?, ?, ?::jsonb, ?) RETURNING id",
            [$conversationId, $runId, $content, $externalId, $view?->toJson(), $words],
        )->fetchRow();
        $id = $row['id'] ?? null;
        return is_int($id) ? $id : throw new UnexpectedValueException('The message was not stored');
    }

    /** Bytes of the reasoning of one turn kept for the provider that wants it back. */
    private const MAX_REASONING_BYTES = 64 * 1024;

    /**
     * The reasoning kept with a turn: at most 64 KB, cut on a character; a cut one is still a reasoning, and Kimi only
     * needs it present.
     *
     * spec: brief/models.md#мышление-и-рассуждение-kimi
     */
    public static function reasoning(string $reasoning): string {
        return strlen($reasoning) > self::MAX_REASONING_BYTES ? mb_strcut($reasoning, 0, self::MAX_REASONING_BYTES, 'UTF-8') : $reasoning;
    }

    public function appendAssistant(int $conversationId, int $runId, string $text, array $calls, string $reasoning = ''): void {
        $toolCalls = $calls === [] ? null : json_encode(
            // spec: packages/llm/BRIEF.md#gemini-и-vertex — the signature of a call is kept with the history and goes back with it
            array_map(static fn(StoredToolCall $c): array => ['id' => $c->callId, 'name' => $c->name, 'arguments' => $c->argumentsJson] + ($c->signature === null ? [] : ['signature' => $c->signature]), $calls),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
        );
        $transaction = $this->db->beginTransaction();
        try {
            $transaction->execute(
                "INSERT INTO messages (conversation_id, run_id, role, content, tool_calls, reasoning) VALUES (?, ?, 'assistant', ?, ?::jsonb, ?)",
                // spec: brief/models.md#мышление-и-рассуждение-kimi — only a turn with tool calls needs its reasoning back
                [$conversationId, $runId, $text, $toolCalls, $calls === [] || $reasoning === '' ? null : self::reasoning($reasoning)],
            );
            foreach ($calls as $call) {
                $transaction->execute(
                    'INSERT INTO tool_calls (run_id, call_id, position, name, arguments, danger, status) VALUES (?, ?, ?, ?, ?::jsonb, ?, ?)',
                    [
                        $runId,
                        $call->callId,
                        $call->position,
                        $call->name,
                        $call->args === null ? null : json_encode((object) $call->args, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        $call->danger->value,
                        $call->status->value,
                    ],
                );
            }
            $transaction->commit();
        } catch (Throwable $e) {
            if ($transaction->isActive()) {
                $transaction->rollback();
            }
            throw $e;
        }
    }

    public function startCall(int $runId, string $callId): void {
        $this->db->execute(
            "UPDATE tool_calls SET status = 'running', started_at = now() WHERE run_id = ? AND call_id = ?",
            [$runId, $callId],
        );
    }

    public function setCallStatus(int $runId, string $callId, ToolCallStatus $status): void {
        $this->db->execute('UPDATE tool_calls SET status = ? WHERE run_id = ? AND call_id = ?', [$status->value, $runId, $callId]);
    }

    public function appendToolResult(int $conversationId, int $runId, string $callId, ToolCallStatus $status, string $content, bool $refused = false, ?int $durationMs = null, ?string $resultPath = null, ?string $preview = null): void {
        $transaction = $this->db->beginTransaction();
        try {
            $transaction->execute(
                "INSERT INTO messages (conversation_id, run_id, role, content, tool_call_id) VALUES (?, ?, 'tool', ?, ?)",
                [$conversationId, $runId, $content, $callId],
            );
            $transaction->execute(
                'UPDATE tool_calls SET status = ?, result_preview = ?, finished_at = now(), refused = ?, duration_ms = ?, result_path = ? WHERE run_id = ? AND call_id = ?',
                [$status->value, mb_substr($preview ?? $content, 0, self::PREVIEW_CHARS), $refused, $durationMs, $resultPath, $runId, $callId],
            );
            $transaction->commit();
        } catch (Throwable $e) {
            if ($transaction->isActive()) {
                $transaction->rollback();
            }
            throw $e;
        }
    }

    public function spokenBy(int $memberId, int $since, int $limit): array {
        $lines = [];
        foreach ($this->db->execute(
            "SELECT COALESCE(m.words, m.content) AS content, extract(epoch FROM m.created_at)::bigint AS at FROM messages m
             JOIN conversations c ON c.id = m.conversation_id
             WHERE c.member_id = ? AND c.private_chat IS NOT FALSE AND m.role = 'user' AND m.external_message_id IS NOT NULL
               AND m.created_at >= to_timestamp(?)
             ORDER BY m.id DESC LIMIT ?",
            [$memberId, $since, $limit],
        ) as $row) {
            $content = $row['content'] ?? null;
            $at = $row['at'] ?? null;
            $lines[] = [is_string($content) ? $content : '', is_int($at) ? $at : 0];
        }
        return $lines;
    }

    public function runMessages(int $runId): array {
        $messages = [];
        foreach ($this->db->execute(
            'SELECT role, COALESCE(compact_content, content) AS content, tool_calls::text AS tool_calls, tool_call_id, reasoning FROM messages WHERE run_id = ? ORDER BY id',
            [$runId],
        ) as $row) {
            $messages[] = self::message($row);
        }
        return $messages;
    }

    public function history(int $conversationId, int $beforeRunId, int $limit): array {
        $result = $this->db->execute(
            "SELECT role, content, NULL AS tool_calls, NULL AS tool_call_id FROM (
                SELECT id, role, COALESCE(compact_content, content) AS content FROM messages
                WHERE conversation_id = ? AND (run_id IS NULL OR run_id < ?)
                  AND (role = 'user' OR (role = 'assistant' AND tool_calls IS NULL AND content <> ''))
                ORDER BY id DESC LIMIT ?
             ) last ORDER BY id",
            [$conversationId, $beforeRunId, $limit],
        );
        $messages = [];
        foreach ($result as $row) {
            $messages[] = self::message($row);
        }
        return $messages;
    }

    public function runEntries(int $runId, int $afterId = 0): array {
        $entries = [];
        foreach ($this->db->execute(
            "SELECT m.id, m.role, COALESCE(m.compact_content, m.content) AS content, m.compact_content IS NOT NULL AS compacted,
                    m.tool_calls::text AS tool_calls, m.tool_call_id, c.name AS tool_name, c.result_path
             FROM messages m LEFT JOIN tool_calls c ON m.role = 'tool' AND c.run_id = m.run_id AND c.call_id = m.tool_call_id
             WHERE m.run_id = ? AND m.id > ? ORDER BY m.id",
            [$runId, $afterId],
        ) as $row) {
            $entries[] = new TranscriptEntry(self::id($row), self::message($row), self::nullableString($row, 'tool_name'), ($row['compacted'] ?? false) === true, self::nullableString($row, 'result_path'));
        }
        return $entries;
    }

    public function historyEntries(int $conversationId, int $beforeRunId, int $limit, int $afterId = 0): array {
        $entries = [];
        foreach ($this->db->execute(
            "SELECT id, role, content, compacted, NULL AS tool_calls, NULL AS tool_call_id FROM (
                SELECT id, role, COALESCE(compact_content, content) AS content, compact_content IS NOT NULL AS compacted FROM messages
                WHERE conversation_id = ? AND (run_id IS NULL OR run_id < ?) AND id > ?
                  AND (role = 'user' OR (role = 'assistant' AND tool_calls IS NULL AND content <> ''))
                ORDER BY id DESC LIMIT ?
             ) last ORDER BY id",
            [$conversationId, $beforeRunId, $afterId, $limit],
        ) as $row) {
            $entries[] = new TranscriptEntry(self::id($row), self::message($row), compacted: ($row['compacted'] ?? false) === true);
        }
        return $entries;
    }

    public function contextOrigins(int $conversationId, int $afterId): \OpenCCK\Domain\Agent\ContextOrigins {
        $members = [];
        $marks = [];
        foreach ($this->db->execute(
            "SELECT DISTINCT r.member_id, r.narrowed_by::text AS narrowed, r.outside, (m.view -> 'authors')::text AS authors
             FROM messages m JOIN runs r ON r.id = m.run_id
             WHERE m.conversation_id = ? AND m.id > ? AND r.parent_run_id IS NULL",
            [$conversationId, $afterId],
        ) as $row) {
            $member = $row['member_id'] ?? null;
            $members[] = is_int($member) ? $member : 0;
            foreach (['narrowed', 'authors'] as $column) {
                /** @var mixed $ids */
                $ids = json_decode(self::nullableString($row, $column) ?? '[]', true);
                /** @var mixed $id */
                foreach (is_array($ids) ? $ids : [] as $id) {
                    if (is_int($id)) {
                        $members[] = $id;
                    }
                }
            }
            $marks[] = self::nullableString($row, 'outside') ?? '';
        }
        return \OpenCCK\Domain\Agent\ContextOrigins::of($members, $marks);
    }

    public function compactContent(int $messageId, string $content): void {
        $this->db->execute('UPDATE messages SET compact_content = ? WHERE id = ?', [$content, $messageId]);
    }

    public function originals(array $ids): array {
        $texts = [];
        foreach ($this->db->execute(
            'SELECT id, content FROM messages WHERE id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
            $ids,
        ) as $row) {
            $texts[self::id($row)] = self::nullableString($row, 'content') ?? '';
        }
        return $texts;
    }

    public function redactCalls(string $text, string $replacement): int {
        if ($text === '') {
            return 0;
        }
        // the arguments are JSON: the text is replaced as JSON writes it
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $from = substr(json_encode($text, $flags), 1, -1);
        $to = substr(json_encode($replacement, $flags), 1, -1);
        // in messages the arguments of a call are a JSON string inside JSON: written escaped once more
        $from2 = substr(json_encode($from, $flags), 1, -1);
        $to2 = substr(json_encode($to, $flags), 1, -1);
        $changed = 0;
        foreach ($this->db->execute(
            'UPDATE messages SET tool_calls = replace(replace(tool_calls::text, ?, ?), ?, ?)::jsonb
             WHERE tool_calls IS NOT NULL AND (strpos(tool_calls::text, ?) > 0 OR strpos(tool_calls::text, ?) > 0) RETURNING id',
            [$from2, $to2, $from, $to, $from2, $from],
        ) as $row) {
            $changed++;
        }
        foreach ($this->db->execute(
            'UPDATE tool_calls SET arguments = replace(arguments::text, ?, ?)::jsonb WHERE strpos(arguments::text, ?) > 0 RETURNING call_id',
            [$from, $to, $from],
        ) as $row) {
            $changed++;
        }
        return $changed;
    }

    public function redactPreviews(string $text, string $replacement): int {
        if ($text === '') {
            return 0;
        }
        $changed = 0;
        foreach ($this->db->execute(
            'UPDATE tool_calls SET result_preview = replace(result_preview, ?, ?) WHERE strpos(result_preview, ?) > 0 RETURNING call_id',
            [$text, $replacement, $text],
        ) as $_) {
            $changed++;
        }
        return $changed;
    }

    public function redact(string $text, string $replacement): int {
        if ($text === '') {
            return 0;
        }
        $changed = 0;
        foreach ($this->db->execute(
            'UPDATE messages SET content = replace(content, ?, ?), compact_content = replace(compact_content, ?, ?), words = replace(words, ?, ?)
             WHERE strpos(content, ?) > 0 OR strpos(compact_content, ?) > 0 OR strpos(words, ?) > 0 RETURNING id',
            [$text, $replacement, $text, $replacement, $text, $replacement, $text, $text, $text],
        ) as $row) {
            $changed++;
        }
        $this->db->execute(
            'UPDATE steering_notes SET content = replace(content, ?, ?), own_text = replace(own_text, ?, ?), words = replace(words, ?, ?)
             WHERE strpos(content, ?) > 0 OR strpos(own_text, ?) > 0 OR strpos(words, ?) > 0',
            [$text, $replacement, $text, $replacement, $text, $replacement, $text, $text, $text],
        );
        return $changed;
    }

    public function userMessagesOfRun(int $runId, int $uptoId): array {
        $texts = [];
        foreach ($this->db->execute("SELECT content FROM messages WHERE run_id = ? AND role = 'user' AND id <= ? ORDER BY id", [$runId, $uptoId]) as $row) {
            $texts[] = self::string($row, 'content');
        }
        return $texts;
    }

    public function userMessages(int $conversationId, int $afterId, int $uptoId): array {
        $lines = [];
        foreach ($this->db->execute(
            "SELECT content, words, view ->> 'kind' AS kind FROM messages WHERE conversation_id = ? AND role = 'user' AND id > ? AND id <= ? ORDER BY id",
            [$conversationId, $afterId, $uptoId],
        ) as $row) {
            $lines[] = new \OpenCCK\Domain\Agent\UserLine(self::string($row, 'content'), self::nullableString($row, 'words'), self::nullableString($row, 'kind'));
        }
        return $lines;
    }

    /** @param array<string, mixed> $row */
    private static function id(array $row): int {
        $id = $row['id'] ?? null;
        if (!is_int($id)) {
            throw new UnexpectedValueException('Malformed messages row: id');
        }
        return $id;
    }

    public function pendingCalls(int $runId): array {
        return $this->storedCalls($runId, "AND t.status IN ('pending', 'running', 'awaiting_approval') ORDER BY t.position");
    }

    public function calls(int $runId): array {
        return $this->storedCalls($runId, 'ORDER BY t.started_at NULLS LAST, t.position');
    }

    public function callsOfTree(int $runId): array {
        return $this->storedCalls($runId, 'OR t.run_id IN (WITH RECURSIVE tree AS (SELECT id FROM runs WHERE parent_run_id = ? UNION SELECT r.id FROM runs r JOIN tree ON r.parent_run_id = tree.id) SELECT id FROM tree) ORDER BY t.started_at NULLS LAST, t.position', [$runId]);
    }

    /**
     * @param literal-string $which
     * @param list<int> $more values for it
     * @return list<StoredToolCall>
     */
    private function storedCalls(int $runId, string $which, array $more = []): array {
        $calls = [];
        foreach ($this->db->execute(
            // spec: brief/skills-mcp.md#mcp-ресурсы-и-поиск-инструментов — the row of a call through tool_call keeps the
            //       arguments of its tool; the call as the model made it, with the name of the tool, is in the history
            "SELECT t.call_id, t.position, t.name, t.arguments::text AS arguments, t.danger, t.status, t.started_at IS NOT NULL AS started, extract(epoch FROM t.started_at)::bigint AS started_at,
                    (SELECT c->>'arguments' FROM messages m, jsonb_array_elements(m.tool_calls) c
                      WHERE m.run_id = t.run_id AND m.role = 'assistant' AND c->>'id' = t.call_id LIMIT 1) AS wire
               FROM tool_calls t
              WHERE t.run_id = ? $which",
            [$runId, ...$more],
        ) as $row) {
            $arguments = self::nullableString($row, 'arguments');
            $wire = self::nullableString($row, 'wire');
            /** @var mixed $decoded */
            $decoded = $arguments === null ? null : json_decode($arguments, true, 512, JSON_THROW_ON_ERROR);
            $args = is_array($decoded) ? self::stringKeys($decoded) : null;
            $calls[] = new StoredToolCall(
                self::string($row, 'call_id'),
                self::int($row, 'position'),
                self::string($row, 'name'),
                $args,
                $wire ?? $arguments ?? '{}',
                DangerClass::from(self::string($row, 'danger')),
                ToolCallStatus::from(self::string($row, 'status')),
                started: ($row['started'] ?? false) === true,
                startedAt: isset($row['started_at']) && is_int($row['started_at']) ? $row['started_at'] : null,
            );
        }
        return $calls;
    }

    public function callIds(int $runId): array {
        $ids = [];
        foreach ($this->db->execute('SELECT call_id FROM tool_calls WHERE run_id = ? ORDER BY call_id', [$runId]) as $row) {
            $ids[] = self::string($row, 'call_id');
        }
        return $ids;
    }

    public function inbox(int $runId, SteeringNote $note): void {
        $this->db->execute(
            'INSERT INTO steering_notes (run_id, content, external_message_id, kind, author_member_id, outside_source, own_text, words) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$runId, $note->content, $note->messageId, $note->kind->value, $note->authorId, $note->outside, $note->own, $note->words],
        );
    }

    public function consumeInbox(int $runId): array {
        $notes = [];
        foreach ($this->db->execute(
            'WITH consumed AS (
                UPDATE steering_notes SET consumed_at = now() WHERE run_id = ? AND consumed_at IS NULL RETURNING id, content, external_message_id, kind, author_member_id, outside_source, own_text, words
             )
             SELECT content, external_message_id, kind, author_member_id, outside_source, own_text, words FROM consumed ORDER BY id',
            [$runId],
        ) as $row) {
            $notes[] = new SteeringNote(
                self::string($row, 'content'),
                self::nullableString($row, 'external_message_id'),
                \OpenCCK\Domain\Agent\SteeringNoteKind::from(self::string($row, 'kind')),
                isset($row['author_member_id']) ? self::int($row, 'author_member_id') : null,
                self::nullableString($row, 'outside_source'),
                self::nullableString($row, 'own_text') ?? '',
                self::nullableString($row, 'words'),
            );
        }
        return $notes;
    }

    public function withdrawNote(int $runId, string $messageId): bool {
        foreach ($this->db->execute(
            'DELETE FROM steering_notes WHERE run_id = ? AND external_message_id = ? AND consumed_at IS NULL RETURNING id',
            [$runId, $messageId],
        ) as $_) {
            return true;
        }
        return false;
    }

    public function waitingNotes(int $runId): array {
        $ids = [];
        foreach ($this->db->execute(
            'SELECT external_message_id FROM steering_notes WHERE run_id = ? AND consumed_at IS NULL AND external_message_id IS NOT NULL ORDER BY id',
            [$runId],
        ) as $row) {
            $ids[] = self::string($row, 'external_message_id');
        }
        return $ids;
    }

    /** @param array<string, mixed> $row */
    private static function message(array $row): Message {
        $content = self::string($row, 'content');
        return match (self::string($row, 'role')) {
            'user' => Message::user($content),
            'assistant' => Message::assistant($content, self::toolCalls(self::nullableString($row, 'tool_calls')), self::nullableString($row, 'reasoning') ?? ''),
            'tool' => Message::toolResult(self::string($row, 'tool_call_id'), $content),
            default => throw new UnexpectedValueException('Malformed messages row: role'),
        };
    }

    /** @return list<ToolCall> */
    private static function toolCalls(?string $json): array {
        if ($json === null) {
            return [];
        }
        /** @var mixed $decoded */
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new UnexpectedValueException('Malformed messages row: tool_calls');
        }
        $calls = [];
        foreach (array_keys($decoded) as $index) {
            /** @var mixed $call */
            $call = $decoded[$index];
            if (!is_array($call)) {
                throw new UnexpectedValueException('Malformed messages row: tool_calls');
            }
            /** @var array<string, mixed> $call */
            $signature = isset($call['signature']) && is_string($call['signature']) && $call['signature'] !== '' ? $call['signature'] : null;
            $calls[] = new ToolCall(self::string($call, 'id'), self::string($call, 'name'), self::string($call, 'arguments'), $signature);
        }
        return $calls;
    }

    /**
     * @param array<array-key, mixed> $array
     * @return array<string, mixed>
     */
    private static function stringKeys(array $array): array {
        return array_combine(array_map('strval', array_keys($array)), array_values($array));
    }

    /** @param array<string, mixed> $row */
    private static function int(array $row, string $key): int {
        $value = $row[$key] ?? null;
        if (!is_int($value)) {
            throw new UnexpectedValueException(sprintf('Malformed row: %s', $key));
        }
        return $value;
    }

    /** @param array<string, mixed> $row */
    private static function string(array $row, string $key): string {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            throw new UnexpectedValueException(sprintf('Malformed row: %s', $key));
        }
        return $value;
    }

    /** @param array<string, mixed> $row */
    private static function nullableString(array $row, string $key): ?string {
        return isset($row[$key]) ? self::string($row, $key) : null;
    }
}
