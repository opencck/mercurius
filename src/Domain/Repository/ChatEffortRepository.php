<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * The thinking effort chosen for a chat, by the place of the chat.
 *
 * spec: brief/models.md#усилие-чата
 */
interface ChatEffortRepository {
    /** null — nothing is chosen: the chat goes by the roles */
    public function find(string $messenger, string $chatId, string $threadId = ''): ?string;

    public function set(string $messenger, string $chatId, string $threadId, string $effort, ?int $by): void;

    /** @return bool whether there was a choice */
    public function delete(string $messenger, string $chatId, string $threadId = ''): bool;
}
