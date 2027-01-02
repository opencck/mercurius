<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * The group talk: what a group said without asking the agent, by chat and thread; the next run gets it as data.
 *
 * spec: brief/channels.md#как-сделано-группы
 */
interface GroupTalkRepository {
    /**
     * @param string $threadId the forum topic; '' — the chat itself
     * @param string $userId who wrote it, as the messenger names them; '' — not known
     * @param bool $outsider the text is not of who sent it: forwarded, or of a bot
     */
    public function add(string $messenger, string $chatId, string $threadId, string $line, string $userId = '', bool $outsider = false): void;

    /** Whether such a line came in the last $seconds. */
    public function outsiderSince(string $messenger, string $chatId, string $threadId, int $seconds): bool;

    /** @return list<string> who wrote in the chat or topic in the last $seconds, as the messenger names them */
    public function senders(string $messenger, string $chatId, string $threadId, int $seconds): array;

    /**
     * The latest line of this author reached the agent: it is a turn of the conversation of this thread there.
     *
     * spec: brief/channels.md#разговор-группы — the talk is what was said without asking the agent
     */
    public function turn(string $messenger, string $chatId, string $threadId, string $userId, string $conversationThread): void;

    /**
     * What a conversation has not been shown yet: lines after $afterId not older than $seconds, without the turns of the
     * conversation itself.
     *
     * @param string $conversationThread the thread of the conversation; of the talk it differs for a message that opens
     *        its own thread
     * @param positive-int $limit
     * @return array{list<\OpenCCK\Domain\Group\TalkLine>, int} the latest $limit, oldest first, and how many there are in all
     */
    public function unseen(string $messenger, string $chatId, string $threadId, string $conversationThread, int $afterId, int $seconds, int $limit): array;

    /** The bot left the chat: its talk is not kept. */
    public function forget(string $messenger, string $chatId): void;
}
