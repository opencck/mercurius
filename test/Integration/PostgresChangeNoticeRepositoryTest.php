<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\Postgres\PostgresConnection;
use OpenCCK\Infrastructure\Repository\PostgresChangeNoticeRepository;
use OpenCCK\Infrastructure\Repository\PostgresTranscriptRepository;
use OpenCCK\Test\Support\ChangeNoticeStoreContract;
use OpenCCK\Test\Support\TestDatabase;

/**
 * @group integration
 */
final class PostgresChangeNoticeRepositoryTest extends ChangeNoticeStoreContract {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
        [$this->memberId, $this->conversationId] = TestDatabase::conversation($this->db);
        $this->notices = new PostgresChangeNoticeRepository($this->db);
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }

    /** spec: brief/agent-loop.md#вид-сообщения-для-модели */
    public function testTheViewOfAMessageIsKept(): void {
        $transcript = new PostgresTranscriptRepository($this->db);
        $id = $transcript->appendUser($this->conversationId, null, 'привет', null, new \OpenCCK\Domain\Agent\MessageView('member', ['facts', 'machines']));
        $old = $transcript->appendUser($this->conversationId, null, 'старое');
        $row = $this->db->execute("SELECT view->>'kind' AS kind, view->'blocks'->>1 AS block FROM messages WHERE id = ?", [$id])->fetchRow();
        self::assertSame(['member', 'machines'], [$row['kind'] ?? null, $row['block'] ?? null]);
        self::assertNull($this->db->execute('SELECT view FROM messages WHERE id = ?', [$old])->fetchRow()['view'] ?? null);
    }
}
