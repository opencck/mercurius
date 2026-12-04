<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\Postgres\PostgresConnection;
use OpenCCK\Infrastructure\Repository\PostgresAccountLinkRepository;
use OpenCCK\Test\Support\AccountLinkStoreContract;
use OpenCCK\Test\Support\TestDatabase;

/**
 * @group integration
 */
final class PostgresAccountLinkStoreTest extends AccountLinkStoreContract {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
        $this->links = new PostgresAccountLinkRepository($this->db);
        [$this->first] = TestDatabase::conversation($this->db, 'a');
        [$this->second] = TestDatabase::conversation($this->db, 'b');
        $this->salt = bin2hex(random_bytes(6));
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }
}
