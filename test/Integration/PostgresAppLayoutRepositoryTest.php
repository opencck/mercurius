<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\Postgres\PostgresConnection;
use OpenCCK\Infrastructure\Repository\PostgresAppLayoutRepository;
use OpenCCK\Test\Support\AppLayoutRepositoryContract;
use OpenCCK\Test\Support\TestDatabase;

/**
 * @group integration
 */
final class PostgresAppLayoutRepositoryTest extends AppLayoutRepositoryContract {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
        $this->layouts = new PostgresAppLayoutRepository($this->db);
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

    public function testALayoutGoesWithItsMember(): void {
        $this->layouts->put($this->member, 0, 'x', 1);
        $this->db->execute('DELETE FROM members WHERE id = ?', [$this->member]);
        self::assertNull($this->layouts->get($this->member, 0));
    }
}
