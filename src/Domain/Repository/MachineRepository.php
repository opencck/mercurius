<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use OpenCCK\Domain\Machine\Machine;

/**
 * The machines participants connected and the one-time codes that connect them.
 *
 * spec: brief/connections.md#регистрация-машины
 */
interface MachineRepository {
    /** @param array{os: string, arch: string, host: string, user: string} $info */
    public function add(int $principalId, ?int $projectId, string $name, string $role, string $fingerprint, string $publicKey, array $info, string $status, string $chatId, ?string $threadId): Machine;

    public function byFingerprint(string $fingerprint): ?Machine;

    public function byId(int $id): ?Machine;

    /**
     * Machines of a context that are not revoked: the participant's own (projectId null) or a project's. Only role
     * "machine": a desktop client is not something the tools work on.
     *
     * @return list<Machine>
     */
    public function inContext(int $principalId, ?int $projectId): array;

    /** @return list<Machine> every device that is not revoked, machines and desktop clients */
    public function live(): array;

    /** pending → active or revoked, active → revoked; nothing comes back from revoked */
    public function setStatus(int $id, string $status, ?int $by = null): bool;

    public function rename(int $id, string $name): bool;

    /**
     * A connection: the client, what the machine says about itself, what it has switched on.
     *
     * @param array{os: string, arch: string, host: string, user: string} $info
     * @param list<string> $capabilities
     */
    public function seen(int $id, string $client, array $info, array $capabilities): void;

    /** machines of a participant waiting for the owner */
    public function pendingOf(int $principalId): int;

    /**
     * @param string $role the kind of device the code registers: Machine::ROLE_MACHINE or ROLE_CHAT
     * @param string|null $fingerprint the one device key the code lets in; null — any
     * @param string $source where the code came from: server (the command), chat, miniapp
     */
    public function addCode(string $hash, int $principalId, ?int $projectId, string $chatId, ?string $threadId, int $ttlSeconds, string $role = Machine::ROLE_MACHINE, ?string $fingerprint = null, string $source = 'server'): void;

    /**
     * Spends a code that is neither spent nor expired, in one step: of two connections with the same code one wins.
     * A code of another role, or one bound to another key, is not spent.
     *
     * @return array{principalId: int, projectId: ?int, chatId: string, threadId: ?string}|null
     */
    public function spendCode(string $hash, string $role = Machine::ROLE_MACHINE, ?string $fingerprint = null): ?array;

    /** The participant a live code was issued to, without spending it; null — no such code for this role and key. */
    public function peekCode(string $hash, string $role = Machine::ROLE_MACHINE, ?string $fingerprint = null): ?int;

    /** Drops the codes of a participant from one source that are not spent yet: a new Mini App code replaces the old. */
    public function dropCodes(int $principalId, string $role, string $source): void;

    /** codes of a participant for this kind of device, neither spent nor expired */
    public function liveCodesOf(int $principalId, string $role = Machine::ROLE_MACHINE): int;
}
