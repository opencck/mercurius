<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\Postgres\PostgresConnection;
use OpenCCK\Domain\Messenger\AppChat;
use OpenCCK\Infrastructure\Repository\PostgresAppChatRepository;
use OpenCCK\Test\Support\AppChatRepositoryContract;
use OpenCCK\Test\Support\TestDatabase;

/**
 * @group integration
 */
final class PostgresAppChatRepositoryTest extends AppChatRepositoryContract {
    private PostgresConnection $db;
    private int $projects = 0;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
        $this->chats = new PostgresAppChatRepository($this->db);
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }

    protected function member(): int {
        $id = $this->db->execute("INSERT INTO members (type, role) VALUES ('human', 'user') RETURNING id")->fetchRow()['id'] ?? null;
        self::assertIsInt($id);
        return $id;
    }

    protected function project(): int {
        $id = $this->db->execute('INSERT INTO projects (name) VALUES (?) RETURNING id', ['Проект ' . ++$this->projects])->fetchRow()['id'] ?? null;
        self::assertIsInt($id);
        return $id;
    }

    public function testDeletingAProjectRemovesItsChats(): void {
        $anna = $this->member();
        $project = $this->project();
        $chat = $this->chats->create(AppChat::SHARED, $project, $anna, 'Общий');
        $outside = $this->chats->create(AppChat::PRIVATE, null, $anna, 'Вне проекта');

        $this->db->execute('DELETE FROM projects WHERE id = ?', [$project]);

        self::assertNull($this->chats->find($chat->id));
        self::assertSame([], $this->chats->members($chat->id));
        self::assertNotNull($this->chats->find($outside->id));
    }

    public function testDeletingAMemberRemovesTheirMemberships(): void {
        $anna = $this->member();
        $boris = $this->member();
        $chat = $this->chats->create(AppChat::SHARED, $this->project(), $anna, 'Общий');
        $this->chats->join($chat->id, $boris);

        $this->db->execute('DELETE FROM members WHERE id = ?', [$boris]);

        self::assertSame([$anna], $this->chats->members($chat->id));
    }

    public function testTheSchemaRefusesASharedChatWithoutAProject(): void {
        $this->expectException(\Amp\Sql\SqlQueryError::class);
        $this->db->execute("INSERT INTO app_chats (kind, creator_id, title) VALUES ('shared', ?, 'x')", [$this->member()]);
    }
}
