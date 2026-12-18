<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * The model chosen for a chat, by the place of the chat and the category of models: the text one leads its
 * conversations, one of another category is tried first by a call of that category.
 *
 * spec: brief/models.md#модель-чата
 * spec: brief/models.md#модель-чата-по-категориям
 */
interface ChatModelRepository {
    /** the category of the model that leads the conversations of a chat */
    public const TEXT = 'text';

    public function find(string $messenger, string $chatId, string $threadId = '', string $category = self::TEXT): ?string;

    public function set(string $messenger, string $chatId, string $threadId, string $model, ?int $by, string $category = self::TEXT): void;

    public function delete(string $messenger, string $chatId, string $threadId = '', string $category = self::TEXT): bool;
}
