<?php

declare(strict_types=1);

namespace OpenCCK\App\Job;

use Closure;
use DateTimeImmutable;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Job\Job;
use OpenCCK\Domain\Job\JobQuestion;
use OpenCCK\Domain\Project\ProjectLevel;
use OpenCCK\Domain\Repository\JobQuestionRepository;
use OpenCCK\Domain\Repository\JobRepository;
use OpenCCK\Domain\Repository\ProjectRepository;
use Psr\Log\LoggerInterface;

use function Mercurius\I18n\t;

/**
 * The questions of jobs: a run of a job asks a person in the place of its report and goes on without waiting; the
 * conversation of that place sees the open question and takes the answer; the job does not run while the question is
 * open; a question past its time closes by itself.
 *
 * spec: brief/scheduler.md#вопрос-задания
 * ref: references/hermes-agent/cron/scheduler.py@e96221fa:L429-L431 — clarify and messaging are off in a cron run: a job
 *      that needs a person ends with the question in its result and the chat goes on from there. Here the question is
 *      kept, so the conversation of the place knows it, and the job waits for it instead of running again.
 */
final class JobQuestions {
    public const TEXT_MAX = 1500;
    public const THEN_MAX = 1000;
    public const ANSWER_MAX = 500;
    public const MINUTES_DEFAULT = 30;
    /** how long the one who answered keeps the tabs of the question: the conversation may close it before it acts */
    public const AFTER_ANSWER = 900;
    private const RESULT_MAX = 1500;

    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $now;
    /** @var array<int, array{job: int, member: int, chat: string, thread: string, until: int}> answered questions whose tabs the one who answered still uses */
    private array $answered = [];
    /** @var (Closure(Job): void)|null told when a question of a job is asked or closed */
    private ?Closure $changed = null;

    /**
     * spec: brief/client-app.md#задания-и-службы-в-приложении — the list of jobs shows a waiting question at once
     *
     * @param Closure(Job): void $changed
     */
    public function useChanged(Closure $changed): void {
        $this->changed = $changed;
    }

    private function told(Job $job): void {
        if ($this->changed !== null) {
            try {
                ($this->changed)($job);
            } catch (\Throwable) {
                // the list of an app is a view
            }
        }
    }

    /** @var (Closure(string, string, list<string>): void)|null takes the mark «handed to a person» off tabs */
    private ?Closure $release = null;

    /**
     * spec: brief/internet.md#вкладки-браузера — when a question closes, its tabs go back to the job
     *
     * @param Closure(string, string, list<string>): void $release the profile, the holder and the names of the tabs
     */
    public function useRelease(Closure $release): void {
        $this->release = $release;
    }

    /**
     * The holders whose tabs a place got by open questions a member may answer: the conversation works in them.
     *
     * spec: brief/scheduler.md#вопрос-задания
     *
     * @return list<string>
     */
    public function handed(Member $member, string $chatId, string $threadId): array {
        $holders = [];
        foreach ($this->questions->openAt($chatId, $threadId) as $question) {
            $job = $question->tabs === [] ? null : $this->jobs->find($question->jobId);
            if ($job !== null && $this->mayAnswer($member, $job)) {
                $holders[] = 'job:' . $job->id;
            }
        }
        // a conversation that closed the question before it acted (a model closes first, then types the code) still
        // works in the tabs for a while
        $now = ($this->now)()->getTimestamp();
        foreach ($this->answered as $id => $kept) {
            if ($kept['until'] < $now) {
                unset($this->answered[$id]);
            } elseif ($kept['member'] === $member->id && $kept['chat'] === $chatId && $kept['thread'] === $threadId) {
                $holders[] = 'job:' . $kept['job'];
            }
        }
        return array_values(array_unique($holders));
    }

    /** @param (Closure(): DateTimeImmutable)|null $now */
    public function __construct(
        private readonly JobQuestionRepository $questions,
        private readonly JobRepository $jobs,
        private readonly Scheduler $scheduler,
        private readonly Messenger $messenger,
        private readonly LoggerInterface $logger,
        private readonly ?ProjectRepository $projects = null,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? static fn(): DateTimeImmutable => new DateTimeImmutable();
    }

