<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use DateTimeImmutable;
use DomainException;
use OpenCCK\Domain\Project\Project;

/**
 * spec: brief/memory.md#проекты-и-отношение-участника-к-проекту — projects, their tasks, each member's relation
 *       to a project, and the project a chat works on
 */
interface ProjectRepository {
    /**
     * @param int|null $ownerId null — the agent's owner; otherwise the member
     * @throws DomainException when this owner has a project with this name (compared case-insensitively)
     */
    public function create(string $name, string $goal, ?int $ownerId = null): Project;

    public function find(int $id): ?Project;

    /**
     * @param int|null $for null — the owner: every project, their own first; otherwise this member's own first,
     *        then those shared with them
     */
    public function byName(string $name, ?int $for = null): ?Project;

    /**
     * @param int|null $for null — the owner: every project; otherwise this member's and those shared with them
     * @return list<Project> active first, then by name
     */
    public function all(int $limit, ?int $for = null): array;

    /**
     * Gives a member access to a project; a second call changes the level.
     *
     * spec: brief/members.md#доступ-к-проектам-и-передача
     * @param 'read'|'write'|'full' $access
     * @param int|null $by who gave it; null — the owner of the agent
     */
    public function share(int $projectId, int $memberId, string $access, ?int $by): void;

    /** Takes the access back; false when there was none. */
    public function unshare(int $projectId, int $memberId): bool;

    /** The level a member was given in the project; null — none. The owner of a project is not its member. */
    public function memberLevel(int $projectId, int $memberId): ?string;

    /** @return list<array{memberId: int, access: string}> by the time the access was given */
    public function members(int $projectId): array;

    /**
     * A new owner of a project; whatever access the new owner had as a member is dropped.
     *
     * @param int|null $ownerId null — the owner of the agent
     * @throws DomainException the new owner has a project of that name
     */
    public function setProjectOwner(int $projectId, ?int $ownerId): ?Project;

    /** Whether a project holds nothing yet: no goal, brief or skill. */
    public function isEmpty(int $projectId): bool;

    /**
     * Takes the place of an empty project: its chats and forum topics become those of $projectId, and it is removed.
     *
     * spec: brief/members.md#доступ-к-проектам-и-передача — a project handed over takes the place of an empty one of that name
     */
    public function absorb(int $projectId, int $emptyId): void;

    /**
     * Deletes a project with what hangs on it in the base: its chats and topics, members, jobs, secrets, policies.
     *
     * spec: brief/members.md#удаление-проекта
     */
    public function delete(int $projectId): bool;

    /**
     * Offers a project to a member; an earlier offer of the same project is cancelled.
     *
     * @param int|null $fromId null — the owner of the agent
     * @param int|null $toId null — the owner of the agent
     */
    public function offer(int $projectId, ?int $fromId, ?int $toId): \OpenCCK\Domain\Project\ProjectTransfer;

    public function transfer(int $id): ?\OpenCCK\Domain\Project\ProjectTransfer;

    /**
     * @param int|null $toId null — the owner of the agent
     * @return list<\OpenCCK\Domain\Project\ProjectTransfer> the offers waiting for this member, oldest first
     */
    public function offersTo(?int $toId): array;

    /** Settles a waiting offer; false when it was settled before. */
    public function settle(int $transferId, string $status): bool;

    /** Changes what is given; null leaves a field as it is. */
    public function update(int $id, ?string $goal, ?string $status, ?string $brief): ?Project;

    /**
     * A new name of a project; null when there is no such project.
     *
     * spec: brief/channels.md#форум-темы--проекты — a project is renamed together with its forum topics
     * @throws \DomainException another project of the same owner has that name
     */
    public function rename(int $id, string $name): ?Project;

    public function relation(int $projectId, int $memberId): ?string;

    public function setRelation(int $projectId, int $memberId, string $text): void;

    /** @param string $threadId the forum topic; '' — the chat itself */
    public function active(string $messenger, string $chatId, string $threadId = ''): ?Project;

    /**
     * The project a chat or a topic is bound to by its binding alone — never by the context of a conversation of a private
     * chat, which `active()` takes first.
     *
     * spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении — who reads a place in the client app
     */
    public function boundTo(string $messenger, string $chatId, string $threadId = ''): ?Project;

    /** Binds the chat to a project; null unbinds it. */
    public function activate(string $messenger, string $chatId, ?int $projectId, string $threadId = ''): void;

    /**
     * The forum topics the project is bound to.
     *
     * @return list<array{messenger: string, chatId: string, threadId: string}>
     */
    public function topicsOf(int $projectId): array;

    /**
     * The chats and topics of messengers the project is bound to — not the chats of agents of the network.
     *
     * spec: brief/network.md#сообщения-агента-в-места
     *
     * @return list<array{messenger: string, chatId: string, threadId: string}>
     */
    public function placesOf(int $projectId): array;

    /**
     * Whether a place of a project was told to take part in its mirror; null — not told (the kind of the place decides).
     *
     * spec: brief/channels.md#зеркало-места
     */
    public function mirrorOf(string $messenger, string $chatId, string $threadId = ''): ?bool;

    /** Tells a bound place to take part in the mirror of its project or not; null — back to its kind. */
    public function setMirror(string $messenger, string $chatId, string $threadId, ?bool $on): void;
}
