<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * The model chosen for a chat, by the place of the chat.
 *
 * spec: brief/models.md#модель-чата
 */
interface ChatModelRepository {
    public function find(string $messenger, string $chatId, string $threadId = ''): ?string;

    public function set(string $messenger, string $chatId, string $threadId, string $model, ?int $by): void;

    public function delete(string $messenger, string $chatId, string $threadId = ''): bool;
}
