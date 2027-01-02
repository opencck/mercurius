<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use Amp\Postgres\PostgresConnection;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Infrastructure\Repository\PostgresMachineRepository;
use OpenCCK\Infrastructure\Repository\PostgresMachineWatcherRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * @group integration
 * spec: brief/connections.md#живой-экран-и-звук — the word of the holder is kept and goes with the machine
 */
final class PostgresMachineWatcherRepositoryTest extends AsyncTestCase {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }

    public function testADecisionIsKeptChangedTakenBackAndGoesWithTheMachine(): void {
        [$holder] = TestDatabase::conversation($this->db, 'a');
        [$viewer] = TestDatabase::conversation($this->db, 'b');
        $machines = new PostgresMachineRepository($this->db);
        $watchers = new PostgresMachineWatcherRepository($this->db);
        $m = $machines->add($holder, null, 'desk', Machine::TYPE_MACHINE, 'SHA256:' . bin2hex(random_bytes(32)), 'k', ['os' => 'linux', 'arch' => 'amd64', 'host' => 'h', 'user' => 'u'], Machine::ACTIVE, '1', null);
        self::assertNull($watchers->decision($m->id, $viewer, 'screen'));
        $watchers->decide($m->id, $viewer, 'screen', 'always');
        $watchers->decide($m->id, $viewer, 'screen', 'never');
        $watchers->decide($m->id, $viewer, 'audio', 'always');
        self::assertSame(['never', 'always'], [$watchers->decision($m->id, $viewer, 'screen'), $watchers->decision($m->id, $viewer, 'audio')]);
        self::assertCount(2, $watchers->of($m->id));
        self::assertTrue($watchers->forget($m->id, $viewer, 'screen'));
        self::assertFalse($watchers->forget($m->id, $viewer, 'screen'));
        $machines->setStatus($m->id, Machine::REVOKED);
        self::assertTrue($machines->delete($m->id));
        self::assertSame([], $watchers->of($m->id));
    }
}
