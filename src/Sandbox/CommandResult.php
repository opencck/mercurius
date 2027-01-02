<?php

declare(strict_types=1);

namespace OpenCCK\Sandbox;

final class CommandResult {
    public function __construct(
        public readonly int $exitCode,
        public readonly string $stdout,
        public readonly string $stderr,
        public readonly bool $timedOut = false,
        public readonly bool $cancelled = false,
        public readonly int $durationMs = 0,
        public readonly bool $overQuota = false,
        /** where the command ended, from the folder of its holder; null — not known */
        public readonly ?string $folder = null,
        /** it ended outside that folder */
        public readonly bool $folderOut = false,
        /** the folder it was to start in is not there: it did not run */
        public readonly bool $folderGone = false,
    ) {}

    public function withOverQuota(bool $over): self {
        return new self($this->exitCode, $this->stdout, $this->stderr, $this->timedOut, $this->cancelled, $this->durationMs, $over, $this->folder, $this->folderOut, $this->folderGone);
    }

    /** spec: brief/connections.md#текущий-каталог-оболочки */
    public function withFolder(?string $folder, bool $out, bool $gone): self {
        return new self($this->exitCode, $this->stdout, $this->stderr, $this->timedOut, $this->cancelled, $this->durationMs, $this->overQuota, $folder, $out, $gone);
    }

    /** @return array<string, int|string|bool> */
    public function toArray(): array {
        return [
            'exit_code' => $this->exitCode,
            'stdout' => $this->stdout,
            'stderr' => $this->stderr,
            'timed_out' => $this->timedOut,
            'cancelled' => $this->cancelled,
            'duration_ms' => $this->durationMs,
            'over_quota' => $this->overQuota,
            ...($this->folder === null ? [] : ['folder' => $this->folder]),
            ...($this->folderOut ? ['folder_out' => true] : []),
            ...($this->folderGone ? ['folder_gone' => true] : []),
        ];
    }
}
