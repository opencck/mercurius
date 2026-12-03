<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Infrastructure\Repository\PostgresAgentPostRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * spec: brief/network.md#сообщения-агента-в-места — a message number is taken once, settled, freed when it went nowhere
 *
 * @group integration
 */
final class PostgresAgentPostRepositoryTest extends AsyncTestCase {
    public function testClaimSettleRelease(): void {
        $db = TestDatabase::connect();
        $posts = new PostgresAgentPostRepository($db);
        $agent = $db->execute("INSERT INTO principals (kind, role, display_name) VALUES ('agent', 'user', 'p-peer') RETURNING id")->fetchRow()['id'] ?? null;
        self::assertIsInt($agent);

        self::assertTrue($posts->claim($agent, 'm1', 'post'));
        self::assertFalse($posts->claim($agent, 'm1', 'post'), 'the number is taken once');
        self::assertSame(['kind' => 'post', 'place' => '', 'taskId' => null], $posts->find($agent, 'm1'));
        $posts->settle($agent, 'm1', '-100/7,-200', 'task-1');
        self::assertSame(['kind' => 'post', 'place' => '-100/7,-200', 'taskId' => 'task-1'], $posts->find($agent, 'm1'));
        $posts->release($agent, 'm1');
        self::assertNull($posts->find($agent, 'm1'));
        self::assertTrue($posts->claim($agent, 'm1', 'ask'));
        $db->close();
    }
}
