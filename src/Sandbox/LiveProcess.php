<?php

declare(strict_types=1);

namespace OpenCCK\Sandbox;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\Future;
use Amp\Process\Process;
use Amp\TimeoutCancellation;

use function Amp\delay;
use function Amp\Future\await;

/**
 * A command that runs: its output is read into bounded windows from the start, whoever waits for it. Ending it kills its
 * whole session, so background jobs never outlive the command or hold its pipes; every wait afterwards is bounded.
 */
final class LiveProcess {
    /** Seconds to wait for the pipes and the wrapper after the session is killed. */
    private const DRAIN_SECONDS = 2;
    /** seconds between SIGTERM and SIGKILL */
    private const GRACE = 10;

    private ?int $exitCode = null;
    private readonly float $started;

    /**
     * @param list<Future<void>> $readers
     * @param list<string> $sensitive values whose halves at the cut of a long output are hidden
     */
    public function __construct(
        private readonly Process $process,
        private readonly OutputWindow $stdout,
        private readonly OutputWindow $stderr,
        private readonly array $readers,
        private readonly ProcessTree $tree,
        private readonly array $sensitive,
    ) {
        $this->started = microtime(true);
    }

    /** Waits for the end; false — the wait was cut off, the command goes on. */
    public function wait(Cancellation $cancellation): bool {
        try {
            $this->exitCode = $this->process->join($cancellation);
            return true;
        } catch (CancelledException) {
            return false;
        }
    }

    /** Asks the whole session to end and gives it its time. */
    public function terminate(): void {
        $this->tree->killSession($this->process->getPid(), 15);
        for ($waited = 0.0; $waited < self::GRACE && $this->process->isRunning(); $waited += 0.2) {
            delay(0.2);
        }
    }

    /** Ends the command if it still runs, with everything it started, and gives what it printed. */
    public function end(bool $timedOut = false, bool $cancelled = false): CommandResult {
        $exitCode = $this->exitCode ?? 137;
        // Background jobs of the command die with it: state lives in files, not in leftover processes.
        $this->tree->killSession($this->process->getPid());
        try {
            if ($this->process->isRunning()) {
                $code = $this->process->join(new TimeoutCancellation(self::DRAIN_SECONDS));
                $exitCode = $this->exitCode === null ? 137 : $code;
            }
            await($this->readers, new TimeoutCancellation(self::DRAIN_SECONDS));
        } catch (CancelledException) {
            // Something outside the session still holds a pipe: stop reading, keep what we have.
            $this->process->getStdout()->close();
            $this->process->getStderr()->close();
            $this->process->getStdin()->close();
            foreach ($this->readers as $reader) {
                $reader->ignore();
            }
        }
        [$stdout, $stderr] = $this->seen();
        return new CommandResult($exitCode, $stdout, $stderr, $timedOut, $cancelled, $this->durationMs());
    }

    /** @return array{string, string} what it has printed so far */
    public function seen(): array {
        return [$this->stdout->text($this->sensitive), $this->stderr->text($this->sensitive)];
    }

    public function durationMs(): int {
        return (int) round((microtime(true) - $this->started) * 1000.0);
    }
}
