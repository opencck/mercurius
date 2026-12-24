<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use DateTimeImmutable;
use OpenCCK\Domain\Job\Job;
use OpenCCK\Domain\Repository\JobRepository;
use UnexpectedValueException;

final class PostgresJobRepository implements JobRepository {
    private const COLUMNS = "id, member_id, messenger, chat_id, title, prompt, schedule, extract(epoch FROM next_run_at)::bigint AS next, runs, last_result, pending_report, status, hook_secret, watch_url, watch_hash, origin, trusted, thread_id, hook_filter, model_role, project_id, deliver, deliver_chat, deliver_thread, check_command, token_budget, message_filter";

    public function __construct(private readonly PostgresLink $db) {}

    public function create(int $memberId, string $messenger, string $chatId, string $title, string $prompt, string $schedule, ?DateTimeImmutable $nextRunAt, ?string $origin = null, string $threadId = ''): Job {
        $row = $this->db->execute(
            'INSERT INTO jobs (member_id, messenger, chat_id, title, prompt, schedule, next_run_at, origin, thread_id) VALUES (?, ?, ?, ?, ?, ?, to_timestamp(?), ?, ?) RETURNING ' . self::COLUMNS,
            [$memberId, $messenger, $chatId, $title, $prompt, $schedule, $nextRunAt?->getTimestamp(), $origin, $threadId],
        )->fetchRow();
        return self::job($row ?? throw new UnexpectedValueException('Job was not created'));
    }

    public function find(int $id): ?Job {
        $row = $this->db->execute('SELECT ' . self::COLUMNS . ' FROM jobs WHERE id = ?', [$id])->fetchRow();
        return $row === null ? null : self::job($row);
    }

    public function setProject(int $id, ?int $projectId): bool {
        return $this->db->execute('UPDATE jobs SET project_id = ? WHERE id = ?', [$projectId, $id])->getRowCount() > 0;
    }

    public function ofProjects(array $projectIds): array {
        if ($projectIds === []) {
            return [];
        }
        $found = [];
        foreach ($this->db->execute(
            "SELECT " . self::COLUMNS . " FROM jobs WHERE status <> 'done' AND project_id IN (" . implode(',', array_fill(0, count($projectIds), '?')) . ') ORDER BY id DESC LIMIT 50',
            $projectIds,
        ) as $row) {
            $found[] = self::job($row);
        }
        return $found;
    }

    public function finished(?int $memberId, array $projectIds, DateTimeImmutable $since): array {
        $inProjects = $projectIds === [] ? 'false' : 'project_id IN (' . implode(',', array_map('intval', $projectIds)) . ')';
        $found = [];
        foreach ($this->db->execute(
            'SELECT ' . self::COLUMNS . " FROM jobs WHERE status = 'done' AND runs > 0 AND last_run_at >= to_timestamp(?) AND (?::bigint IS NULL OR member_id = ? OR " . $inProjects . ') ORDER BY id DESC LIMIT 20',
            [$since->getTimestamp(), $memberId, $memberId],
        ) as $row) {
            $found[] = self::job($row);
        }
        return $found;
    }

    public function list(?int $memberId): array {
        $found = [];
        foreach ($this->db->execute(
            "SELECT " . self::COLUMNS . " FROM jobs WHERE status <> 'done' AND (?::bigint IS NULL OR member_id = ?) ORDER BY id DESC LIMIT 50",
            [$memberId, $memberId],
        ) as $row) {
            $found[] = self::job($row);
        }
        return $found;
    }

    public function due(DateTimeImmutable $now, int $limit): array {
        $found = [];
        foreach ($this->db->execute(
            "SELECT " . self::COLUMNS . " FROM jobs WHERE status = 'active' AND NOT running AND next_run_at <= to_timestamp(?) ORDER BY next_run_at LIMIT ?",
            [$now->getTimestamp(), $limit],
        ) as $row) {
            $found[] = self::job($row);
        }
        return $found;
    }

    public function claim(int $id, DateTimeImmutable $now, ?DateTimeImmutable $next): bool {
        return $this->db->execute(
            "UPDATE jobs SET running = true, last_run_at = now(), next_run_at = to_timestamp(?), runs = runs + 1
             WHERE id = ? AND status = 'active' AND NOT running AND next_run_at <= to_timestamp(?) RETURNING id",
            [$next?->getTimestamp(), $id, $now->getTimestamp()],
        )->fetchRow() !== null;
    }

