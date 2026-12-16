<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use Amp\Postgres\PostgresConnection;
use OpenCCK\Infrastructure\Repository\PostgresConversationRepository;
use OpenCCK\Infrastructure\Repository\PostgresProjectRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * spec: brief/members.md#контекст-беседы-в-личном-чате — the context is the conversation's: a private chat
 * gets the project of its conversation, /new takes it away, a group keeps the binding of its chat
 *
 * @group integration
 */
final class PostgresConversationContextTest extends AsyncTestCase {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }

    public function testAPrivateChatGetsTheProjectOfItsConversation(): void {
        [$memberId] = TestDatabase::conversation($this->db);
        $conversations = new PostgresConversationRepository($this->db);
        $projects = new PostgresProjectRepository($this->db);
        $chat = (string) random_int(100000, 999999999);
        $project = $projects->create('context-' . $chat, 'goal');
        $active = static fn(): ?int => $projects->active('telegram', $chat)?->id;
        $bound = $projects->create('bound-' . $chat, 'goal');

        $id = $conversations->openConversation($memberId, 'telegram', $chat);
        self::assertNull($conversations->meta($id)?->context);
        self::assertNull($active());

        $conversations->setContext($id, 'project:' . $project->id);
        self::assertSame('project:' . $project->id, $conversations->meta($id)?->context);
        self::assertSame($project->id, $active());
        self::assertNull($projects->boundTo('telegram', $chat), 'the context of a conversation binds no place');

        $projects->activate('telegram', $chat, $bound->id);
        self::assertSame($project->id, $active(), 'the conversation comes before the binding of the chat');
        self::assertSame($bound->id, $projects->boundTo('telegram', $chat)?->id);

        $conversations->setContext($id, 'global');
        self::assertSame($bound->id, $active(), 'the owners context names no project');

        $conversations->setContext($id, 'project:' . $project->id);
        $conversations->close('telegram', $chat);
        self::assertSame($bound->id, $active(), '/new leaves the binding of the chat');
    }

    /** spec: brief/client-app.md#чаты-клиентского-приложения — a private chat of a project talks in the context of the project */
    public function testAPrivateAppChatOfAProjectOpensItsConversationInTheProject(): void {
        [$memberId] = TestDatabase::conversation($this->db);
        $conversations = new PostgresConversationRepository($this->db);
        $projects = new PostgresProjectRepository($this->db);
        $project = $projects->create('app-chat-' . random_int(100000, 999999999), 'goal');
        $appChat = function (?int $projectId) use ($memberId): string {
            $id = $this->db->execute(
                "INSERT INTO app_chats (kind, project_id, creator_id, title) VALUES ('private', ?, ?, 'Console') RETURNING id",
                [$projectId, $memberId],
            )->fetchRow()['id'] ?? null;
            self::assertIsInt($id);
            return 'ws:c' . $id;
        };

        $inProject = $appChat($project->id);
        $id = $conversations->openConversation($memberId, 'ws', $inProject);
        self::assertSame('project:' . $project->id, $conversations->meta($id)?->context);
        self::assertSame($project->id, $projects->active('ws', $inProject)?->id);
        self::assertSame($id, $conversations->openConversation($memberId, 'ws', $inProject), 'the open conversation is found, not opened again');

        $conversations->close('ws', $inProject);
        $next = $conversations->openConversation($memberId, 'ws', $inProject);
        self::assertNotSame($id, $next);
        self::assertSame('project:' . $project->id, $conversations->meta($next)?->context, '/new stays in the project of the chat');

        $own = $appChat(null);
        self::assertNull($conversations->meta($conversations->openConversation($memberId, 'ws', $own))?->context, 'a chat without a project is personal');
        $personal = 'ws:p' . $memberId;
        self::assertNull($conversations->meta($conversations->openConversation($memberId, 'ws', $personal))?->context);
        // the same look of an id in another messenger is not an app chat
        self::assertNull($conversations->meta($conversations->openConversation($memberId, 'telegram', $inProject))?->context);
    }

    public function testAGroupKeepsTheBindingOfItsChat(): void {
        [$memberId] = TestDatabase::conversation($this->db);
        $conversations = new PostgresConversationRepository($this->db);
        $projects = new PostgresProjectRepository($this->db);
        $chat = '-' . random_int(100000, 999999999);
        $project = $projects->create('group-' . $chat, 'goal');
        $active = static fn(): ?int => $projects->active('telegram', $chat)?->id;

        $id = $conversations->openConversation($memberId, 'telegram', $chat);
        $conversations->setContext($id, 'project:' . $project->id);
        self::assertNull($active());
    }
}
