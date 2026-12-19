<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\Postgres\PostgresConnection;
use OpenCCK\Infrastructure\Repository\PostgresAppWindowRepository;
use OpenCCK\Test\Support\AppWindowRepositoryContract;
use OpenCCK\Test\Support\TestDatabase;

/**
 * @group integration
 */
final class PostgresAppWindowRepositoryTest extends AppWindowRepositoryContract {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
        $this->windows = new PostgresAppWindowRepository($this->db);
        $this->member = $this->member();
        $this->other = $this->member();
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }

    private function member(): int {
        $id = $this->db->execute("INSERT INTO members (type, role) VALUES ('human', 'user') RETURNING id")->fetchRow()['id'] ?? null;
        self::assertIsInt($id);
        return $id;
    }
}