    public function finish(int $id, string $result, ?string $pendingReport): void {
        $this->db->execute(
            "UPDATE jobs SET running = false, last_result = ?, pending_report = ?, status = CASE WHEN next_run_at IS NULL AND schedule NOT IN ('event', 'message') THEN 'done' ELSE status END WHERE id = ?",
            [$result, $pendingReport, $id],
        );
    }

    public function pendingReports(): array {
        $found = [];
        foreach ($this->db->query('SELECT ' . self::COLUMNS . ' FROM jobs WHERE pending_report IS NOT NULL ORDER BY id') as $row) {
            $found[] = self::job($row);
        }
        return $found;
    }

    public function clearPending(int $id): void {
        $this->db->execute('UPDATE jobs SET pending_report = NULL WHERE id = ?', [$id]);
    }

    public function holdReport(int $id, string $report): void {
        $this->db->execute('UPDATE jobs SET pending_report = ? WHERE id = ?', [$report, $id]);
    }

    public function noteResult(int $id, string $line): void {
        $this->db->execute("UPDATE jobs SET last_result = left(coalesce(last_result, '') || E'\n' || ?, 4000) WHERE id = ?", [$line, $id]);
    }

    public function setStatus(int $id, string $status): bool {
        return $this->db->execute('UPDATE jobs SET status = ? WHERE id = ? RETURNING id', [$status, $id])->fetchRow() !== null;
    }

    public function setNext(int $id, ?DateTimeImmutable $next): bool {
        return $this->db->execute('UPDATE jobs SET next_run_at = to_timestamp(?) WHERE id = ? RETURNING id', [$next?->getTimestamp(), $id])->fetchRow() !== null;
    }

    public function rewrite(int $id, string $title, string $prompt, ?string $origin): bool {
        return $this->db->execute(
            'UPDATE jobs SET title = ?, prompt = ?, origin = COALESCE(?, origin), trusted = CASE WHEN ?::text IS NULL THEN trusted ELSE false END WHERE id = ? RETURNING id',
            [$title, $prompt, $origin, $origin, $id],
        )->fetchRow() !== null;
    }

    public function setSchedule(int $id, string $schedule, ?DateTimeImmutable $next): bool {
        return $this->db->execute('UPDATE jobs SET schedule = ?, next_run_at = to_timestamp(?) WHERE id = ? RETURNING id', [$schedule, $next?->getTimestamp(), $id])->fetchRow() !== null;
    }

    public function resetRunning(): int {
        $count = 0;
        foreach ($this->db->query('UPDATE jobs SET running = false WHERE running RETURNING id') as $row) {
            $count++;
        }
        return $count;
    }

    public function bindHook(int $id, ?string $secret): bool {
        return $this->db->execute("UPDATE jobs SET hook_secret = ? WHERE id = ? AND schedule = 'event' RETURNING id", [$secret, $id])->fetchRow() !== null;
    }

    public function claimEvent(int $id): bool {
        return $this->db->execute(
            "UPDATE jobs SET running = true, last_run_at = now(), runs = runs + 1
             WHERE id = ? AND schedule IN ('event', 'message') AND status = 'active' AND NOT running RETURNING id",
            [$id],
        )->fetchRow() !== null;
    }

    public function release(int $id): void {
        $this->db->execute('UPDATE jobs SET running = false, runs = greatest(runs - 1, 0) WHERE id = ? AND running', [$id]);
    }

    public function recordDelivery(int $jobId, string $deliveryId): bool {
        // Deliveries are kept 90 days: a GitHub delivery is known by its body, and a replay must stay a repeat.
        $this->db->execute("DELETE FROM hook_deliveries WHERE job_id = ? AND received_at < now() - interval '90 days'", [$jobId]);
        return $this->db->execute(
            'INSERT INTO hook_deliveries (job_id, delivery_id) VALUES (?, ?) ON CONFLICT DO NOTHING RETURNING job_id',
            [$jobId, $deliveryId],
        )->fetchRow() !== null;
    }

