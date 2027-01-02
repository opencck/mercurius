<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use DateTimeImmutable;
use OpenCCK\Domain\Agent\Compaction;
use OpenCCK\Domain\Agent\ConversationMeta;
use OpenCCK\Domain\Repository\ConversationRepository;
use UnexpectedValueException;

final class PostgresConversationRepository implements ConversationRepository {
    /** @param bool $pinned the history of a conversation begins at a pinned message (spec: brief/agent-loop.md#начало-истории) */
    public function __construct(private readonly PostgresLink $db, private readonly bool $pinned = false) {}

    public function openConversation(int $memberId, string $messenger, string $chatId, string $threadId = ''): int {
        // spec: brief/client-app.md#чаты-клиентского-приложения — a private app chat of a project talks in the context
        //       of the project: its conversation opens there, after /new too; every other chat opens personal
        $row = $this->db->execute(
            "WITH inserted AS (
                INSERT INTO conversations (member_id, messenger, chat_id, thread_id, history_start, context)
                VALUES (?, ?, ?, ?, ?, (
                    SELECT 'project:' || a.project_id FROM app_chats a
                    WHERE ? = 'ws' AND ? = '' AND ? = 'ws:c' || a.id AND a.kind = 'private' AND a.project_id IS NOT NULL
                ))
                ON CONFLICT (messenger, chat_id, thread_id) WHERE closed_at IS NULL DO NOTHING
                RETURNING id
             )
             SELECT id FROM inserted
             UNION ALL
             SELECT id FROM conversations WHERE messenger = ? AND chat_id = ? AND thread_id = ? AND closed_at IS NULL
             LIMIT 1",
            [$memberId, $messenger, $chatId, $threadId, $this->pinned && $messenger !== 'job' ? 0 : null, $messenger, $threadId, $chatId, $messenger, $chatId, $threadId],
        )->fetchRow();

