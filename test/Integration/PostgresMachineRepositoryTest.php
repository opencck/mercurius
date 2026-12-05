<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\Postgres\PostgresConnection;
use OpenCCK\Infrastructure\Repository\PostgresMachineRepository;
use OpenCCK\Test\Support\MachineRepositoryContract;
use OpenCCK\Test\Support\TestDatabase;
use PHPUnit\Framework\Assert;

/**
 * @group integration
 */
final class PostgresMachineRepositoryTest extends MachineRepositoryContract {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
        $this->machines = new PostgresMachineRepository($this->db);
        [$this->first] = TestDatabase::conversation($this->db, 'a');
        [$this->second] = TestDatabase::conversation($this->db, 'b');
        $this->salt = bin2hex(random_bytes(6));
        $row = $this->db->execute('INSERT INTO projects (name) VALUES (?) RETURNING id', ['machines-' . $this->salt])->fetchRow();
        $project = $row['id'] ?? null;
        Assert::assertIsInt($project);
        $this->project = $project;
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }
}