    /**
     * Sends the question into the place of the job's report at once (quiet hours and the daily cap do not hold it) and
     * keeps it open.
     *
     * @param int $minutes how long it waits; 0 — without a bound
     * @param array{string, string}|null $image the name and the bytes of a picture sent after the text
     * @param array{profile: string, tabs: list<string>, ids?: list<string>}|null $handed the tabs of the browser handed to the place
     * @return JobQuestion|string the question, or why it was not asked
     */
    public function ask(Job $job, int $run, string $text, string $then, int $minutes, bool $runAfter, ?array $image = null, ?array $handed = null): JobQuestion|string {
        $open = $this->questions->openFor($job->id);
        if ($open !== null) {
            return sprintf(t('job.question.already'), $open->id, mb_substr($open->text, 0, 300));
        }
        $place = $this->scheduler->placeOf($job);
        if ($place === null) {
            return t('job.question.nowhere');
        }
        [$messenger, $chatId, $threadId] = $place;
        $text = SecretMasker::mask(mb_substr(trim($text), 0, self::TEXT_MAX));
        $then = SecretMasker::mask(mb_substr(trim($then), 0, self::THEN_MAX));
        $deadline = $minutes > 0 ? (($this->now)()->modify(sprintf('+%d minutes', $minutes)) ?: null) : null;
        $question = $this->questions->ask($job->id, $run, $messenger, $chatId, $threadId ?? '', $text, $then, $runAfter, $deadline);
        if ($question === null) {
            return t('job.question.not_saved');
        }
        $result = $this->messenger->send(new OutgoingMessage($chatId, $this->message($job, $question) . $this->tabLinks($job, $chatId, $handed['ids'] ?? []), threadId: $threadId));
        if (!$result->success) {
            $this->questions->close($question->id, JobQuestion::WITHDRAWN);
            $this->logger->warning('Job question was not delivered', ['job' => $job->id, 'error' => $result->errorKind?->value]);
            return sprintf(t('job.question.not_sent'), mb_substr(SecretMasker::mask((string) $result->error), 0, 200));
        }
        $this->questions->setMessage($question->id, (string) $result->messageId);
        if ($handed !== null && $handed['tabs'] !== []) {
            $this->questions->setTabs($question->id, $handed['profile'], $handed['tabs']);
        }
        if ($image !== null) {
            $sent = $this->messenger->sendFile($chatId, $image[0], $image[1], null, $threadId);
            if (!$sent->success) {
                $this->logger->info('The picture of a job question was not sent', ['job' => $job->id]);
            }
        }
        $this->logger->info('Job asked a person', ['job' => $job->id, 'question' => $question->id]);
        $this->told($job);
        return $this->questions->find($question->id) ?? $question;
    }

    /**
     * Who may answer: in a project — a member with the level write, the owner of the project, the owner of the agent;
     * a job without a project — its member and the owner of the agent.
     */
    public function mayAnswer(Member $member, Job $job): bool {
        if ($member->isAgentOwner()) {
            return true;
        }
        if ($job->projectId === null) {
            return $job->memberId === $member->id;
        }
        $project = $this->projects?->find($job->projectId);
        return $project?->levelOf($member, $this->projects?->memberLevel($project->id, $member->id))?->atLeast(ProjectLevel::Write) === true;
    }

    /**
     * The open questions of a place for the run of a member who may answer them: the text of a question and what to
     * do with the answer were written by a run of a job and come as data. '' — nothing for this member.
     */
    public function block(Member $member, string $chatId, string $threadId): string {
        $parts = [];
        foreach ($this->questions->openAt($chatId, $threadId) as $question) {
            $job = $this->jobs->find($question->jobId);
            if ($job === null || !$this->mayAnswer($member, $job)) {
                continue;
            }
            $parts[] = UntrustedWrapper::wrap('job #' . $job->id, sprintf(
                t('job.question.block_item'),
                $question->id,
                $job->id,
                $job->title,
                $question->text,
                $question->then === '' ? '—' : $question->then,
                $question->deadline === null ? t('job.question.no_deadline') : $question->deadline->setTimezone($this->scheduler->zoneOf($job))->format('Y-m-d H:i T'),
                mb_substr(trim($job->lastResult ?? ''), 0, self::RESULT_MAX) ?: '—',
            ) . ($question->tabs === [] ? '' : "\n" . sprintf(t('job.question.block_tabs'), implode(', ', $question->tabs), basename($question->profile))));
        }
        return $parts === [] ? '' : t('job.question.block') . "\n" . implode("\n", $parts);
    }

