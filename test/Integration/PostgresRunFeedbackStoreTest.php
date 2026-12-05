<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\Postgres\PostgresConnection;
use OpenCCK\Infrastructure\Repository\PostgresRunFeedbackRepository;
use OpenCCK\Test\Support\RunFeedbackStoreContract;
use OpenCCK\Test\Support\TestDatabase;

/**
 * @group integration
 */
final class PostgresRunFeedbackStoreTest extends RunFeedbackStoreContract {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
        $this->feedback = new PostgresRunFeedbackRepository($this->db);
        [$first, $conversation] = TestDatabase::conversation($this->db, 'fb-' . bin2hex(random_bytes(4)));
        [$second] = TestDatabase::conversation($this->db, 'fb-' . bin2hex(random_bytes(4)));
        $this->people = [$first, $second];
        $this->runs = [$this->newRun($conversation, $first), $this->newRun($conversation, $first)];
    }

    private function newRun(int $conversation, int $principal): int {
        $row = $this->db->execute(
            "INSERT INTO runs (conversation_id, principal_id, model, status, max_turns, token_budget, run_timeout, tool_timeout)
             VALUES (?, ?, 'm', 'done', 1, 1, 1, 1) RETURNING id",
            [$conversation, $principal],
        )->fetchRow();
        $id = $row['id'] ?? null;
        self::assertIsInt($id);
        return $id;
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }
}
