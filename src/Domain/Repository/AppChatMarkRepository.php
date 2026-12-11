<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use DateTimeImmutable;

/**
 * The marks of members on chats of the client app: read up to a time, pinned. Whether the member sees the chat is the
 * caller's check; the store keeps the bounds: at most PINNED_MAX pinned and MARKS_MAX marks of a member — past it the
 * mark changed longest ago that is not pinned goes.
 *
 * spec: brief/client-app.md#отметки-чатов
 */
interface AppChatMarkRepository {
    public const PINNED_MAX = 50;
    public const MARKS_MAX = 1000;

    /**
     * The marks of a member by chat.
     *
     * @return array<string, array{readAt: ?DateTimeImmutable, pinned: bool}>
     */
    public function of(int $memberId): array;

    /** The member read the chat up to this time. */
    public function read(int $memberId, string $chat, DateTimeImmutable $at): void;

    /**
     * Marks read at `$at` those of the chats the member has no mark on yet, in their order and only as many as fit under
     * MARKS_MAX — one query; a chat with a mark keeps it.
     *
     * @param list<string> $chats
     */
    public function seed(int $memberId, array $chats, DateTimeImmutable $at): void;

    /** Pins or unpins a chat; false — the member has PINNED_MAX pinned chats already, nothing changed. */
    public function pin(int $memberId, string $chat, bool $pinned): bool;

    /** The chat is gone: the marks of everyone on it go. */
    public function forgetChat(string $chat): void;

    /** The member left the chat: their mark goes. */
    public function forget(int $memberId, string $chat): void;
}
