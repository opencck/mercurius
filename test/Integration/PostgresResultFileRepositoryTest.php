<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\Postgres\PostgresConnection;
use OpenCCK\Infrastructure\Repository\PostgresResultFileRepository;
use OpenCCK\Test\Support\ResultFileRepositoryContract;
use OpenCCK\Test\Support\TestDatabase;

/** @group integration */
final class PostgresResultFileRepositoryTest extends ResultFileRepositoryContract {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
        [$this->holder] = TestDatabase::conversation($this->db, 'results-' . bin2hex(random_bytes(4)));
        $this->files = new PostgresResultFileRepository($this->db);
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }
}
