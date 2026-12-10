<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use DateTimeImmutable;
use OpenCCK\Domain\Messenger\AppMessage;

/**
 * The history of the chats of the messenger ws. The caller bounds what it stores (AppHistory); the store keeps one
 * message per chat and id and gives pages from the newest.
 *
 * spec: brief/client-app.md#протокол-клиентского-приложения
 */
interface AppMessageRepository {
    /** A message; a second one with the same chat and id changes nothing. */
    public function add(AppMessage $message): void;

    /**
     * New text and buttons of a message; an unknown message is ignored.
     *
     * @param list<list<array{text: string, data: string}>> $buttons
     */
    public function edit(string $chatId, string $messageId, string $text, array $buttons, DateTimeImmutable $at): void;

    public function delete(string $chatId, string $messageId): void;

    /** Drops the whole history of a chat: the chat is deleted. */
    public function forget(string $chatId): void;

    /**
     * The newest messages of a chat older than the row `$before` (all of them when null), the newest first.
     *
     * @param positive-int $limit
     * @return list<AppMessage>
     */
    public function page(string $chatId, ?int $before, int $limit): array;
}
