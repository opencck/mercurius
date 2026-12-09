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
     */
    public function add(string $messenger, string $chatId, string $threadId, string $line, string $userId = ''): void;

    /** @return list<string> who wrote in the chat or topic in the last $seconds, as the messenger names them */
    public function senders(string $messenger, string $chatId, string $threadId, int $seconds): array;

    /**
     * The latest line of this author reached the agent as a turn of their conversation there.
     *
     * spec: brief/channels.md#разговор-группы — the talk is what was said without asking the agent
     */
    public function delivered(string $messenger, string $chatId, string $threadId, string $userId): void;

    /**
     * @param string $reader whose conversation the lines are for: their own lines that reached the agent are left out,
     *        the conversation holds them; '' — every line
     * @return list<string> the latest lines not older than $seconds, oldest first
     */
    public function recent(string $messenger, string $chatId, string $threadId, int $limit, int $seconds, string $reader = ''): array;

    /** The bot left the chat: its talk is not kept. */
    public function forget(string $messenger, string $chatId): void;
}
