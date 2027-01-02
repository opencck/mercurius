<?php

declare(strict_types=1);

namespace OpenCCK\Sandbox;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\Future;
use Amp\TimeoutCancellation;
use OpenCCK\Domain\Agent\SandboxLimits;

use function Amp\async;
use function Mercurius\I18n\t;

/**
 * Commands the executor knows by a key of the application. Such a command is not lost with its call: at its term it may go
 * on in the background, and the answer nobody took — the application was restarted — is kept for a while. What it prints
 * stays here, in the windows of its output: no file of it lies in a folder, so nobody else of a project can read it and no
 * secret is written to the disk.
 *
 * spec: brief/agent-loop.md#фоновые-команды
 * ref: references/hermes-agent/tools/process_registry.py@e96221fa:L62-L67 — a bounded buffer of the output, the term of what
 *      has ended (1800 s) and a cap on their number; there the processes live in the application itself, here in the
 *      container of the sandbox, which a restart of the application does not touch
 */
final class KeptCommands {
    public const KEY = '/^c[0-9]{1,18}-[0-9a-f]{16}$/D';
    /** commands in the background at once, of everybody: the executor's own guard, and the bound of its memory */
    public const TOTAL = 16;
    public const LIFE_MAX = 28_800;
    /** seconds the answer of a call, and the end of a background command nobody has taken, are kept */
    private const ANSWER_TTL = 1800;
    private const ENDED_TTL = 86_400;
    private const ENDED_COUNT = 64;
    private const ENDED_BYTES = 32_000_000;

    private const CALL = 'call';
    private const BACKGROUND = 'background';

    /**
     * @var array<string, array{holder: int, live: LiveProcess, mode: string, stop: DeferredCancellation, reason: ?string, done: Future<CommandResult>, result: ?CommandResult, ended: int}>
     */
    private array $commands = [];
    /** @var DeferredFuture<null> completed when a background command ends */
    private DeferredFuture $ended;
    private readonly int $since;

    public function __construct(private readonly CommandRunner $runner) {
        $this->ended = new DeferredFuture();
        $this->since = time();
    }

    /**
     * Runs a command of a call. The same key again is the same command: its answer, not another run.
     *
     * @param array<string, string> $env
     * @param positive-int $timeoutSeconds how long the call waits
     * @param bool $detach at that term the command goes on in the background instead of being stopped
     * @param positive-int $life seconds a background command may live, from its start
     * @return array<string, int|string|bool>
     * @throws SandboxError
     */
    public function run(string $key, int $holder, SandboxLimits $limits, string $command, string $cwd, array $env, int $timeoutSeconds, bool $detach, int $life, Cancellation $cancellation): array {
        self::check($key);
        $this->prune();
        if (isset($this->commands[$key])) {
            if ($this->commands[$key]['holder'] !== $holder) {
                throw new SandboxError(t('sandbox.kept_commands.bad_key'), 409);
            }
        } else {
            $live = $this->runner->open($holder, $limits, $command, $cwd, null, $env);
            $stop = new DeferredCancellation();
            $life = max($life, $timeoutSeconds + 60);
            /** @var Future<CommandResult> $done */
            $done = async(fn(): CommandResult => $this->supervise($key, $holder, $limits, $live, $stop->getCancellation(), $life));
            $this->commands[$key] = [
                'holder' => $holder, 'live' => $live, 'mode' => self::CALL, 'stop' => $stop, 'reason' => null, 'result' => null, 'ended' => 0,
                'done' => $done,
            ];
        }
        $done = $this->commands[$key]['done'];
        try {
            return $done->await(new CompositeCancellation($cancellation, new TimeoutCancellation($timeoutSeconds)))->toArray();
        } catch (CancelledException) {
            // below
        }
        $entry = $this->of($key, $holder);
        if ($entry === null) {
            throw new SandboxError(t('sandbox.kept_commands.unknown'), 404);
        }
        if (!$cancellation->isRequested() && ($entry['mode'] === self::BACKGROUND || ($detach && $this->inBackground() < self::TOTAL))) {
            $this->toBackground($key);
            [$stdout, $stderr] = $entry['live']->seen();
            return ['exit_code' => 0, 'stdout' => $stdout, 'stderr' => $stderr, 'timed_out' => false, 'cancelled' => false, 'duration_ms' => $entry['live']->durationMs(), 'over_quota' => false, 'detached' => true];
        }
        $this->cut($key, $cancellation->isRequested() ? 'cancelled' : 'timeout');
        return $done->await()->toArray();
    }

    /**
     * What is known of a command; of a running one — what it has printed so far.
     *
     * @param int $wait seconds to wait for its end
     * @param int $bytes how much of the end of each stream is given; 0 — all that is kept
     * @param bool $adopt a command still in its call goes to the background: its call is gone
     * @return array<string, int|string|bool>
     * @throws SandboxError
     */
    public function state(string $key, int $holder, int $wait, int $bytes, bool $adopt): array {
        self::check($key);
        $this->prune();
        $entry = $this->of($key, $holder);
        if ($entry === null) {
            return ['state' => 'unknown', 'since' => $this->since];
        }
        if ($adopt && $entry['result'] === null) {
            $this->toBackground($key);
        }
        if ($wait > 0 && $entry['result'] === null) {
            try {
                $entry['done']->await(new TimeoutCancellation($wait));
            } catch (CancelledException) {
                // still runs
            }
            $entry = $this->of($key, $holder) ?? $entry;
        }
        $result = $entry['result'];
        [$stdout, $stderr] = $result === null ? $entry['live']->seen() : [$result->stdout, $result->stderr];
        return [
            'state' => $result === null ? 'running' : 'ended',
            'since' => $this->since,
            'reason' => $entry['reason'] ?? 'exited',
            'exit_code' => $result->exitCode ?? 0,
            'stdout' => $bytes > 0 ? substr($stdout, -$bytes) : $stdout,
            'stderr' => $bytes > 0 ? substr($stderr, -$bytes) : $stderr,
            'duration_ms' => $result->durationMs ?? $entry['live']->durationMs(),
            'over_quota' => $result->overQuota ?? false,
        ];
    }

