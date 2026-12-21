<?php

declare(strict_types=1);

namespace OpenCCK\App\Job;

use Closure;
use Mercurius\Messenger\IncomingMessage;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Job\Job;
use OpenCCK\Domain\Repository\JobRepository;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;

use function Mercurius\I18n\t;

/**
 * Starts the jobs set to run on a message in a place. A burst of messages is merged into one run; messages of bots
 * (the agent itself, other agents) and edits start nothing; only a member of the agent starts the job unless its setter
 * let anyone; a job starts at most PER_HOUR times an hour.
 *
 * spec: brief/scheduler.md#задание-по-сообщению
 * ref: references/hermes-agent/cron/jobs.py@e96221fa — hermes has no run by a message: its jobs run by the clock or by a
 *      webhook; here a message in the place of the job is the event, merged in a burst as HookReceiver::hold does
 */
final class MessageJobs {
    public const PER_HOUR = 20;
    /** seconds a burst waits for its next message */
    public const WINDOW = 60;
    private const TEXT_MAX = 8_000;
    private const LINE_MAX = 2_000;

    /** @var array<int, array{lines: list<string>, timer: string}> held bursts by job */
    private array $held = [];
    /** @var array<int, list<int>> start times of the last hour by job */
    private array $started = [];

    /** @param Closure(IncomingMessage): ?Member $sender the member who wrote, without admitting a visitor */
    public function __construct(
        private readonly JobRepository $jobs,
        private readonly Scheduler $scheduler,
        private readonly Closure $sender,
        private readonly LoggerInterface $logger,
        private readonly float $window = self::WINDOW,
    ) {}

    public function heard(IncomingMessage $message): void {
        if ($message->fromBot || $message->isEdited || $message->isPrivateChat || trim($message->text) === '') {
            return;
        }
        $jobs = $this->jobs->byMessagePlace($message->messenger, $message->chatId, $message->threadId ?? '');
        if ($jobs === []) {
            return;
        }
        $sender = null;
        $resolved = false;
        foreach ($jobs as $job) {
            $filter = MessageFilter::stored($job->messageFilter);
            if (!$filter->wants($message->text)) {
                continue;
            }
            if ($filter->from === MessageFilter::FROM_MEMBERS) {
                if (!$resolved) {
                    $sender = ($this->sender)($message);
                    $resolved = true;
                }
                if (!self::starts($sender)) {
                    continue;
                }
            }
            $name = $sender->displayName ?? $message->displayName ?? $message->userName ?? $message->userId;
            $this->hold($job->id, sprintf('%s: %s', mb_substr($name, 0, 80), mb_substr(trim($message->text), 0, self::LINE_MAX)));
        }
    }

    /** A member of the agent who may talk to it: active and not a visitor. */
    private static function starts(?Member $sender): bool {
        return $sender !== null && $sender->status === MemberStatus::Active && $sender->role->value !== 'reader';
    }

    private function hold(int $jobId, string $line): void {
        $held = $this->held[$jobId] ?? null;
        if ($held !== null) {
            EventLoop::cancel($held['timer']);
        }
        $lines = [...($held['lines'] ?? []), $line];
        $this->held[$jobId] = ['lines' => $lines, 'timer' => EventLoop::delay($this->window, fn() => $this->flush($jobId))];
    }

    private function flush(int $jobId): void {
        $held = $this->held[$jobId] ?? null;
        unset($this->held[$jobId]);
        $job = $this->jobs->find($jobId);
        if ($held === null || $job === null || $job->status !== Job::ACTIVE || !$job->byMessage()) {
            return;
        }
        $now = time();
        $recent = array_values(array_filter($this->started[$jobId] ?? [], static fn(int $at): bool => $at > $now - 3600));
        if (count($recent) >= self::PER_HOUR) {
            $this->logger->notice('Job by message over its hourly bound', ['job' => $jobId]);
            $this->started[$jobId] = $recent;
            return;
        }
        if (!$this->jobs->claimEvent($jobId)) {
            // the job is running: the burst waits for it
            $this->held[$jobId] = ['lines' => $held['lines'], 'timer' => EventLoop::delay($this->window, fn() => $this->flush($jobId))];
            return;
        }
        $recent[] = $now;
        $this->started[$jobId] = $recent;
        $text = implode("\n", $held['lines']);
        if (mb_strlen($text) > self::TEXT_MAX) {
            $text = mb_substr($text, -self::TEXT_MAX);
        }
        $this->logger->info('A message starts the job', ['job' => $jobId, 'messages' => count($held['lines'])]);
        $this->scheduler->runMessage($job, count($held['lines']) > 1 ? sprintf(t('job.message.merged'), count($held['lines'])) . "\n" . $text : $text);
    }
}
