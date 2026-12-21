<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use DateTimeImmutable;

/**
 * spec: brief/agent-loop.md#точка-входа-служб
 */
interface DaemonQuestionRepository {
    public function ask(int $daemonId, string $messenger, string $chatId, string $threadId, string $text, ?DateTimeImmutable $deadline): int;

    public function setMessage(int $id, string $messageId): void;

    /** @return array{id: int, daemon: int, status: string, answer: string}|null */
    public function find(int $id): ?array;

    /**
     * The open question whose message this is; null — none. The chat is matched as a channel names it in an incoming
     * message: the question keeps the chat as it was sent to (with the prefix of its channel, when there is one).
     */
    public function openFor(string $chatId, string $messageId): ?int;

    /** false — it was not open. */
    public function answer(int $id, string $answer, ?int $by): bool;

    /** Closes open questions past their time; how many. */
    public function expire(DateTimeImmutable $now): int;
}