    /**
     * The background commands that ended and were not forgotten yet; waits for one when there is none.
     *
     * @return list<array{holder: int, key: string}>
     */
    public function ended(int $wait): array {
        $this->prune();
        $found = $this->endedNow();
        if ($found !== [] || $wait <= 0) {
            return $found;
        }
        try {
            $this->ended->getFuture()->await(new TimeoutCancellation($wait));
        } catch (CancelledException) {
            return [];
        }
        return $this->endedNow();
    }

    /** SIGTERM to the whole session, SIGKILL after the grace period; false — no such command runs. */
    public function stop(string $key, int $holder): bool {
        self::check($key);
        $entry = $this->of($key, $holder);
        if ($entry === null || $entry['result'] !== null) {
            return false;
        }
        $this->cut($key, 'stopped');
        $entry['done']->await();
        return true;
    }

    public function forget(string $key, int $holder): void {
        self::check($key);
        $entry = $this->of($key, $holder);
        if ($entry !== null && $entry['result'] !== null) {
            unset($this->commands[$key]);
        }
    }

    public function stopAll(): void {
        foreach (array_keys($this->commands) as $key) {
            $this->cut($key, 'cancelled');
        }
        Future\awaitAll(array_column($this->commands, 'done'));
    }

    private function supervise(string $key, int $holder, SandboxLimits $limits, LiveProcess $live, Cancellation $stop, int $life): CommandResult {
        $ended = $live->wait(new CompositeCancellation($stop, new TimeoutCancellation($life)));
        $reason = $ended ? 'exited' : $this->commands[$key]['reason'] ?? 'life';
        if ($reason === 'stopped' || $reason === 'life') {
            $live->terminate();
        }
        $result = $live->end(timedOut: $reason === 'timeout', cancelled: $reason === 'cancelled');
        if (($this->commands[$key]['mode'] ?? self::CALL) === self::CALL) {
            $this->runner->release($holder);
        }
        $result = $this->runner->placed($result, $holder, $this->runner->reported($live))->withOverQuota($this->runner->over($holder, $limits));
        if (isset($this->commands[$key])) {
            $this->commands[$key]['result'] = $result;
            $this->commands[$key]['reason'] = $reason;
            $this->commands[$key]['ended'] = time();
            if ($this->commands[$key]['mode'] === self::BACKGROUND) {
                $told = $this->ended;
                $this->ended = new DeferredFuture();
                $told->complete();
            }
        }
        return $result;
    }

    private function toBackground(string $key): void {
        if (isset($this->commands[$key]) && $this->commands[$key]['mode'] === self::CALL && $this->commands[$key]['result'] === null) {
            $this->commands[$key]['mode'] = self::BACKGROUND;
            // the place among the commands of calls is free again: the background has a count of its own
            $this->runner->release($this->commands[$key]['holder']);
        }
    }

    private function cut(string $key, string $reason): void {
        if (isset($this->commands[$key]) && $this->commands[$key]['result'] === null && $this->commands[$key]['reason'] === null) {
            $this->commands[$key]['reason'] = $reason;
            $this->commands[$key]['stop']->cancel();
        }
    }

    /** @return array{holder: int, live: LiveProcess, mode: string, stop: DeferredCancellation, reason: ?string, done: Future<CommandResult>, result: ?CommandResult, ended: int}|null of another holder — none */
    private function of(string $key, int $holder): ?array {
        $entry = $this->commands[$key] ?? null;
        return $entry !== null && $entry['holder'] === $holder ? $entry : null;
    }

    private function inBackground(): int {
        return count(array_filter($this->commands, static fn(array $c): bool => $c['mode'] === self::BACKGROUND && $c['result'] === null));
    }

    /** @return list<array{holder: int, key: string}> */
    private function endedNow(): array {
        $found = [];
        foreach ($this->commands as $key => $c) {
            if ($c['mode'] === self::BACKGROUND && $c['result'] !== null) {
                $found[] = ['holder' => $c['holder'], 'key' => $key];
            }
        }
        return $found;
    }

    /** Drops the ended by their age, then the oldest above the count and the bytes. */
    private function prune(): void {
        $now = time();
        $ended = [];
        foreach ($this->commands as $key => $c) {
            if ($c['result'] === null) {
                continue;
            }
            if ($now - $c['ended'] > ($c['mode'] === self::CALL ? self::ANSWER_TTL : self::ENDED_TTL)) {
                unset($this->commands[$key]);
                continue;
            }
            $ended[$key] = $c['ended'];
        }
        arsort($ended);
        $count = 0;
        $bytes = 0;
        foreach (array_keys($ended) as $key) {
            $result = $this->commands[$key]['result'] ?? null;
            $count++;
            $bytes += strlen($result->stdout ?? '') + strlen($result->stderr ?? '');
            if ($count > self::ENDED_COUNT || $bytes > self::ENDED_BYTES) {
                unset($this->commands[$key]);
            }
        }
    }

    /** @throws SandboxError */
    private static function check(string $key): void {
        if (preg_match(self::KEY, $key) !== 1) {
            throw new SandboxError(t('sandbox.kept_commands.bad_key'), 400);
        }
    }
}
