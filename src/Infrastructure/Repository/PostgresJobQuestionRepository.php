<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use Amp\Sql\SqlException;
use DateTimeImmutable;
use OpenCCK\Domain\Job\JobQuestion;
use OpenCCK\Domain\Repository\JobQuestionRepository;
use UnexpectedValueException;

/** spec: brief/scheduler.md#вопрос-задания */
final class PostgresJobQuestionRepository implements JobQuestionRepository {
    private const COLUMNS = 'id, job_id, run_number, messenger, chat_id, thread_id, message_id, text, then_text, run_after, extract(epoch FROM deadline)::bigint AS deadline_at, status, answered_by, answer, extract(epoch FROM created_at)::bigint AS created, profile, tabs';

    public function __construct(private readonly PostgresLink $db) {}

    public function ask(int $jobId, int $runNumber, string $messenger, string $chatId, string $threadId, string $text, string $then, bool $runAfter, ?DateTimeImmutable $deadline): ?JobQuestion {
        try {
            $row = $this->db->execute(
                'INSERT INTO job_questions (job_id, run_number, messenger, chat_id, thread_id, text, then_text, run_after, deadline) VALUES (?, ?, ?, ?, ?, ?, ?, ?, to_timestamp(?)) ON CONFLICT DO NOTHING RETURNING ' . self::COLUMNS,
                [$jobId, $runNumber, $messenger, $chatId, $threadId, $text, $then, $runAfter, $deadline?->getTimestamp()],
            )->fetchRow();
        } catch (SqlException) {
            return null;
        }
        return $row === null ? null : self::question($row);
    }

    public function setTabs(int $id, string $profile, array $tabs): void {
        $this->db->execute('UPDATE job_questions SET profile = ?, tabs = ? WHERE id = ?', [$profile, implode(',', $tabs), $id]);
    }

    public function setMessage(int $id, string $messageId): void {
        $this->db->execute('UPDATE job_questions SET message_id = ? WHERE id = ?', [$messageId, $id]);
    }

    public function find(int $id): ?JobQuestion {
        $row = $this->db->execute('SELECT ' . self::COLUMNS . ' FROM job_questions WHERE id = ?', [$id])->fetchRow();
        return $row === null ? null : self::question($row);
    }

    public function openFor(int $jobId): ?JobQuestion {
        $row = $this->db->execute("SELECT " . self::COLUMNS . " FROM job_questions WHERE job_id = ? AND status = 'open'", [$jobId])->fetchRow();
        return $row === null ? null : self::question($row);
    }

    public function openAt(string $chatId, string $threadId): array {
        $found = [];
        foreach ($this->db->execute("SELECT " . self::COLUMNS . " FROM job_questions WHERE chat_id = ? AND thread_id = ? AND status = 'open' ORDER BY id LIMIT 10", [$chatId, $threadId]) as $row) {
            $found[] = self::question($row);
        }
        return $found;
    }

    public function due(DateTimeImmutable $now): array {
        $found = [];
        foreach ($this->db->execute("SELECT " . self::COLUMNS . " FROM job_questions WHERE status = 'open' AND deadline IS NOT NULL AND deadline <= to_timestamp(?) ORDER BY id LIMIT 50", [$now->getTimestamp()]) as $row) {
            $found[] = self::question($row);
        }
        return $found;
    }

    public function close(int $id, string $status, ?int $answeredBy = null, string $answer = ''): bool {
        return $this->db->execute(
            "UPDATE job_questions SET status = ?, answered_by = ?, answer = ?, closed_at = now() WHERE id = ? AND status = 'open' RETURNING id",
            [$status, $answeredBy, $answer, $id],
        )->fetchRow() !== null;
    }

    /** @param array<string, mixed> $row */
    private static function question(array $row): JobQuestion {
        $int = static fn(string $k): int => isset($row[$k]) && is_int($row[$k]) ? $row[$k] : throw new UnexpectedValueException('Malformed job question row: ' . $k);
        $str = static fn(string $k): string => isset($row[$k]) && is_string($row[$k]) ? $row[$k] : throw new UnexpectedValueException('Malformed job question row: ' . $k);
        $at = static fn(string $k): ?DateTimeImmutable => isset($row[$k]) && is_int($row[$k]) ? new DateTimeImmutable('@' . $row[$k]) : null;
        return new JobQuestion(
            $int('id'),
            $int('job_id'),
            $int('run_number'),
            $str('messenger'),
            $str('chat_id'),
            $str('thread_id'),
            $str('message_id'),
            $str('text'),
            $str('then_text'),
            ($row['run_after'] ?? false) === true,
            $at('deadline_at'),
            $str('status'),
            isset($row['answered_by']) && is_int($row['answered_by']) ? $row['answered_by'] : null,
            $str('answer'),
            $at('created'),
            $str('profile'),
            array_values(array_filter(explode(',', $str('tabs')), static fn(string $t): bool => $t !== '')),
        );
    }
}
