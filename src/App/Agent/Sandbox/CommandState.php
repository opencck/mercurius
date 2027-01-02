<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Sandbox;

/** What the executor knows of a command kept by a key. */
final class CommandState {
    public const RUNNING = 'running';
    public const ENDED = 'ended';
    /** the executor was restarted, or the command was forgotten */
    public const UNKNOWN = 'unknown';

    public function __construct(
        public readonly string $state,
        /** when the executor itself started */
        public readonly int $since,
        /** exited | life | stopped | cancelled | timeout */
        public readonly string $reason = '',
        public readonly int $exitCode = 0,
        public readonly string $stdout = '',
        public readonly string $stderr = '',
        public readonly int $durationMs = 0,
        public readonly bool $overQuota = false,
    ) {}

    /** Both streams as one text, in the form of the answer of a command. */
    public function output(): string {
        $parts = [];
        foreach (['stdout' => $this->stdout, 'stderr' => $this->stderr] as $name => $text) {
            if ($text !== '') {
                $parts[] = $name . ":\n" . rtrim($text, "\n");
            }
        }
        return implode("\n\n", $parts);
    }
}
