<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use OpenCCK\Domain\Machine\Machine;

/**
 * The machines members connected and the one-time codes that connect them.
 *
 * spec: brief/connections.md#регистрация-машины
 */
interface MachineRepository {
    /** @param array{os: string, arch: string, host: string, user: string} $info */
    public function add(int $memberId, ?int $projectId, string $name, string $type, string $fingerprint, string $publicKey, array $info, string $status, string $chatId, ?string $threadId): Machine;

    public function byFingerprint(string $fingerprint): ?Machine;

    public function byId(int $id): ?Machine;

    /**
     * Machines of a context that are not revoked: the member's own (projectId null) or a project's. Only role
     * "machine": a desktop client is not something the tools work on. In a project also the member's own machines
     * where the person on the machine chose a folder for this project — for this member only.
     *
     * spec: brief/connections.md#рабочий-каталог-машины
     *
     * @return list<Machine>
     */
    public function inContext(int $memberId, ?int $projectId): array;

    /** @return list<Machine> every device that is not revoked, machines and desktop clients */
    public function live(): array;

    /** pending → active or revoked, active → revoked; nothing comes back from revoked */
    public function setStatus(int $id, string $status, ?int $by = null): bool;

    public function rename(int $id, string $name): bool;

    /**
     * Every machine the agent remembers, the disconnected for good too; without the devices of the client app.
     *
     * spec: brief/connections.md#список-машин-и-отзыв
     *
     * @return list<Machine>
     */
    public function remembered(): array;

    /** Forgets a machine disconnected for good, with its skills and routes; false — there is none, or it is not. */
    public function delete(int $id): bool;

    /** The owner of a project takes the folder of a machine away from the project, or gives it back. */
    public function blockProject(int $id, int $projectId, bool $block): bool;

    /**
     * A connection: the client, what the machine says about itself, what it has switched on, the folders it names
     * (they replace the last ones: a folder the client no longer names is gone).
     *
     * @param array{os: string, arch: string, host: string, user: string} $info
     * @param list<string> $capabilities
     * @param array<int, string> $projectFolders project id → the project folder on the machine
     */
    public function seen(int $id, string $client, array $info, array $capabilities, ?string $workingFolder = null, array $projectFolders = []): void;

    /** machines of a member waiting for the owner */
    public function pendingOf(int $memberId): int;

    /**
     * @param string $type the kind of device the code registers: Machine::TYPE_MACHINE or TYPE_CHAT
     * @param string|null $fingerprint the one device key the code lets in; null — any
     * @param string $source where the code came from: server (the command), chat, miniapp
     */
    public function addCode(string $hash, int $memberId, ?int $projectId, string $chatId, ?string $threadId, int $ttlSeconds, string $type = Machine::TYPE_MACHINE, ?string $fingerprint = null, string $source = 'server'): void;

    /**
     * Spends a code that is neither spent nor expired, in one step: of two connections with the same code one wins.
     * A code of another role, or one bound to another key, is not spent.
     *
     * @return array{memberId: int, projectId: ?int, chatId: string, threadId: ?string}|null
     */
    public function spendCode(string $hash, string $type = Machine::TYPE_MACHINE, ?string $fingerprint = null): ?array;

    /** The member a live code was issued to, without spending it; null — no such code for this role and key. */
    public function peekCode(string $hash, string $type = Machine::TYPE_MACHINE, ?string $fingerprint = null): ?int;

    /** Drops the codes of a member from one source that are not spent yet: a new Mini App code replaces the old. */
    public function dropCodes(int $memberId, string $type, string $source): void;

    /** codes of a member for this kind of device, neither spent nor expired */
    public function liveCodesOf(int $memberId, string $type = Machine::TYPE_MACHINE): int;
}
