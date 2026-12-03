<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * The messages and questions agents of the network put into places, by their message numbers: a repeat gets the same
 * answer instead of a second message in the chat.
 *
 * spec: brief/network.md#сообщения-агента-в-места
 */
interface AgentPostRepository {
    /** Takes the message number for a post or a question; false — it was taken before. */
    public function claim(int $principalId, string $messageId, string $kind): bool;

    /** What came of the message: the places it went to ("," between them) and the task of a question. */
    public function settle(int $principalId, string $messageId, string $place, ?string $taskId = null): void;

    /** Frees the number of a message that went nowhere: it may be sent again. */
    public function release(int $principalId, string $messageId): void;

    /** @return array{kind: string, place: string, taskId: ?string}|null */
    public function find(int $principalId, string $messageId): ?array;

    /**
     * The tasks of the latest questions of the agent, newest first.
     *
     * @return list<string>
     */
    public function asks(int $principalId, int $limit): array;
}
