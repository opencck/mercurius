<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use DomainException;
use OpenCCK\App\Api\AppChatContext;
use OpenCCK\App\Service\ConversationContexts;
use OpenCCK\App\Service\PlaceKind;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Messenger\AppChat;
use OpenCCK\Test\Support\InMemoryAppChatRepository;
use OpenCCK\Test\Support\InMemoryConversationRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use Mercurius\Messenger\ChatType;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/client-app.md#контекст-беседы-в-клиентском-приложении
 */
final class AppChatContextTest extends TestCase {
    private InMemoryConversationRepository $conversations;
    private InMemoryProjectRepository $projects;
    private InMemoryAppChatRepository $chats;
    private AppChatContext $context;
    private Member $agentOwner;
    private Member $user;

    protected function setUp(): void {
        $this->conversations = new InMemoryConversationRepository();
        $this->projects = new InMemoryProjectRepository();
        $this->projects->useConversations($this->conversations);
        $this->chats = new InMemoryAppChatRepository();
        $this->context = new AppChatContext(new ConversationContexts($this->conversations, $this->projects), $this->conversations, $this->chats, $this->projects);
        $this->agentOwner = new Member(1, MemberType::Human, Role::admin(), 'Owner');
        $this->user = new Member(2, MemberType::Human, Role::user(), 'User');
    }

    protected function tearDown(): void {
        PlaceKind::use(\OpenCCK\Test\Support\TelegramIds::kinds());
    }

    public function testAPrivateChatListsTheContextsOfTheMemberAndIsPersonalAtFirst(): void {
        $site = $this->projects->create('Site', 'goal', 2);
        $this->projects->create('Secret', 'goal', 1);

        $list = $this->context->list($this->user, 'ws:p2');
        self::assertSame('personal', $list['current']);
        self::assertSame([['personal', 'personal', null], ['project:' . $site->id, 'project', $site->id]], array_map(static fn(array $i): array => [$i['id'], $i['kind'], $i['project']], $list['items']));
        self::assertSame('Site', $list['items'][1]['title']);
        self::assertSame(['id' => 'personal', 'kind' => 'personal', 'project' => null], array_diff_key((array) $this->context->current($this->user, 'ws:p2'), ['title' => 1]));
        self::assertNull($this->conversations->openId('ws', 'ws:p2'), 'reading opens no conversation');

        $ids = array_column($this->context->list($this->agentOwner, 'ws:p1')['items'], 'id');
        self::assertSame(['personal', 'global'], array_slice($ids, 0, 2), 'the shared context is offered to an owner of the agent');
    }

    public function testAContextIsSwitchedAsTheCommandDoes(): void {
        $site = $this->projects->create('Site', 'goal', 2);
        $closed = $this->projects->create('Secret', 'goal', 1);

        self::assertSame(['context' => 'project:' . $site->id], $this->context->set($this->user, 'ws:p2', 'project:' . $site->id));
        self::assertSame('project:' . $site->id, $this->context->list($this->user, 'ws:p2')['current']);
        self::assertSame($site->id, $this->context->current($this->user, 'ws:p2')['project'] ?? null);
        self::assertSame(['context' => 'personal'], $this->context->set($this->user, 'ws:p2', 'personal'));
        self::assertSame(['context' => 'global'], $this->context->set($this->agentOwner, 'ws:p1', 'global'));

        foreach (['project:' . $closed->id, 'global', 'project:x', 'Site', ''] as $bad) {
            try {
                $this->context->set($this->user, 'ws:p2', $bad);
                self::fail('refused: ' . $bad);
            } catch (DomainException) {
                self::assertSame('personal', $this->context->list($this->user, 'ws:p2')['current']);
            }
        }
    }

    public function testAPrivateChatOfAProjectStartsInItsProject(): void {
        $site = $this->projects->create('Site', 'goal', 2);
        $chat = $this->chats->create(AppChat::PRIVATE, $site->id, 2, 'Console 1');
        self::assertSame('project:' . $site->id, $this->context->list($this->user, $chat->place())['current'], 'before its first conversation');
        self::assertSame(['context' => 'personal'], $this->context->set($this->user, $chat->place(), 'personal'));
        self::assertSame('personal', $this->context->current($this->user, $chat->place())['id'] ?? null);
    }

    public function testAChatOthersReadHasNoContextToSwitch(): void {
        PlaceKind::use(static fn(string $chat): ?ChatType => $chat === 'ws:c9' ? ChatType::Group : null);
        self::assertNull($this->context->current($this->user, 'ws:c9'));
        self::assertNull($this->context->current($this->user, 'telegram:-100'));
        $this->expectException(DomainException::class);
        $this->context->set($this->user, 'ws:c9', 'personal');
    }
}