    /**
     * The conversation of the place closes a question with the answer: the job may run again, at once when asked.
     *
     * @return string what came of it, for the model
     */
    public function answered(Member $member, int $id, string $chatId, string $threadId, string $answer, ?bool $runNow): string {
        $question = $this->questions->find($id);
        $job = $question === null ? null : $this->jobs->find($question->jobId);
        if ($question === null || $job === null || !$question->open() || $question->chatId !== $chatId || $question->threadId !== $threadId) {
            return sprintf(t('job.question.no_such'), $id);
        }
        if (!$this->mayAnswer($member, $job)) {
            return t('job.question.not_yours');
        }
        if (!$this->questions->close($id, JobQuestion::ANSWERED, $member->id, SecretMasker::mask(mb_substr(trim($answer), 0, self::ANSWER_MAX)))) {
            return sprintf(t('job.question.no_such'), $id);
        }
        $this->mark($job, $question, t('job.question.mark_answered'));
        if ($question->tabs !== []) {
            $this->answered[$question->id] = ['job' => $job->id, 'member' => $member->id, 'chat' => $chatId, 'thread' => $threadId, 'until' => ($this->now)()->getTimestamp() + self::AFTER_ANSWER];
        }
        $run = $runNow ?? $question->runAfter;
        if ($run && $job->status === Job::ACTIVE && !$job->byEvent() && !$job->byMessage()) {
            $this->scheduler->askNow($job->id);
            return sprintf(t('job.question.closed_run'), $id, $job->id);
        }
        return sprintf(t('job.question.closed'), $id, $job->id);
    }

    /** The open question of a job ends without an answer: withdrawn by hand, or the job paused or cancelled. */
    public function withdraw(int $jobId): ?JobQuestion {
        $question = $this->questions->openFor($jobId);
        $job = $this->jobs->find($jobId);
        if ($question === null || $job === null || !$this->questions->close($question->id, JobQuestion::WITHDRAWN)) {
            return null;
        }
        $this->mark($job, $question, t('job.question.mark_withdrawn'));
        return $question;
    }

    /** Questions past their time close; their messages say nobody answered in time. */
    public function expire(): void {
        foreach ($this->questions->due(($this->now)()) as $question) {
            $job = $this->jobs->find($question->jobId);
            if (!$this->questions->close($question->id, JobQuestion::EXPIRED) || $job === null) {
                continue;
            }
            $this->logger->info('Job question expired', ['job' => $job->id, 'question' => $question->id]);
            $this->mark($job, $question, t('job.question.mark_expired'));
        }
    }

    /** Whether a job waits for an answer: it does not run then. */
    public function waits(int $jobId): ?JobQuestion {
        return $this->questions->openFor($jobId);
    }

    /** @var (Closure(string, ?int, string): ?string)|null the address of a tab for a chat: the chat, the project, the tab */
    private ?Closure $links = null;

    /** @param Closure(string, ?int, string): ?string $links */
    public function useTabLinks(Closure $links): void {
        $this->links = $links;
    }

    /**
     * The way to the tabs handed with the question: a person opens them and acts there. A closed question has none.
     *
     * spec: brief/internet.md#ссылка-на-вкладку
     *
     * @param list<string> $ids
     */
    private function tabLinks(Job $job, string $chatId, array $ids): string {
        $of = $this->links;
        $links = $of === null ? [] : array_filter(array_map(static fn(string $id): ?string => $of($chatId, $job->projectId, $id), $ids));
        return $links === [] ? '' : "\n\n" . t('job.question.tab_links') . "\n" . implode("\n", $links);
    }

    private function message(Job $job, JobQuestion $question): string {
        return sprintf(
            t('job.question.message'),
            $job->id,
            $job->title,
            $question->text,
            $question->deadline === null ? t('job.question.no_deadline') : $question->deadline->setTimezone($this->scheduler->zoneOf($job))->format('Y-m-d H:i T'),
        );
    }

    private function mark(Job $job, JobQuestion $question, string $mark): void {
        $this->told($job);
        if ($question->tabs !== [] && $this->release !== null) {
            try {
                ($this->release)($question->profile, 'job:' . $job->id, $question->tabs);
            } catch (\Throwable $e) {
                $this->logger->info('The tabs of a job question were not released', ['question' => $question->id, 'error' => $e::class]);
            }
        }
        if ($question->messageId === '') {
            return;
        }
        $result = $this->messenger->edit($question->chatId, $question->messageId, $this->message($job, $question) . "\n\n" . $mark);
        if (!$result->success) {
            $this->logger->info('The message of a job question was not marked', ['question' => $question->id]);
        }
    }
}
