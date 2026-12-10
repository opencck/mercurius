<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\Postgres\PostgresConnection;
use OpenCCK\Infrastructure\Repository\PostgresAppMessageRepository;
use OpenCCK\Test\Support\AppMessageRepositoryContract;
use OpenCCK\Test\Support\TestDatabase;

/**
 * @group integration
 */
final class PostgresAppMessageRepositoryTest extends AppMessageRepositoryContract {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
        $this->messages = new PostgresAppMessageRepository($this->db);
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }

    public function testTheSchemaRefusesAnUnknownAuthor(): void {
        $this->expectException(\Amp\Sql\SqlQueryError::class);
        $this->db->execute("INSERT INTO app_messages (chat_id, message_id, author, name, text, at) VALUES ('ws:c1', 'm1', 'robot', 'x', 'y', now())");
    }
}