    public function setWatch(int $id, ?string $url): bool {
        return $this->db->execute('UPDATE jobs SET watch_url = ?, watch_hash = NULL WHERE id = ? RETURNING id', [$url, $id])->fetchRow() !== null;
    }

    public function setHookFilter(int $id, string $filter): bool {
        return $this->db->execute('UPDATE jobs SET hook_filter = ? WHERE id = ? RETURNING id', [$filter, $id])->fetchRow() !== null;
    }

    public function setDelivery(int $id, string $deliver, string $chat, string $thread): bool {
        return $this->db->execute('UPDATE jobs SET deliver = ?, deliver_chat = ?, deliver_thread = ? WHERE id = ? RETURNING id', [$deliver, $chat, $thread, $id])->fetchRow() !== null;
    }

    public function setRunOptions(int $id, string $check, int $tokenBudget): bool {
        return $this->db->execute('UPDATE jobs SET check_command = ?, token_budget = ? WHERE id = ? RETURNING id', [$check, max(0, $tokenBudget), $id])->fetchRow() !== null;
    }

    public function setMessageFilter(int $id, string $filter): bool {
        return $this->db->execute('UPDATE jobs SET message_filter = ? WHERE id = ? RETURNING id', [$filter, $id])->fetchRow() !== null;
    }

    public function byMessagePlace(string $messenger, string $chatId, string $threadId): array {
        $found = [];
        foreach ($this->db->execute(
            "SELECT " . self::COLUMNS . " FROM jobs WHERE schedule = 'message' AND status = 'active' AND messenger = ? AND chat_id = ? AND thread_id = ? ORDER BY id LIMIT 20",
            [$messenger, $chatId, $threadId],
        ) as $row) {
            $found[] = self::job($row);
        }
        return $found;
    }

    public function setModelRole(int $id, string $role): bool {
        return $this->db->execute('UPDATE jobs SET model_role = ? WHERE id = ? RETURNING id', [$role, $id])->fetchRow() !== null;
    }

    public function setTrusted(int $id, bool $trusted): bool {
        return $this->db->execute('UPDATE jobs SET trusted = ? WHERE id = ? RETURNING id', [$trusted, $id])->fetchRow() !== null;
    }

    public function setWatchHash(int $id, string $hash): void {
        $this->db->execute('UPDATE jobs SET watch_hash = ? WHERE id = ?', [$hash, $id]);
    }

    public function deliveriesSince(int $jobId, DateTimeImmutable $since): int {
        $row = $this->db->execute('SELECT count(*) AS n FROM hook_deliveries WHERE job_id = ? AND received_at >= to_timestamp(?)', [$jobId, $since->getTimestamp()])->fetchRow();
        return isset($row['n']) && is_int($row['n']) ? $row['n'] : 0;
    }

    /** @param array<string, mixed> $row */
    private static function job(array $row): Job {
        $int = static fn(string $k): int => isset($row[$k]) && is_int($row[$k]) ? $row[$k] : throw new UnexpectedValueException('Malformed job row: ' . $k);
        $str = static fn(string $k): string => isset($row[$k]) && is_string($row[$k]) ? $row[$k] : throw new UnexpectedValueException('Malformed job row: ' . $k);
        $opt = static fn(string $k): ?string => isset($row[$k]) && is_string($row[$k]) ? $row[$k] : null;
        $next = isset($row['next']) && is_int($row['next']) ? new DateTimeImmutable('@' . $row['next']) : null;
        return new Job($int('id'), $int('member_id'), $str('messenger'), $str('chat_id'), $str('title'), $str('prompt'), $str('schedule'), $next, $int('runs'), $opt('last_result'), $opt('pending_report'), $str('status'), $opt('hook_secret'), $opt('watch_url'), $opt('watch_hash'), $opt('origin'), ($row['trusted'] ?? false) === true, $str('thread_id'), $str('hook_filter'), $str('model_role'), isset($row['project_id']) && is_int($row['project_id']) ? $row['project_id'] : null, $str('deliver'), $str('deliver_chat'), $str('deliver_thread'), $str('check_command'), $int('token_budget'), $str('message_filter'));
    }
}
