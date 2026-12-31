<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use DateTimeImmutable;
use OpenCCK\Domain\Messenger\AppMessage;

/**
 * The history of the chats of the messenger ws. The caller bounds what it stores (AppHistory); the store keeps one
 * message per chat and id and gives pages from the newest.
 *
 * spec: brief/client-app.md#устройство-протокола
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

    /**
     * The message takes the next place of the chat, under everything there is: the model has got it now. Its time stays.
     *
     * spec: brief/client-app.md#порядок-ленты
     */
    public function toEnd(string $chatId, string $messageId): void;

    /**
     * The row of the last message of a chat before the row `$before` (null — of the whole chat), those of `$except`
     * left out; 0 — there is none.
     *
     * @param list<string> $except ids of messages
     */
    public function rowBefore(string $chatId, ?int $before, array $except = []): int;

    /**
     * What a voice of a message said: kept on the file with that id; an unknown message or file is ignored.
     *
     * spec: brief/client-app.md#голос-в-клиентском-приложении
     */
    public function transcribed(string $chatId, string $messageId, string $fileId, string $text): void;

    /** Drops the whole history of a chat: the chat is deleted. */
    public function forget(string $chatId): void;

    /**
     * The newest messages of a chat older than the row `$before` (all of them when null), the newest first.
     *
     * @param positive-int $limit
     * @return list<AppMessage>
     */
    public function page(string $chatId, ?int $before, int $limit): array;

    /**
     * The oldest messages of a chat newer than the row `$after`, the oldest first.
     *
     * @param positive-int $limit
     * @return list<AppMessage>
     */
    public function pageAfter(string $chatId, int $after, int $limit): array;

    /** One message of a chat by its id in the messenger ws; null — none such. */
    public function message(string $chatId, string $messageId): ?AppMessage;

    /**
     * How many messages of each chat came after its read mark (every message when there is none), not counting the
     * member's own, at most `$max` a chat — one query for the whole list.
     *
     * spec: brief/client-app.md#отметки-чатов
     *
     * @param array<string, ?DateTimeImmutable> $since the read mark by chat
     * @param positive-int $max
     * @return array<string, int> by chat, every chat of `$since`
     */
    public function unread(int $memberId, array $since, int $max): array;
}
