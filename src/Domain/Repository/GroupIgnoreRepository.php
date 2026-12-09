<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * Bots and visitors the agent does not hear in a group, named by its members: a user id or a name without @, in
 * lower case.
 *
 * spec: brief/channels.md#боты-в-группе-и-кого-не-слушать
 */
interface GroupIgnoreRepository {
    public function add(string $messenger, string $chatId, string $sender, ?int $by): void;

    public function remove(string $messenger, string $chatId, string $sender): bool;

    /** @return list<string> */
    public function list(string $messenger, string $chatId): array;

    /** Whether a message of this user (by id or by name) is not heard in the chat. */
    public function ignored(string $messenger, string $chatId, string $userId, ?string $userName): bool;
}
