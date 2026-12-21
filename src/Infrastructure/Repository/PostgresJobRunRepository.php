<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use DateTimeImmutable;
use OpenCCK\Domain\Job\JobRun;
use OpenCCK\Domain\Repository\JobRunRepository;
use UnexpectedValueException;

/** spec: brief/scheduler.md#журнал-запусков-заданий */
final class PostgresJobRunRepository implements JobRunRepository {
    private const COLUMNS = 'id, job_id, number, project_id, extract(epoch FROM started_at)::bigint AS started, extract(epoch FROM finished_at)::bigint AS finished, outcome, tokens, result, run_id, outside';

    public function __construct(private readonly PostgresLink $db) {}

    public function add(int $jobId, int $number, ?int $projectId, DateTimeImmutable $startedAt, string $outcome, int $tokens, string $result, ?int $runId, bool $outside): void {
        $this->db->execute(
            'INSERT INTO job_runs (job_id, number, project_id, started_at, outcome, tokens, result, run_id, outside) VALUES (?, ?, ?, to_timestamp(?), ?, ?, ?, ?, ?)',
            [$jobId, $number, $projectId, $startedAt->getTimestamp(), $outcome, max(0, $tokens), mb_substr($result, 0, JobRun::RESULT_MAX), $runId, $outside],
        );
    }

    public function list(array $jobIds, DateTimeImmutable $from, DateTimeImmutable $to, int $limit): array {
        if ($jobIds === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($jobIds), '?'));
        $found = [];
        foreach ($this->db->execute(
            'SELECT ' . self::COLUMNS . " FROM job_runs WHERE job_id IN ($marks) AND started_at >= to_timestamp(?) AND started_at < to_timestamp(?) ORDER BY started_at DESC, id DESC LIMIT ?",
            [...$jobIds, $from->getTimestamp(), $to->getTimestamp(), max(1, $limit)],
        ) as $row) {
            $found[] = self::run($row);
        }
        return $found;
    }

    public function latest(int $jobId): ?JobRun {
        $row = $this->db->execute('SELECT ' . self::COLUMNS . " FROM job_runs WHERE job_id = ? AND outcome IN ('done', 'silent') ORDER BY started_at DESC, id DESC LIMIT 1", [$jobId])->fetchRow();
        return $row === null ? null : self::run($row);
    }

    public function prune(DateTimeImmutable $before): int {
        $gone = 0;
        foreach ($this->db->execute('DELETE FROM job_runs WHERE started_at < to_timestamp(?) RETURNING id', [$before->getTimestamp()]) as $_) {
            $gone++;
        }
        return $gone;
    }

    public function sources(int $jobId): array {
        $found = [];
        foreach ($this->db->execute('SELECT source_id FROM job_sources WHERE job_id = ? ORDER BY source_id', [$jobId]) as $row) {
            if (isset($row['source_id']) && is_int($row['source_id'])) {
                $found[] = $row['source_id'];
            }
        }
        return $found;
    }

    public function setSources(int $jobId, array $sourceIds): void {
        $this->db->execute('DELETE FROM job_sources WHERE job_id = ?', [$jobId]);
        foreach (array_values(array_unique($sourceIds)) as $source) {
            $this->db->execute('INSERT INTO job_sources (job_id, source_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$jobId, $source]);
        }
    }

    /** @param array<string, mixed> $row */
    private static function run(array $row): JobRun {
        $int = static fn(string $k): int => isset($row[$k]) && is_int($row[$k]) ? $row[$k] : throw new UnexpectedValueException('Malformed job run row: ' . $k);
        $str = static fn(string $k): string => isset($row[$k]) && is_string($row[$k]) ? $row[$k] : throw new UnexpectedValueException('Malformed job run row: ' . $k);
        return new JobRun(
            $int('id'),
            $int('job_id'),
            $int('number'),
            isset($row['project_id']) && is_int($row['project_id']) ? $row['project_id'] : null,
            new DateTimeImmutable('@' . $int('started')),
            new DateTimeImmutable('@' . $int('finished')),
            $str('outcome'),
            $int('tokens'),
            $str('result'),
            isset($row['run_id']) && is_int($row['run_id']) ? $row['run_id'] : null,
            ($row['outside'] ?? false) === true,
        );
    }
}
