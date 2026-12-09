<?php

declare(strict_types=1);

namespace OpenCCK\CommandPolicy;

/**
 * The command class: what a shell command does, as far as the classifier can prove — only reads, changes something,
 * raises privileges, or is a hardline command that is never run without its own grant. Whatever is not proven to read
 * is not a read.
 *
 * spec: brief/servers.md#как-сделано-хранилище-реестр-и-ssh
 */
final class CommandClass {
    public const READ = 'read';
    public const CHANGE = 'change';
    public const PRIVILEGED = 'privileged';
    /** a hardline command; the value is kept as the command journal stores it: its hash chain covers it */
    public const HARDLINE = 'never';

    public function __construct(
        public readonly string $class,
        public readonly string $reason,
    ) {}

    public function isRead(): bool {
        return $this->class === self::READ;
    }
}
