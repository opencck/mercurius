<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Machine;

/**
 * A machine a member connected: their computer or server running mercurius-connect, known by its key.
 * Where it was connected — the member's private context or a project — is where it works.
 *
 * spec: brief/connections.md#регистрация-машины
 */
final class Machine {
    /** waits for the owner's card: tools do not reach it */
    public const PENDING = 'pending';
    public const ACTIVE = 'active';
    /** for good: it comes back only with a new code */
    public const REVOKED = 'revoked';

    public const TYPE_MACHINE = 'machine';
    public const TYPE_CHAT = 'chat';

    /**
     * @param array{os: string, arch: string, host: string, user: string} $info what the machine said about itself — text of the machine
     * @param list<string> $capabilities what is switched on locally
     * @param array<int, string> $projectFolders project id → the project folder on the machine, as the client named it,
     *        without those the owner of the project took away
     * @param list<int> $blockedProjects projects the client has a folder for and whose owner took it away
     */
    public function __construct(
        public readonly int $id,
        public readonly int $memberId,
        public readonly ?int $projectId,
        public readonly string $name,
        public readonly string $type,
        public readonly string $fingerprint,
        public readonly string $publicKey,
        public readonly array $info,
        public readonly array $capabilities,
        public readonly string $status,
        /** the chat it was connected from: news about it go there */
        public readonly string $chatId,
        public readonly ?string $threadId,
        /** the client and its version, as the machine named it */
        public readonly string $client,
        /** unix time of the last connection */
        public readonly ?int $lastSeenAt,
        /**
         * The machine working folder, as the client named it at the last handshake; null — it named none. Words of the
         * machine: for showing and for the default folder, what is allowed the client decides.
         *
         * spec: brief/connections.md#рабочий-каталог-машины
         */
        public readonly ?string $workingFolder = null,
        public readonly array $projectFolders = [],
        // spec: brief/connections.md#список-машин-и-отзыв
        public readonly array $blockedProjects = [],
    ) {}

    /** The client runs with the rights of an administrator (or as root), by its own word. */
    public function admin(): bool {
        return in_array('admin', $this->capabilities, true);
    }

    /**
     * The folder commands and files without one start from: the project folder on the machine when the run is in a
     * project it has one for, else the machine working folder; null — the client named neither.
     *
     * spec: brief/connections.md#рабочий-каталог-машины
     */
    public function defaultFolder(?int $projectId): ?string {
        return ($projectId === null ? null : ($this->projectFolders[$projectId] ?? null)) ?? $this->workingFolder;
    }
}
