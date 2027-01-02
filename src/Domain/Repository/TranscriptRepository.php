<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use Mercurius\Llm\Message;
use OpenCCK\Domain\Agent\MessageView;
use OpenCCK\Domain\Agent\StoredToolCall;
use OpenCCK\Domain\Agent\TranscriptEntry;
use OpenCCK\Domain\Agent\ToolCallStatus;

/**
 * Messages of conversations and runs, tool calls and steering messages.
 *
 * spec: brief/agent-loop.md#запуск-и-цикл — save before execution, history of earlier runs
 */
interface TranscriptRepository {
    /**
     * @param MessageView|null $view what the message is for the model; null — not told, read by its text
     * @param string|null $words what people said themselves in it (MemberWords::said); '' — nobody, null — not told
     * @return int the number of the message, as Compaction::$uptoId counts
     */
    public function appendUser(int $conversationId, ?int $runId, string $content, ?string $externalId = null, ?MessageView $view = null, ?string $words = null): int;

    /**
     * The model's answer with its tool calls, in one transaction: if it fails, nothing is saved.
     *
     * @param list<StoredToolCall> $calls
     * @param string $reasoning what the model thought before a turn with tool calls; a provider that wants it back gets
     *                          it with the history of the run
     */
    public function appendAssistant(int $conversationId, int $runId, string $text, array $calls, string $reasoning = ''): void;

    public function startCall(int $runId, string $callId): void;

    public function setCallStatus(int $runId, string $callId, ToolCallStatus $status): void;

    /** The result message and the call's final status, in one transaction. */
    /** @param bool $refused the policy of the member did not allow the call, or there is no such tool */
    public function appendToolResult(int $conversationId, int $runId, string $callId, ToolCallStatus $status, string $content, bool $refused = false, ?int $durationMs = null, ?string $resultPath = null, ?string $preview = null): void;

    /** @return list<Message> every message of the run in order */
    public function runMessages(int $runId): array;

    /**
     * What a person sent themselves through a channel since a moment, newest first: lines that came with a message id
     * of the channel, in their conversations outside groups. Lines of jobs, subagents and peers have none.
     *
     * spec: brief/memory.md#консолидация-dreaming — machine text is no confirmation
     *
     * @param positive-int $limit
     * @return list<array{string, int}> their words, or the stored text when those are not kept apart, and unix seconds
     */
    public function spokenBy(int $memberId, int $since, int $limit): array;

    /**
     * Earlier runs and messages before them: user messages and final answers only, the last $limit in order.
     *
     * @param positive-int $limit
     * @return list<Message>
     */
    public function history(int $conversationId, int $beforeRunId, int $limit): array;

    /**
     * Messages of the run after $afterId, with ids and tool names, in order.
     *
     * @return list<TranscriptEntry>
     */
    public function runEntries(int $runId, int $afterId = 0): array;

    /**
     * Like history(), with ids, and only messages after $afterId.
     *
     * @param positive-int $limit
     * @return list<TranscriptEntry>
     */
    public function historyEntries(int $conversationId, int $beforeRunId, int $limit, int $afterId = 0): array;

    /** Whose words and which outside sources are in the messages of the conversation after $afterId. */
    public function contextOrigins(int $conversationId, int $afterId): \OpenCCK\Domain\Agent\ContextOrigins;

    /** Text the model gets instead of the message from now on; the original stays in the store. */
    public function compactContent(int $messageId, string $content): void;

    /**
     * The texts of messages as they came, whatever the model gets instead of them now.
     *
     * @param non-empty-list<int> $ids
     * @return array<int, string> id => text
     */
    public function originals(array $ids): array;

    /** Replaces a text in every stored message (a forgotten fact); returns the messages changed. */
    public function redact(string $text, string $replacement): int;

    /** Replaces a text in the arguments of every stored tool call (a forgotten fact proposed by a tool); returns how many changed. */
    public function redactCalls(string $text, string $replacement): int;

    /** Replaces a text in the kept beginnings of the results of tools (a forgotten fact memory_search answered with). */
    public function redactPreviews(string $text, string $replacement): int;

    /**
     * What people asked of this run up to $uptoId, in order and whole: the message that began it and the notes.
     *
     * @return list<string>
     */
    public function userMessagesOfRun(int $runId, int $uptoId): array;

    /** @return list<\OpenCCK\Domain\Agent\UserLine> user messages of the conversation with $afterId < id <= $uptoId, in order */
    public function userMessages(int $conversationId, int $afterId, int $uptoId): array;

    /** @return list<StoredToolCall> calls of the run that have no result yet (pending, running, awaiting approval), in order */
    public function pendingCalls(int $runId): array;

    /** @return list<StoredToolCall> every call of the run, in the order they began; those that did not begin stand last */
    public function calls(int $runId): array;

    /** @return list<StoredToolCall> the calls of the run and of the subagents under it, in the order they began */
    public function callsOfTree(int $runId): array;

    /** @return list<string> */
    public function callIds(int $runId): array;

    public function inbox(int $runId, \OpenCCK\Domain\Agent\SteeringNote $note): void;

    /** @return list<\OpenCCK\Domain\Agent\SteeringNote> steering notes not delivered yet, in order, each returned once */
    public function consumeInbox(int $runId): array;

    /**
     * Takes back the note of a message while it waits: true — it is gone and the model will not get it; false — it was
     * delivered, withdrawn before or never there. A note goes either here or to consumeInbox(), never to both.
     *
     * spec: brief/agent-loop.md#отзыв-дописки
     */
    public function withdrawNote(int $runId, string $messageId): bool;

    /** @return list<string> the messages whose notes wait for the model, in order */
    public function waitingNotes(int $runId): array;
}
