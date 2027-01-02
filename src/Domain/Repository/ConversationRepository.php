<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use DateTimeImmutable;
use OpenCCK\Domain\Agent\Compaction;
use OpenCCK\Domain\Agent\ConversationMeta;

/**
 * Conversations of chats. Their messages live in TranscriptRepository.
 */
interface ConversationRepository {
    /**
     * Id of the open conversation of the chat (and forum topic); opens one when there is none.
     *
     * @param string $threadId the forum topic; '' — the chat itself
     */
    public function openConversation(int $memberId, string $messenger, string $chatId, string $threadId = ''): int;

    /** Id of the open conversation of the chat (and forum topic); null — none, and none is opened. */
    public function openId(string $messenger, string $chatId, string $threadId = ''): ?int;

    /** Closes the open conversation of the chat (and forum topic), if any. */
    public function close(string $messenger, string $chatId, string $threadId = ''): void;

    public function meta(int $conversationId): ?ConversationMeta;

    /** spec: brief/members.md#контекст-беседы-в-личном-чате — null — the member's own, 'owners' or 'project:<id>' */
    public function setContext(int $conversationId, ?string $context): void;

    /** Outside data came to the conversation between its runs: kept until the next run takes it. */
    public function taint(int $conversationId, string $source): void;

    /** @return list<string> the sources kept by taint(), each once; they are kept no more */
    public function takeTaint(int $conversationId): array;

    /** Keeps whether the conversation is a private chat. */
    public function setPrivateChat(int $conversationId, bool $private): void;

    /** Whether the conversation is a private chat; null — not known yet. */
    public function privateChat(int $conversationId): ?bool;

    /** Whether the conversation is still the open one of its chat (not closed by /new). */
    public function isOpen(int $conversationId): bool;

    /** Fixes the system prompt and model of the conversation when it opens; they do not change afterwards. */
    public function setMeta(int $conversationId, string $systemPrompt, string $model, ?int $promptVersion = null): void;

    /** @return array<int, string> the open conversations that have a model => the model */
    public function openModels(): array;

    /** An open conversation goes on with another model from its next run. */
    public function switchModel(int $conversationId, string $model): void;

    public function compaction(int $conversationId): Compaction;

    /**
     * Pins the history of conversations opened before it was pinned where the window of $window messages stands now, so
     * the change moves nothing; conversations of jobs keep the window. Returns how many were pinned.
     *
     * @param positive-int $window
     */
    public function pinHistoryStarts(int $window): int;

    /**
     * Saves a new summary covering messages up to $uptoId and clears failed attempts. $message is what the model gets
     * with it; null — built at the first request.
     */
    public function saveSummary(int $conversationId, string $summary, int $uptoId, ?string $message = null): void;

    /** Keeps the message of the summary up to $uptoId; false — it has one already or the summary is another one by now. */
    public function keepSummaryMessage(int $conversationId, int $uptoId, string $message): bool;

    /** Replaces a text in the summaries of every conversation and in their messages; returns how many changed. */
    public function redactSummaries(string $text, string $replacement): int;

    /** Whether the conversation was last told of an open todo list. spec: brief/agent-loop.md#список-дел-беседы */
    public function todoTold(int $conversationId): bool;

    public function setTodoTold(int $conversationId, bool $told): void;

    /** The last line of the group talk shown to the conversation; 0 — none. */
    public function talkSeen(int $conversationId): int;

    /** Moves the mark on; it never goes back. */
    public function setTalkSeen(int $conversationId, int $lineId): void;

    /** Records a failed summary and the pause before the next attempt; returns failures in a row. */
    public function compactionFailed(int $conversationId, DateTimeImmutable $cooldownUntil): int;
}
