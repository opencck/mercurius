<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\Postgres\PostgresConnection;
use OpenCCK\Domain\Git\CommitAuthor;
use OpenCCK\Infrastructure\Repository\PostgresGitPersonRepository;
use OpenCCK\Test\Support\GitPersonRepositoryContract;
use OpenCCK\Test\Support\TestDatabase;

/**
 * @group integration
 */
final class PostgresGitPersonRepositoryTest extends GitPersonRepositoryContract {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
        $this->people = new PostgresGitPersonRepository($this->db);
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

    public function testAnAuthorGoesWithTheirMember(): void {
        $this->people->saveAuthor($this->member, CommitAuthor::of('Ann', 'ann@x.test'));
        $this->db->execute('DELETE FROM members WHERE id = ?', [$this->member]);
        self::assertNull($this->people->author($this->member));
    }
}
