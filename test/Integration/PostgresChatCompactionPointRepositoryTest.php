<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use Amp\Postgres\PostgresConnection;
use Amp\Postgres\PostgresQueryError;
use OpenCCK\Infrastructure\Repository\PostgresChatCompactionPointRepository;
use OpenCCK\Infrastructure\Repository\PostgresMemberRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * spec: brief/agent-loop.md#точка-сжатия-чата
 *
 * @group integration
 */
final class PostgresChatCompactionPointRepositoryTest extends AsyncTestCase {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }

    public function testTheValueOfAPersonAndTheMoveOfTheAgent(): void {
        $points = new PostgresChatCompactionPointRepository($this->db);
        $member = (new PostgresMemberRepository($this->db))->ensureAgentOwner('test', 'points-' . bin2hex(random_bytes(4)), 'Owner');
        $chat = 'c' . bin2hex(random_bytes(6));
        self::assertNull($points->find('test', $chat, '7'));

        $points->move('test', $chat, '7', 60, 'долгая работа', 5);
        self::assertSame(['point' => null, 'moved' => 60, 'run' => 5], $points->find('test', $chat, '7'));
        $points->set('test', $chat, '7', 'auto', $member->id);
        self::assertSame(['point' => 'auto', 'moved' => null, 'run' => null], $points->find('test', $chat, '7'), 'a value of a person drops the move');
        $points->move('test', $chat, '7', 30, 'переписка', 6);
        self::assertSame(['point' => 'auto', 'moved' => 30, 'run' => 6], $points->find('test', $chat, '7'));
        $points->forgetMove('test', $chat, '7');
        self::assertSame(['point' => 'auto', 'moved' => null, 'run' => null], $points->find('test', $chat, '7'));

        $points->move('test', $chat, '', 50, 'другая тема', 7);
        $points->forgetMove('test', $chat, '');
        self::assertNull($points->find('test', $chat, ''), 'a row of a move alone goes');
        self::assertTrue($points->reset('test', $chat, '7'));
        self::assertFalse($points->reset('test', $chat, '7'));

        $this->expectException(PostgresQueryError::class);
        $points->set('test', $chat, '7', '0%', $member->id);
    }
}
