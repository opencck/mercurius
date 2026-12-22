<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use OpenCCK\Domain\Group\Group;

/**
 * spec: brief/channels.md#как-сделано-группы
 */
interface GroupRepository {
    public function find(string $messenger, string $chatId): ?Group;

    /** A new pending group; false when it is known already (the card goes once). */
    public function create(string $messenger, string $chatId, string $title): bool;

    public function decide(string $messenger, string $chatId, string $status, string $mode): ?Group;

    /**
     * Another mode of a group the owner approved. Null — no such group, or it waits for its card or was refused: that
     * is decided by the card only.
     */
    public function setMode(string $messenger, string $chatId, string $mode): ?Group;

    /** @return list<Group> */
    public function all(): array;

    /**
     * The group got a new number (Telegram turned it into a supergroup): the owner's decision, the mode and the limit
     * go to the new number, the record under the old one is gone. Nothing happens when the old one is not known.
     */
    public function move(string $messenger, string $fromChatId, string $toChatId): ?Group;

    /** The group that had this number before Telegram gave it a new one; null — none. */
    public function formerly(string $messenger, string $chatId): ?Group;

    /** The message of the owner's card of a group waiting for a decision; null — no card. */
    public function setCard(string $messenger, string $chatId, ?string $card): void;

    /** Forgets the owner's decision: the group waits for a new card. */
    public function reset(string $messenger, string $chatId): ?Group;

    /** Records whether the group is a forum (Telegram says so with every message). */
    public function setForum(string $messenger, string $chatId, bool $forum): void;

    /** The group is named as the chat shows it now. */
    public function setTitle(string $messenger, string $chatId, string $title): void;

    /** @param ?int $tokens tokens a day of the free mode; null — the default, 0 — no limit */
    public function setDailyTokens(string $messenger, string $chatId, ?int $tokens): ?Group;
}