        $id = $row['id'] ?? null;
        if (!is_int($id)) {
            throw new UnexpectedValueException('Could not open a conversation');
        }
        return $id;
    }

    public function openId(string $messenger, string $chatId, string $threadId = ''): ?int {
        $id = $this->db->execute(
            'SELECT id FROM conversations WHERE messenger = ? AND chat_id = ? AND thread_id = ? AND closed_at IS NULL LIMIT 1',
            [$messenger, $chatId, $threadId],
        )->fetchRow()['id'] ?? null;
        return is_int($id) ? $id : null;
    }

    public function close(string $messenger, string $chatId, string $threadId = ''): void {
        $this->db->execute(
            'UPDATE conversations SET closed_at = now() WHERE messenger = ? AND chat_id = ? AND thread_id = ? AND closed_at IS NULL',
            [$messenger, $chatId, $threadId],
        );
    }

    public function setContext(int $conversationId, ?string $context): void {
        $this->db->execute('UPDATE conversations SET context = ? WHERE id = ?', [$context, $conversationId]);
    }

    public function taint(int $conversationId, string $source): void {
        $this->db->execute(
            "UPDATE conversations SET pending_outside = CASE WHEN pending_outside IS NULL THEN ? ELSE pending_outside || ', ' || ? END
             WHERE id = ? AND (pending_outside IS NULL OR NOT (? = ANY (string_to_array(pending_outside, ', '))))",
            [$source, $source, $conversationId, $source],
        );
    }

    public function takeTaint(int $conversationId): array {
        $row = $this->db->execute(
            'WITH was AS (SELECT id, pending_outside FROM conversations WHERE id = ? AND pending_outside IS NOT NULL FOR UPDATE)
             UPDATE conversations c SET pending_outside = NULL FROM was WHERE c.id = was.id RETURNING was.pending_outside AS sources',
            [$conversationId],
        )->fetchRow();
        /** @var mixed $sources */
        $sources = $row['sources'] ?? null;
        return is_string($sources) ? explode(', ', $sources) : [];
    }

    public function setPrivateChat(int $conversationId, bool $private): void {
        $this->db->execute('UPDATE conversations SET private_chat = ? WHERE id = ? AND private_chat IS DISTINCT FROM ?', [$private, $conversationId, $private]);
    }

    public function privateChat(int $conversationId): ?bool {
        $row = $this->db->execute('SELECT private_chat FROM conversations WHERE id = ?', [$conversationId])->fetchRow();
        $value = $row['private_chat'] ?? null;
        return is_bool($value) ? $value : null;
    }

    public function isOpen(int $conversationId): bool {
        foreach ($this->db->execute('SELECT 1 FROM conversations WHERE id = ? AND closed_at IS NULL', [$conversationId]) as $row) {
            return true;
        }
        return false;
    }

    public function meta(int $conversationId): ?ConversationMeta {
        $row = $this->db->execute(
            'SELECT id, member_id, messenger, chat_id, system_prompt, model, thread_id, context FROM conversations WHERE id = ?',
            [$conversationId],
        )->fetchRow();
        if ($row === null) {
            return null;
        }
        $id = $row['id'] ?? null;
        $memberId = $row['member_id'] ?? null;
        $messenger = $row['messenger'] ?? null;
        $chatId = $row['chat_id'] ?? null;
        $prompt = $row['system_prompt'] ?? null;
        $model = $row['model'] ?? null;
        if (!is_int($id) || !is_int($memberId) || !is_string($messenger) || !is_string($chatId)
            || ($prompt !== null && !is_string($prompt)) || ($model !== null && !is_string($model))) {
            throw new UnexpectedValueException('Malformed conversations row');
        }
        $thread = $row['thread_id'] ?? '';
        $context = $row['context'] ?? null;
        return new ConversationMeta($id, $memberId, $messenger, $chatId, $prompt, $model, is_string($thread) ? $thread : '', is_string($context) ? $context : null);
    }

    public function compaction(int $conversationId): Compaction {
        $row = $this->db->execute(
            'SELECT summary, summary_message, summary_upto, history_start, compaction_failures, extract(epoch FROM compaction_cooldown_until)::bigint AS cooldown
             FROM conversations WHERE id = ?',
            [$conversationId],
        )->fetchRow() ?? [];
        $summary = $row['summary'] ?? null;
        $message = $row['summary_message'] ?? null;
        $upto = $row['summary_upto'] ?? 0;
        $start = $row['history_start'] ?? null;
        $failures = $row['compaction_failures'] ?? 0;
        $cooldown = $row['cooldown'] ?? null;
        return new Compaction(
            is_string($summary) ? $summary : null,
            is_int($upto) ? $upto : 0,
            is_int($failures) ? $failures : 0,
            is_int($cooldown) ? (new DateTimeImmutable())->setTimestamp($cooldown) : null,
            is_string($message) ? $message : null,
            $this->pinned && is_int($start) ? $start : null,
        );
    }

    public function saveSummary(int $conversationId, string $summary, int $uptoId, ?string $message = null): void {
        $this->db->execute(
            'UPDATE conversations SET summary = ?, summary_message = ?, summary_upto = GREATEST(summary_upto, ?), compaction_failures = 0, compaction_cooldown_until = NULL WHERE id = ?',
            [$summary, $message, $uptoId, $conversationId],
        );
    }

    public function pinHistoryStarts(int $window): int {
        $pinned = 0;
        foreach ($this->db->execute(
            "UPDATE conversations c SET history_start = COALESCE((
                SELECT m.id FROM messages m
                WHERE m.conversation_id = c.id AND m.id > c.summary_upto
                  AND (m.role = 'user' OR (m.role = 'assistant' AND m.tool_calls IS NULL AND m.content <> ''))
                ORDER BY m.id DESC OFFSET ? LIMIT 1
             ), 0)
             WHERE c.history_start IS NULL AND c.messenger <> 'job' RETURNING id",
            [$window],
        ) as $_) {
            $pinned++;
        }
        return $pinned;
    }

    public function keepSummaryMessage(int $conversationId, int $uptoId, string $message): bool {
        foreach ($this->db->execute(
            'UPDATE conversations SET summary_message = ? WHERE id = ? AND summary IS NOT NULL AND summary_message IS NULL AND summary_upto = ? RETURNING id',
            [$message, $conversationId, $uptoId],
        ) as $_) {
            return true;
        }
        return false;
    }

    public function redactSummaries(string $text, string $replacement): int {
        if ($text === '') {
            return 0;
        }
        $changed = 0;
        foreach ($this->db->execute(
            'UPDATE conversations SET summary = replace(summary, ?, ?), summary_message = replace(summary_message, ?, ?)
             WHERE strpos(summary, ?) > 0 OR strpos(summary_message, ?) > 0 RETURNING id',
            [$text, $replacement, $text, $replacement, $text, $text],
        ) as $_) {
            $changed++;
        }
        return $changed;
    }

    public function todoTold(int $conversationId): bool {
        $row = $this->db->execute('SELECT todo_told FROM conversations WHERE id = ?', [$conversationId])->fetchRow();
        return ($row['todo_told'] ?? false) === true;
    }

    public function setTodoTold(int $conversationId, bool $told): void {
        $this->db->execute('UPDATE conversations SET todo_told = ? WHERE id = ? AND todo_told <> ?', [$told, $conversationId, $told]);
    }

    public function talkSeen(int $conversationId): int {
        $seen = $this->db->execute('SELECT talk_seen FROM conversations WHERE id = ?', [$conversationId])->fetchRow()['talk_seen'] ?? 0;
        return is_int($seen) ? $seen : 0;
    }

    public function setTalkSeen(int $conversationId, int $lineId): void {
        $this->db->execute('UPDATE conversations SET talk_seen = ? WHERE id = ? AND talk_seen < ?', [$lineId, $conversationId, $lineId]);
    }

    public function compactionFailed(int $conversationId, DateTimeImmutable $cooldownUntil): int {
        $row = $this->db->execute(
            'UPDATE conversations SET compaction_failures = compaction_failures + 1, compaction_cooldown_until = to_timestamp(?)
             WHERE id = ? RETURNING compaction_failures',
            [$cooldownUntil->getTimestamp(), $conversationId],
        )->fetchRow();
        $failures = $row['compaction_failures'] ?? 0;
        return is_int($failures) ? $failures : 0;
    }

    public function openModels(): array {
        $models = [];
        foreach ($this->db->query('SELECT id, model FROM conversations WHERE closed_at IS NULL AND model IS NOT NULL') as $row) {
            $id = $row['id'] ?? null;
            $model = $row['model'] ?? null;
            if (is_int($id) && is_string($model)) {
                $models[$id] = $model;
            }
        }
        return $models;
    }

    public function switchModel(int $conversationId, string $model): void {
        $this->db->execute('UPDATE conversations SET model = ? WHERE id = ? AND closed_at IS NULL', [$model, $conversationId]);
    }

    public function setMeta(int $conversationId, string $systemPrompt, string $model, ?int $promptVersion = null): void {
        $this->db->execute(
            'UPDATE conversations SET system_prompt = ?, model = ?, prompt_version = ? WHERE id = ? AND system_prompt IS NULL',
            [$systemPrompt, $model, $promptVersion, $conversationId],
        );
    }
}
