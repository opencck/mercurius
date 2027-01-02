<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Closure;
use DateTimeImmutable;
use OpenCCK\Domain\Ops\CleanupMark;
use OpenCCK\Domain\Repository\CleanupMarkRepository;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use Throwable;

/**
 * Works of maintenance that go once a day by their marks in the base, not by a timer from the start: an agent restarted
 * every day never came to a timer of a day, and a work started soon after each start went many times a day.
 *
 * spec: brief/operations.md#суточные-чистки
 * ref: references/hermes-agent/hermes_state_maintenance.py@e96221fa:L484-L524 (maybe_auto_prune_and_vacuum) — the time of the
 *      last run in the base, no more often than once in an interval; here the mark is put only on success and keeps the
 *      failure, and the interval is asked each hour, not only at the start
 */
final class DailyCleanup {
    public const PERIOD = 86_400;
    /** a mark older than this is overdue for doctor */
    public const OVERDUE = 2 * self::PERIOD;
    /** the first check after a start: the agent is up by then */
    public const FIRST_AFTER = 420;
    private const CHECK_EVERY = 3600;

    /** @var array<string, Closure(): void> */
    private array $works = [];
    private bool $passing = false;
    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $now;

    /** @param (Closure(): DateTimeImmutable)|null $now */
    public function __construct(
        private readonly CleanupMarkRepository $marks,
        private readonly LoggerInterface $logger,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? static fn(): DateTimeImmutable => new DateTimeImmutable();
    }

    /** @param Closure(): void $work throws when it failed: it is tried again at the next check */
    public function add(string $name, Closure $work): void {
        if (preg_match('/^[a-z_]{1,40}$/', $name) !== 1 || isset($this->works[$name])) {
            throw new \InvalidArgumentException('a daily cleanup needs a name of its own: ' . $name);
        }
        $this->works[$name] = $work;
    }

    public function start(): void {
        EventLoop::unreference(EventLoop::delay(self::FIRST_AFTER, function (): void {
            try {
                $this->marks->keepOnly(array_keys($this->works));
            } catch (Throwable $e) {
                $this->logger->warning('The marks of cleanups were not read', ['error' => $e::class]);
            }
            $this->pass();
        }));
        EventLoop::unreference(EventLoop::repeat(self::CHECK_EVERY, function (): void {
            $this->pass();
        }));
    }

    /** Does what is due, one after another; returns how many succeeded. */
    public function pass(): int {
        if ($this->passing) {
            return 0;
        }
        $this->passing = true;
        try {
            $done = [];
            foreach ($this->marks->all() as $mark) {
                $done[$mark->name] = $mark->doneAt?->getTimestamp();
            }
            $count = 0;
            foreach ($this->works as $name => $work) {
                $last = $done[$name] ?? null;
                if ($last !== null && ($this->now)()->getTimestamp() - $last < self::PERIOD) {
                    continue;
                }
                $started = hrtime(true);
                try {
                    $work();
                    $this->marks->done($name, ($this->now)());
                    $count++;
                    $this->logger->info('A daily cleanup is done', ['work' => $name, 'ms' => (int) ((hrtime(true) - $started) / 1_000_000)]);
                } catch (Throwable $e) {
                    $this->logger->warning('A daily cleanup failed', ['work' => $name, 'error' => $e::class]);
                    $this->marks->failed($name, ($this->now)(), $e::class);
                }
            }
            return $count;
        } catch (Throwable $e) {
            // the base is away: nothing goes blindly, the next check tries again
            $this->logger->warning('The daily cleanups were not checked', ['error' => $e::class]);
            return 0;
        } finally {
            $this->passing = false;
        }
    }

    /**
     * The works that have not succeeded for too long.
     *
     * @param list<CleanupMark> $marks
     * @return list<CleanupMark>
     */
    public static function overdue(array $marks, DateTimeImmutable $now): array {
        return array_values(array_filter($marks, static fn(CleanupMark $m): bool => $m->doneAt === null || $now->getTimestamp() - $m->doneAt->getTimestamp() > self::OVERDUE));
    }
}
