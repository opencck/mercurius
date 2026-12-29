<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Git;

/**
 * By what a member gets into an address of remote repositories: the name of a secret or of an SSH key.
 *
 * spec: brief/client-app.md#действия-git-и-удалённые-репозитории
 */
final class GitAccess {
    public const SECRET = 'secret';
    public const KEY = 'key';

    /** @param self::SECRET|self::KEY $kind */
    public function __construct(
        public readonly string $origin,
        public readonly string $kind,
        public readonly string $name,
        /** the user a secret goes with; '' — the usual one of a token */
        public readonly string $username = '',
    ) {}
}
