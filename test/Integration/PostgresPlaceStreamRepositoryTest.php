<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Infrastructure\Repository\PostgresPlaceStreamRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * spec: brief/network.md#сообщения-агента-в-места — writing of a stream is kept and changed
 *
 * @group integration
 */
final class PostgresPlaceStreamRepositoryTest extends AsyncTestCase {
    public function testGrantKeepsWriteFlag(): void {
        $db = TestDatabase::connect();
        $streams = new PostgresPlaceStreamRepository($db);
        $agent = $db->execute("INSERT INTO principals (kind, role, display_name) VALUES ('agent', 'user', 'w-peer') RETURNING id")->fetchRow()['id'] ?? null;
        self::assertIsInt($agent);
        $chat = '-100' . random_int(1000, 999999);

        self::assertTrue($streams->grant($agent, 'telegram', $chat, '', 'the chat', null)->write, 'writing by default');
        $read = $streams->grant($agent, 'telegram', $chat, '', 'the chat', null, false);
        self::assertFalse($read->write, 'giving again sets writing as given');
        self::assertFalse($streams->find($read->id)?->write);
        $db->close();
    }

    public function testSetWrite(): void {
        $db = TestDatabase::connect();
        $streams = new PostgresPlaceStreamRepository($db);
        $agent = $db->execute("INSERT INTO principals (kind, role, display_name) VALUES ('agent', 'user', 'w-peer') RETURNING id")->fetchRow()['id'] ?? null;
        self::assertIsInt($agent);
        $stream = $streams->grant($agent, 'telegram', '-100' . random_int(1000, 999999), '7', 'the topic', null);

        self::assertFalse($streams->setWrite($stream->id, false)?->write);
        self::assertFalse($streams->find($stream->id)?->write);
        self::assertTrue($streams->setWrite($stream->id, true)?->write);
        self::assertNull($streams->setWrite(-1, true));
        $db->close();
    }
}
