<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\Postgres\PostgresConnection;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Infrastructure\Repository\PostgresMachineNetRepository;
use OpenCCK\Infrastructure\Repository\PostgresMachineRepository;
use OpenCCK\Test\Support\MachineNetRepositoryContract;
use OpenCCK\Test\Support\TestDatabase;

/**
 * @group integration
 */
final class PostgresMachineNetRepositoryTest extends MachineNetRepositoryContract {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
        $this->net = new PostgresMachineNetRepository($this->db);
        [$this->principal] = TestDatabase::conversation($this->db, 'net');
        $machines = new PostgresMachineRepository($this->db);
        $add = fn(string $name): int => $machines->add($this->principal, null, $name . bin2hex(random_bytes(4)), Machine::ROLE_MACHINE, 'SHA256:' . bin2hex(random_bytes(32)), 'k', ['os' => 'linux', 'arch' => 'amd64', 'host' => 'box', 'user' => 'u'], Machine::ACTIVE, 'chat-1', null)->id;
        $this->machine = $add('desk');
        $this->other = $add('box');
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }
}
