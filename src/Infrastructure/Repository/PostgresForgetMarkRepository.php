<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\ForgetMarkRepository;

final class PostgresForgetMarkRepository implements ForgetMarkRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function mark(string $scope): void {
        $this->db->execute(
            'INSERT INTO memory_forget_marks (scope, message_id) SELECT ?, COALESCE(max(id), 0) FROM messages
             ON CONFLICT (scope) DO UPDATE SET message_id = excluded.message_id, at = now()',
            [$scope],
        );
    }

    public function last(array $scopes): int {
        $last = $this->db->execute('SELECT max(message_id) AS last FROM memory_forget_marks WHERE scope = ANY(?::text[])', [$scopes])->fetchRow()['last'] ?? null;
        return is_int($last) ? $last : 0;
    }
}
