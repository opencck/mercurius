<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use Amp\Postgres\PostgresConnection;
use OpenCCK\Infrastructure\Repository\PostgresConversationRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * A forum topic has a conversation of its own; the chat itself keeps one too.
 *
 * @group integration
 */
final class PostgresConversationTopicTest extends AsyncTestCase {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }

    public function testEachTopicOpensAndClosesItsOwnConversation(): void {
        [$memberId] = TestDatabase::conversation($this->db);
        $conversations = new PostgresConversationRepository($this->db);

        $chat = $conversations->openConversation($memberId, 'telegram', '-100777');
        $topic = $conversations->openConversation($memberId, 'telegram', '-100777', '12');

        self::assertNotSame($chat, $topic);
        self::assertSame($topic, $conversations->openConversation($memberId, 'telegram', '-100777', '12'));
        self::assertSame('12', $conversations->meta($topic)?->threadId);
        self::assertSame('', $conversations->meta($chat)?->threadId);

        // spec: brief/members.md#контекст-по-месту-и-аудитории — the kind of a chat is kept
        self::assertNull($conversations->privateChat($chat));
        $conversations->setPrivateChat($chat, false);
        self::assertFalse($conversations->privateChat($chat));
        self::assertTrue($conversations->isOpen($topic));
        $conversations->close('telegram', '-100777', '12');
        self::assertFalse($conversations->isOpen($topic), 'closed by /new');
        self::assertTrue($conversations->isOpen($chat));
        self::assertNotSame($topic, $conversations->openConversation($memberId, 'telegram', '-100777', '12'));
        self::assertSame($chat, $conversations->openConversation($memberId, 'telegram', '-100777'), 'closing a topic leaves the chat alone');
    }

    public function testTheOpenConversationIsFoundWithoutOpeningOne(): void {
        [$memberId] = TestDatabase::conversation($this->db);
        $conversations = new PostgresConversationRepository($this->db);
        $chat = 'ws:c' . random_int(100_000, 999_999);

        self::assertNull($conversations->openId('ws', $chat));
        self::assertNull($conversations->openId('ws', $chat), 'a lookup opens nothing');
        $id = $conversations->openConversation($memberId, 'ws', $chat);
        self::assertSame($id, $conversations->openId('ws', $chat));
        $conversations->close('ws', $chat);
        self::assertNull($conversations->openId('ws', $chat));
    }
}
