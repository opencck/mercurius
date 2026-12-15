<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\Postgres\PostgresConnection;
use OpenCCK\Infrastructure\Repository\PostgresAppSidebarNodeRepository;
use OpenCCK\Test\Support\AppSidebarNodeRepositoryContract;
use OpenCCK\Test\Support\TestDatabase;

/**
 * @group integration
 */
final class PostgresAppSidebarNodeRepositoryTest extends AppSidebarNodeRepositoryContract {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
        $this->nodes = new PostgresAppSidebarNodeRepository($this->db);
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

    public function testTheNodesGoWithTheirMember(): void {
        $this->nodes->put($this->member, '{}');
        $this->db->execute('DELETE FROM members WHERE id = ?', [$this->member]);
        self::assertNull($this->nodes->get($this->member));
    }
}
