<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use DateTimeImmutable;
use OpenCCK\Domain\Repository\RunFeedbackRepository;

/** spec: brief/channels.md#slack-ответ-статус-и-стрим */
final class PostgresRunFeedbackRepository implements RunFeedbackRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function record(int $runId, int $principalId, bool $up, DateTimeImmutable $at): void {
        $this->db->execute(
            'INSERT INTO run_feedback (run_id, principal_id, up, at) VALUES (?, ?, ?, ?)
             ON CONFLICT (run_id, principal_id) DO UPDATE SET up = EXCLUDED.up, at = EXCLUDED.at',
            [$runId, $principalId, $up, $at->format(DATE_ATOM)],
        );
    }

    public function summary(DateTimeImmutable $since): array {
        $row = $this->db->execute(
            'SELECT count(*) FILTER (WHERE up) AS up, count(*) FILTER (WHERE NOT up) AS down FROM run_feedback WHERE at >= ?',
            [$since->format(DATE_ATOM)],
        )->fetchRow();
        $up = $row['up'] ?? 0;
        $down = $row['down'] ?? 0;
        return ['up' => is_int($up) ? $up : 0, 'down' => is_int($down) ? $down : 0];
    }

    public function downs(DateTimeImmutable $since, int $limit): array {
        $found = [];
        foreach ($this->db->execute(
            'SELECT run_id, extract(epoch FROM at)::bigint AS at FROM run_feedback WHERE NOT up AND at >= ? ORDER BY at DESC, run_id DESC LIMIT ?',
            [$since->format(DATE_ATOM), $limit],
        ) as $row) {
            $run = $row['run_id'] ?? null;
            $at = $row['at'] ?? null;
            if (is_int($run) && is_int($at)) {
                $found[] = ['run' => $run, 'at' => (new DateTimeImmutable())->setTimestamp($at)];
            }
        }
        return $found;
    }
}
