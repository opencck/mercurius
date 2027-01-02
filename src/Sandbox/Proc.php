<?php

declare(strict_types=1);

namespace OpenCCK\Sandbox;

use Amp\ByteStream\StreamException;
use Amp\Cancellation;
use Amp\CompositeCancellation;
use Amp\NullCancellation;
use Amp\Process\Process;
use Amp\TimeoutCancellation;

use function Amp\async;

/**
 * Starts a process, feeds stdin, reads stdout and stderr into bounded windows. When the process ends, times out or is
 * cancelled, its whole session is killed, so background jobs never outlive the command or hold its pipes; every
 * wait afterwards is bounded.
 */
final class Proc {
    public function __construct(
        private readonly ProcessTree $tree = new ProcessTree(),
        private readonly int $windowBytes = 25_000,
    ) {}

    /**
     * @param list<string> $argv
     * @param array<string, string> $env
     * @param positive-int $timeoutSeconds
     * @param list<string> $sensitive values whose halves at the cut of a long output are hidden
     */
    public function run(array $argv, string $cwd, int $timeoutSeconds, ?string $stdin = null, ?Cancellation $cancellation = null, array $env = [], array $sensitive = []): CommandResult {
        $cancellation ??= new NullCancellation();
        $live = $this->open($argv, $cwd, $stdin, $env, $sensitive);
        if ($live->wait(new CompositeCancellation($cancellation, new TimeoutCancellation($timeoutSeconds)))) {
            return $live->end();
        }
        return $live->end(timedOut: !$cancellation->isRequested(), cancelled: $cancellation->isRequested());
    }

    /**
     * Starts a process and begins to read it; who started it waits for it and ends it.
     *
     * @param list<string> $argv
     * @param array<string, string> $env
     * @param list<string> $sensitive
     */
    public function open(array $argv, string $cwd, ?string $stdin = null, array $env = [], array $sensitive = []): LiveProcess {
        $process = Process::start($argv, $cwd, $env);
        $stdout = new OutputWindow(max(1, $this->windowBytes), max(1, $this->windowBytes));
        $stderr = new OutputWindow(max(1, $this->windowBytes), max(1, $this->windowBytes));

        $readers = [
            async(static function () use ($process, $stdout): void {
                while (($chunk = $process->getStdout()->read()) !== null) {
                    $stdout->append($chunk);
                }
            }),
            async(static function () use ($process, $stderr): void {
                while (($chunk = $process->getStderr()->read()) !== null) {
                    $stderr->append($chunk);
                }
            }),
            // stdin is fed in its own fiber: a reader that never reads (a FIFO) must not hang us.
            async(static function () use ($process, $stdin): void {
                $input = $process->getStdin();
                try {
                    if ($stdin !== null && $stdin !== '') {
                        $input->write($stdin);
                    }
                    $input->end();
                } catch (StreamException) {
                    // The process stopped reading (exited early or was killed).
                }
            }),
        ];

        return new LiveProcess($process, $stdout, $stderr, $readers, $this->tree, $sensitive);
    }
}
