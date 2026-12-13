<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;

interface MemberRepository {
    public function find(int $id): ?Member;

    /**
     * The members of these ids in one query; an unknown id is skipped.
     *
     * @param list<int> $ids
     * @return array<int, Member> by id
     */
    public function findMany(array $ids): array;

    /** @return list<Member> every member, by id */
    public function all(): array;

    public function findByMessengerAccount(string $messenger, string $externalId): ?Member;

    /**
     * The first owner of the agent: the one ownership was last passed to while it was passed whole, else the earliest
     * active person whose role has the permission owner; null before one wrote. The agent's own things (its key, its
     * jobs, projects without an owner) belong to this owner.
     */
    public function agentOwner(): ?Member;

    /**
     * spec: brief/members.md#свои-роли — every active person whose role has the permission owner
     *
     * @return list<Member> by id
     */
    public function agentOwners(): array;

    /**
     * spec: brief/members.md#свои-роли — the agent keeps at least one owner
     *
     * @param list<string> $roles
     */
    public function countActivePeople(array $roles): int;

    /**
     * Another active person becomes an owner: they get the role admin. False for an agent, a member who is not active or
     * one who already is an owner.
     *
     * spec: brief/members.md#свои-роли — /owner adds another administrator
     */
    public function addAgentOwner(int $to): bool;

    /** @return array<int, int> former owners (not the owner now) => when their ownership ended, unix time */
    public function formerAgentOwners(): array;

    /** The member's account in a channel (in Telegram, the user id), or null when they have none there. */
    public function externalId(int $memberId, string $messenger): ?string;

    /** Gives the member an identity in a channel; an identity that already exists is kept as it is. */
    public function bindMessengerAccount(int $memberId, string $messenger, string $externalId): void;

    /**
     * spec: brief/members.md#связь-аккаунтов — the accounts of a member, one per messenger
     *
     * @return array<string, string> channel => external id, by channel
     */
    public function messengerAccounts(int $memberId): array;

    /**
     * The person wrote from this account at this moment; an account of nobody changes nothing. The name the account
     * shows now becomes the name of a person whose only account this is: with several accounts no one of them names
     * the person, and the name would flip with every message.
     *
     * spec: brief/members.md#имя-участника
     */
    public function seen(string $messenger, string $externalId, \DateTimeImmutable $at, ?string $name = null): void;

    /**
     * The channels a member wrote from, the last one first; channels never written from are not listed.
     *
     * @return list<string>
     */
    public function lastSeen(int $memberId): array;

    /** The account passes to a member: added when it is nobody's, taken from its holder otherwise. */
    public function moveMessengerAccount(string $messenger, string $externalId, int $to): void;

    /** Unbinds the account of a member in a channel; false — they have none there, or it is their last one. */
    public function unbindMessengerAccount(int $memberId, string $messenger): bool;

    /**
     * The member of the account from the configuration: an existing one as it is, else a new administrator (a person).
     *
     * spec: brief/members.md#свои-роли — on the first start TELEGRAM_AGENT_OWNER_ID becomes an administrator
     */
    public function ensureAgentOwner(string $messenger, string $externalId, ?string $displayName): Member;

    /** Creates a pending visitor (a person) and binds the identity; returns the existing member when the identity is taken. */
    public function createVisitor(string $messenger, string $externalId, ?string $displayName): Member;

    /**
     * A connecting agent of the network under its name (channel "a2a"); an existing one keeps its id and gets the role.
     *
     * spec: brief/network.md#как-сделано-связь-двух-агентов — a connected agent is a member of kind agent
     */
    public function createAgent(string $name, Role $role): Member;

    /** The owner's decision on a pending visitor, taken atomically; null when it was already decided. */
    public function decideVisitor(int $id, Role $role, MemberStatus $status): ?Member;

    /**
     * Sets the role and status of a member whatever they were; null when it would leave the agent without an owner or
     * make an agent an owner.
     */
    public function setRole(int $id, Role $role, MemberStatus $status): ?Member;
}
