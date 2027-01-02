<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use DateTimeImmutable;
use OpenCCK\Domain\Ops\CleanupMark;
use OpenCCK\Domain\Repository\CleanupMarkRepository;

final class PostgresCleanupMarkRepository implements CleanupMarkRepository {
    public function __construct(private readonly PostgresLink $db) {}

    private static function at(int $seconds): DateTimeImmutable {
        return (new DateTimeImmutable())->setTimestamp($seconds);
    }

    /** @return list<CleanupMark> */
    public function all(): array {
        $marks = [];
        foreach ($this->db->execute('SELECT name, extract(epoch FROM done_at)::bigint AS done, extract(epoch FROM tried_at)::bigint AS tried, error FROM cleanup_marks ORDER BY name') as $row) {
            [$name, $done, $tried, $error] = [$row['name'] ?? null, $row['done'] ?? null, $row['tried'] ?? null, $row['error'] ?? null];
            if (is_string($name) && is_int($tried)) {
                $marks[] = new CleanupMark($name, is_int($done) ? self::at($done) : null, self::at($tried), is_string($error) ? $error : null);
            }
        }
        return $marks;
    }

    public function done(string $name, DateTimeImmutable $at): void {
        $this->db->execute(
            'INSERT INTO cleanup_marks (name, done_at, tried_at) VALUES (?, to_timestamp(?), to_timestamp(?))
             ON CONFLICT (name) DO UPDATE SET done_at = EXCLUDED.done_at, tried_at = EXCLUDED.tried_at, error = NULL',
            [$name, $at->getTimestamp(), $at->getTimestamp()],
        );
    }

    public function failed(string $name, DateTimeImmutable $at, string $error): void {
        $this->db->execute(
            'INSERT INTO cleanup_marks (name, tried_at, error) VALUES (?, to_timestamp(?), ?)
             ON CONFLICT (name) DO UPDATE SET tried_at = EXCLUDED.tried_at, error = EXCLUDED.error',
            [$name, $at->getTimestamp(), mb_substr($error, 0, 200)],
        );
    }

    public function keepOnly(array $names): int {
        return $this->db->execute(
            'DELETE FROM cleanup_marks WHERE NOT (name = ANY(ARRAY(SELECT jsonb_array_elements_text(?::jsonb))))',
            [json_encode($names, JSON_THROW_ON_ERROR)],
        )->getRowCount() ?? 0;
    }
}
