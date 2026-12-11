<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\Postgres\PostgresConnection;
use DateTimeImmutable;
use OpenCCK\Infrastructure\Repository\PostgresAppChatMarkRepository;
use OpenCCK\Test\Support\AppChatMarkRepositoryContract;
use OpenCCK\Test\Support\TestDatabase;

/**
 * @group integration
 */
final class PostgresAppChatMarkRepositoryTest extends AppChatMarkRepositoryContract {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
        $this->marks = new PostgresAppChatMarkRepository($this->db);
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

    public function testMarksGoWithTheirMember(): void {
        $this->marks->read($this->member, 'ws:c1', new DateTimeImmutable());
        $this->db->execute('DELETE FROM members WHERE id = ?', [$this->member]);
        self::assertSame([], $this->marks->of($this->member));
    }
}
