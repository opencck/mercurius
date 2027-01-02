<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use DateTimeImmutable;
use OpenCCK\Domain\Job\JobRun;
use OpenCCK\Domain\Repository\JobRunRepository;

final class InMemoryJobRunRepository implements JobRunRepository {
    /** @var list<JobRun> */
    public array $runs = [];
    /** @var array<int, list<int>> */
    private array $sources = [];
    private int $next = 1;

    public function add(int $jobId, int $number, ?int $projectId, DateTimeImmutable $startedAt, string $outcome, int $tokens, string $result, ?int $runId, bool $outside, string $actions = ''): void {
        $this->runs[] = new JobRun($this->next++, $jobId, $number, $projectId, $startedAt, new DateTimeImmutable(), $outcome, max(0, $tokens), mb_substr($result, 0, JobRun::RESULT_MAX), $runId, $outside, $actions);
    }

    public function list(array $jobIds, DateTimeImmutable $from, DateTimeImmutable $to, int $limit): array {
        $found = array_values(array_filter($this->runs, static fn(JobRun $r): bool => in_array($r->jobId, $jobIds, true) && $r->startedAt >= $from && $r->startedAt < $to));
        usort($found, static fn(JobRun $a, JobRun $b): int => [$b->startedAt, $b->id] <=> [$a->startedAt, $a->id]);
        return array_slice($found, 0, max(1, $limit));
    }

    public function latest(int $jobId): ?JobRun {
        $found = null;
        foreach ($this->runs as $run) {
            if ($run->jobId === $jobId && in_array($run->outcome, [JobRun::DONE, JobRun::SILENT], true) && ($found === null || [$run->startedAt, $run->id] > [$found->startedAt, $found->id])) {
                $found = $run;
            }
        }
        return $found;
    }

    /** the tokens of every run of the agent, as a test sets them */
    public int $agentTokens = 0;

    public function last(int $jobId): ?JobRun {
        return array_values(array_filter(array_reverse($this->runs), static fn(JobRun $r): bool => $r->jobId === $jobId))[0] ?? null;
    }

    public function day(array $jobIds, DateTimeImmutable $since): array {
        $found = [];
        foreach ($this->runs as $r) {
            if (in_array($r->jobId, $jobIds, true) && $r->startedAt >= $since) {
                $old = $found[$r->jobId] ?? ['runs' => 0, 'model' => 0, 'tokens' => 0];
                $found[$r->jobId] = ['runs' => $old['runs'] + 1, 'model' => $old['model'] + ($r->runId === null ? 0 : 1), 'tokens' => $old['tokens'] + $r->tokens];
            }
        }
        return $found;
    }

    public function agentTokens(DateTimeImmutable $since): int {
        return $this->agentTokens;
    }

    public function prune(DateTimeImmutable $before): int {
        $kept = array_values(array_filter($this->runs, static fn(JobRun $r): bool => $r->startedAt >= $before));
        $gone = count($this->runs) - count($kept);
        $this->runs = $kept;
        return $gone;
    }

    public function sources(int $jobId): array {
        return $this->sources[$jobId] ?? [];
    }

    public function setSources(int $jobId, array $sourceIds): void {
        $ids = array_values(array_unique($sourceIds));
        sort($ids);
        $this->sources[$jobId] = $ids;
    }
}
