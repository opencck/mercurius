<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * The texts the bot sent, by messenger, chat and message: what a reply to one of them answers.
 *
 * spec: brief/channels.md#ответ-на-сообщение-агента
 */
interface SentTextRepository {
    /** Keeps the text of a message; a later text of the same message (an edit) replaces it. */
    public function put(string $messenger, string $chatId, string $messageId, string $text): void;

    /** The text of a message of that very chat; null when it is not kept. */
    public function find(string $messenger, string $chatId, string $messageId): ?string;

    /** Forgets the texts older than so many days. */
    public function prune(int $days): void;
}
