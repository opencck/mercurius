<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use Amp\Postgres\PostgresConnection;
use OpenCCK\Domain\Agent\BackgroundCommand;
use OpenCCK\Infrastructure\Repository\PostgresBackgroundCommandRepository;
use OpenCCK\Infrastructure\Repository\PostgresRunRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * spec: brief/agent-loop.md#фоновые-команды
 *
 * @group integration
 */
final class PostgresBackgroundCommandRepositoryTest extends AsyncTestCase {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }

    public function testACommandIsSavedOnceClosedOnceAndDeliveredOnce(): void {
        [$member, $conversation] = TestDatabase::conversation($this->db);
        $run = (new PostgresRunRepository($this->db))->start($conversation, $member, 'm', new \OpenCCK\Domain\Agent\RunLimits(5, 1000, 60, 30));
        self::assertNotNull($run);
        $rows = new PostgresBackgroundCommandRepository($this->db);
        $key = 'c' . $run->id . '-0123456789abcdef';
        $made = $rows->add('member:' . $member, $member, $member, $conversation, $run->id, 'call-1', $key, 'h', true, 1, 3600, 52);

        self::assertSame($made->id, $rows->add('member:' . $member, $member, $member, $conversation, $run->id, 'call-1', $key, 'h', true, 1, 3600, 52)->id);
        self::assertEqualsWithDelta(52, $made->seconds(), 3);
        self::assertSame([BackgroundCommand::RUNNING, null, false, true, 1], [$made->state, $made->exitCode, $made->delivered, $made->wakes, $made->depth]);
        self::assertContains($made->id, array_map(static fn(BackgroundCommand $c): int => $c->id, $rows->running()));
        self::assertSame($made->id, $rows->of('member:' . $member, 5)[0]->id ?? null);

        self::assertTrue($rows->end($made->id, BackgroundCommand::ENDED, 'exited', 3, '.mercurius/results/a.txt'));
        self::assertFalse($rows->end($made->id, BackgroundCommand::LOST, 'lost', null, null), 'closed once');
        $ended = $rows->find($made->id);
        self::assertSame(['exited', 3, '.mercurius/results/a.txt'], [$ended?->reason, $ended?->exitCode, $ended?->resultPath]);
        self::assertContains($made->id, array_map(static fn(BackgroundCommand $c): int => $c->id, $rows->undelivered()));

        self::assertNull($ended?->machineId);
        $far = $rows->add('member:' . $member, $member, $member, $conversation, $run->id, 'call-2', str_repeat('a', 24) . sprintf('%08x', $run->id), 'h', true, 0, 60, 0, 7);
        self::assertSame(7, $rows->find($far->id)?->machineId, 'a command of a machine');
        self::assertTrue($rows->end($far->id, BackgroundCommand::STOPPED, 'revoked', null, null));

        self::assertSame(0, $rows->depthOf($run->id));
        $rows->delivered($made->id, $run->id);
        $rows->delivered($made->id, null);
        self::assertSame(2, $rows->depthOf($run->id), 'the first word of it stays');
        self::assertTrue($rows->byKey($key)?->delivered);
        $rows->prune(1);
        self::assertNotNull($rows->find($made->id));
        $rows->prune(0);
        self::assertNull($rows->find($made->id));
    }
}
