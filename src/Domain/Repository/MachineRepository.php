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
     * Machines of a context that are not revoked: the participant's own (projectId null) or a project's.
     *
     * @return list<Machine>
     */
    public function inContext(int $principalId, ?int $projectId): array;

    /** @return list<Machine> every machine that is not revoked */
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

    public function addCode(string $hash, int $principalId, ?int $projectId, string $chatId, ?string $threadId, int $ttlSeconds): void;

    /**
     * Spends a code that is neither spent nor expired, in one step: of two connections with the same code one wins.
     *
     * @return array{principalId: int, projectId: ?int, chatId: string, threadId: ?string}|null
     */
    public function spendCode(string $hash): ?array;

    /** codes of a participant neither spent nor expired */
    public function liveCodesOf(int $principalId): int;
}
