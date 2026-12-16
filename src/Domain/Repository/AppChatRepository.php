<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use OpenCCK\Domain\Messenger\AppChat;

/**
 * The app chats and the members of shared chats. Who may create, see, join or invite is decided by the caller; the
 * store keeps the rows, the shape of a chat (a shared one lies in a project, a private one has one member) and the
 * bound on the members of a shared chat. The bounds on the chats of a member and of a project are checked by the
 * caller with the counts.
 *
 * spec: brief/client-app.md#чаты-клиентского-приложения
 */
interface AppChatRepository {
    /** the longest list ofMember() and ofProject() give */
    public const LIST_LIMIT = 1000;

    /**
     * A new chat; its creator is its first member.
     *
     * @param string $kind AppChat::PRIVATE or AppChat::SHARED
     * @throws InvalidArgumentException an unknown kind, a shared chat without a project, an empty or too long title
     */
    public function create(string $kind, ?int $projectId, int $creatorId, string $title): AppChat;

    public function find(int $id): ?AppChat;

    /**
     * The member's own private chats and the shared chats they are a member of: the newest message first, chats
     * without messages after them (the newer chat first).
     *
     * @param bool $archived true — only archived chats; false — only those not archived
     * @return list<AppChat>
     */
    public function ofMember(int $memberId, bool $archived = false): array;

    /**
     * Every chat of a project, archived ones too, in the order of ofMember().
     *
     * @return list<AppChat>
     */
    public function ofProject(int $projectId): array;

    /** @return list<int> the members of a chat, by the time they joined */
    public function members(int $chatId): array;

    /**
     * Makes a member a member of a chat; a second call changes nothing, an unknown chat is ignored.
     *
     * @throws DomainException a private chat takes nobody but its creator; a shared chat has AppChat::MAX_MEMBERS
     */
    public function join(int $chatId, int $memberId): void;

    public function leave(int $chatId, int $memberId): void;

    /** @throws InvalidArgumentException an empty or too long title */
    public function rename(int $id, string $title): void;

    public function archive(int $id, bool $archived): void;

    public function delete(int $id): void;

    /**
     * A private chat of a project becomes a shared one: the same number, title and creator, who stays its member.
     *
     * @return bool false — nothing changed: no such chat, shared already, or it lies in no project
     */
    public function share(int $id): bool;

    /** The time of the last message of a chat; an earlier time than the kept one changes nothing. */
    public function touch(int $id, DateTimeImmutable $at): void;

    public function setMentionOnly(int $id, bool $on): void;

    /** The chats a member created, archived ones too: the count bounded by AppChat::MAX_OF_MEMBER. */
    public function countOfMember(int $memberId): int;

    /** The chats of a project, archived ones too: the count bounded by AppChat::MAX_OF_PROJECT. */
    public function countOfProject(int $projectId): int;

    /**
     * How many chats there are of each kind, for the metrics.
     *
     * @return array<string, int>
     */
    public function countByKind(): array;
}
