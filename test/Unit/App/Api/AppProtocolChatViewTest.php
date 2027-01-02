<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Mercurius\Device\RpcError;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Api\AppChatInfo;
use OpenCCK\App\Api\AppChatMarks;
use OpenCCK\App\Api\AppChats;
use OpenCCK\App\Api\AppHistory;
use OpenCCK\App\Api\AppProjects;
use OpenCCK\App\Api\AppProtocol;
use OpenCCK\App\Service\ConversationContexts;
use OpenCCK\Domain\Agent\EffortScope;
use OpenCCK\Domain\Entity\LlmCall;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Domain\Repository\AppChatMarkRepository;
use OpenCCK\Infrastructure\Repository\InMemoryPlaceFeedRepository;
use OpenCCK\Test\Support\InMemoryAppChatMarkRepository;
use OpenCCK\Test\Support\InMemoryAppChatRepository;
use OpenCCK\Test\Support\InMemoryAppMessageRepository;
use OpenCCK\Test\Support\InMemoryConversationRepository;
use OpenCCK\Test\Support\InMemoryGroupRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The methods the chat view of the client app needs beside the chats themselves: marks, people, the project and the
 * header of a chat.
 *
 * spec: brief/client-app.md#отметки-чатов
 * spec: brief/client-app.md#участники-общего-чата
 * spec: brief/client-app.md#страница-проекта
 * spec: brief/client-app.md#сведения-для-шапки-чата
 */
final class AppProtocolChatViewTest extends TestCase {
    private InMemoryMemberRepository $members;
    private InMemoryProjectRepository $projects;
    private InMemoryAppChatRepository $chatRows;
    private InMemoryAppChatMarkRepository $markRows;
    private WebsocketMessenger $messenger;
    private AppProtocol $protocol;
    private AppProjects $pages;
    private Member $agentOwner;
    private Member $roman;
    private Member $vera;
    private Member $oleg;
    private Project $project;
    private float $now = 1000.0;
    /** @var list<array{int, string}> member and method of every notification */
    private array $told = [];
    /** @var list<?EffortScope> the scopes the effort was asked in */
    private array $scopes = [];
    private string $model = 'openrouter/some-model';
    private InMemoryConversationRepository $conversations;
    private \OpenCCK\App\Api\AppChatModel $chatModel;
    private \OpenCCK\App\Agent\Model\ChatModels $listed;
    private \OpenCCK\Test\Support\InMemoryChatModelRepository $chatModels;
    private \OpenCCK\Test\Support\InMemoryChatEffortRepository $chatEfforts;
    private \OpenCCK\Test\Support\InMemoryLlmCallRepository $calls;
    private \OpenCCK\App\Agent\Context\ChatCompactionPoints $compaction;

    protected function setUp(): void {
        parent::setUp();
        $this->members = new InMemoryMemberRepository();
        $this->agentOwner = $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->roman = $this->person('77', 'Roman');
        $this->vera = $this->person('78', 'Vera');
        $this->oleg = $this->person('79', 'Oleg');
        $this->projects = new InMemoryProjectRepository();
        $conversations = new InMemoryConversationRepository();
        $this->conversations = $conversations;
        $this->calls = new \OpenCCK\Test\Support\InMemoryLlmCallRepository();
        $this->projects->useConversations($conversations);
        $groups = new InMemoryGroupRepository();
        $this->chatRows = new InMemoryAppChatRepository();
        $chats = new AppChats($this->chatRows, $this->projects, $groups, $this->members, new NullLogger());
        $messages = new InMemoryAppMessageRepository();
        $history = new AppHistory($messages, 'Mercurius', $this->chatRows);
        $this->messenger = new WebsocketMessenger();
        $this->messenger->useAudience($chats->audience(...));
        $this->messenger->useKinds($chats->kind(...));
        $this->messenger->useRecorder(static function (string $chat, array $frame) use ($history): void {
            $history->sent($chat, $frame);
        });
        $this->protocol = new AppProtocol($chats, $history, $this->messenger, static fn(IncomingMessage $m): bool => true, new NullLogger(), clock: fn(): float => $this->now);
        $this->markRows = new InMemoryAppChatMarkRepository();
        $this->protocol->useMarks(new AppChatMarks($this->markRows, $messages, new InMemoryPlaceFeedRepository()));
        $this->protocol->useProjects($this->pages = new AppProjects($this->projects, $this->members, new NullLogger()));
        $points = new \OpenCCK\Test\Support\InMemoryChatCompactionPointRepository();
        $limits = new \OpenCCK\Test\Support\InMemoryContextLimitRepository();
        $nowhere = static fn(\OpenCCK\Domain\Agent\ConversationMeta $meta): ?int => null;
        $this->compaction = new \OpenCCK\App\Agent\Context\ChatCompactionPoints($points, $report = new \OpenCCK\App\Agent\Context\PointReport(
            new \OpenCCK\App\Agent\Context\ContextPoints(new \OpenCCK\App\Agent\Context\ContextLimits($limits, $conversations, $nowhere, static fn(): array => [null, null]), $limits, $conversations, $nowhere, static fn(): array => [null, 700_000], $points),
            fn(int $conversation): string => $this->calls->lastPrompt($conversation)['model'] ?? 'big/model',
            static fn(string $model): int => $model === 'small/model' ? 32_000 : 131_072,
            static fn(string $model): int => $model === 'small/model' ? 32_000 : 1_000_000,
            static fn(string $model): bool => true,
            fn(int $conversation): ?array => $this->calls->lastPrompt($conversation),
        ), $this->protocol->choiceChanged(...));
        $this->protocol->useInfo(new AppChatInfo(
            $this->chatRows,
            $this->projects,
            $conversations,
            new ConversationContexts($conversations, $this->projects),
            function (?EffortScope $scope): string {
                $this->scopes[] = $scope;
                return 'high';
            },
            fn(): string => $this->model,
            static fn(): float => 1.234567,
            $this->compaction->now(...),
            $this->chatModel = new \OpenCCK\App\Api\AppChatModel($this->listed = $listed = new \OpenCCK\App\Agent\Model\ChatModels(
                $this->chatModels = new \OpenCCK\Test\Support\InMemoryChatModelRepository(),
                new \OpenCCK\App\Agent\Model\ModelLists(['main' => [\OpenCCK\Domain\Agent\ModelRef::parse('openrouter:acme/main')], 'strong' => [\OpenCCK\Domain\Agent\ModelRef::parse('openrouter:acme/strong')]]),
                $conversations,
                fn(): string => $this->model,
            ), new \OpenCCK\App\Service\ChatChoices($listed, $this->chatEfforts = new \OpenCCK\Test\Support\InMemoryChatEffortRepository(), fn(): string => $this->model), $this->compaction, new \OpenCCK\App\Agent\Context\LevelPoints($limits, $report, 131_072)),
        ));
        $this->protocol->useChatModel($this->chatModel);
        foreach ([$this->agentOwner, $this->roman, $this->vera, $this->oleg] as $m) {
            $id = $m->id;
            $this->protocol->attach($id, function (string $method, mixed $params) use ($id): bool {
                $this->told[] = [$id, $method];
                return true;
            });
        }
        // Roman owns the project, Vera writes in it, Oleg reads it
        $this->project = $this->projects->create('Work', 'goal', $this->roman->id);
        $this->projects->share($this->project->id, $this->vera->id, 'write', $this->roman->id);
        $this->projects->share($this->project->id, $this->oleg->id, 'read', $this->roman->id);
    }

    private function person(string $id, string $name): Member {
        $m = $this->members->createVisitor('telegram', $id, $name);
        return $this->members->decideVisitor($m->id, Role::user(), MemberStatus::Active) ?? $m;
    }

    /** spec: brief/client-app.md#контекст-беседы-в-клиентском-приложении */
    public function testAMemberSwitchesTheContextOfAPrivateChat(): void {
        $contexts = new \OpenCCK\App\Api\AppChatContext(new ConversationContexts($this->conversations, $this->projects), $this->conversations, $this->chatRows, $this->projects);
        self::assertNotContains('context', (array) ($this->result($this->roman, 'app.hello')['features'] ?? []));
        try {
            $this->protocol->call($this->roman, 1, 'chat.contexts', ['chat' => 'ws:p' . $this->roman->id]);
            self::fail('a server without the contexts knows no such method');
        } catch (\Mercurius\Device\MethodNotFound) {
        }
        $this->protocol->useChatContext($contexts);
        self::assertContains('context', (array) ($this->result($this->roman, 'app.hello')['features'] ?? []));

        $own = 'ws:p' . $this->roman->id;
        $site = $this->projects->create('Site', 'goal', $this->roman->id);
        $list = $this->result($this->roman, 'chat.contexts', ['chat' => $own]);
        self::assertSame('personal', $list['current'] ?? null);
        self::assertContains('project:' . $site->id, array_column((array) ($list['items'] ?? []), 'id'));
        self::assertSame(['context' => 'project:' . $site->id], $this->result($this->roman, 'chat.context', ['chat' => $own, 'context' => 'project:' . $site->id]));
        self::assertSame('project:' . $site->id, $this->result($this->roman, 'chat.contexts', ['chat' => $own])['current'] ?? null);

        self::assertSame(-32602, $this->refusal($this->roman, 'chat.context', ['chat' => $own, 'context' => 'global']), 'not an owner of the agent');
        self::assertSame(-32602, $this->refusal($this->roman, 'chat.context', ['chat' => $own, 'context' => 7]));
        self::assertSame(-32602, $this->refusal($this->roman, 'chat.context', ['chat' => $own]));
        // the private chat of another member is not theirs to read, so not to switch either
        self::assertNotSame(null, $this->refusal($this->vera, 'chat.context', ['chat' => $own, 'context' => 'personal']));
        self::assertSame('project:' . $site->id, $this->result($this->roman, 'chat.contexts', ['chat' => $own])['current'] ?? null);
    }

    /** spec: brief/agent-loop.md#место-карточки */
    public function testACardIsPressedInThePrivateChatItCameTo(): void {
        /** @var list<\Mercurius\Messenger\IncomingCallback> $presses */
        $presses = [];
        self::assertNotContains('press', (array) ($this->result($this->roman, 'app.hello')['features'] ?? []));
        $this->protocol->usePresses(static function (\Mercurius\Messenger\IncomingCallback $c) use (&$presses): void {
            $presses[] = $c;
        });
        self::assertContains('press', (array) ($this->result($this->roman, 'app.hello')['features'] ?? []));
        $mine = $this->create($this->roman, 'private', null);
        $press = ['chat' => $mine, 'message' => 'm1', 'data' => 'ap:7:a'];
        self::assertSame(['pressed' => true], $this->result($this->roman, 'chat.press', $press));
        self::assertSame([$mine, 'p' . $this->roman->id, 'm1', 'ap:7:a'], [$presses[0]->chatId, $presses[0]->userId, $presses[0]->messageId, $presses[0]->data]);
        self::assertNotSame(0, $this->refusal($this->vera, 'chat.press', $press), 'the chat of another member');
        $shared = $this->create($this->roman, 'shared', $this->project->id);
        self::assertNotSame(0, $this->refusal($this->roman, 'chat.press', ['chat' => $shared] + $press), 'others read a shared chat: no card is there');
        self::assertNotSame(0, $this->refusal($this->roman, 'chat.press', ['data' => str_repeat('x', 300)] + $press));
        self::assertCount(1, $presses);
    }

    /** spec: brief/client-app.md#файл-настроек */
    public function testTheSettingsOfAChatComeFromItsContext(): void {
        $private = 'ws:p' . $this->roman->id;
        self::assertNotContains('settings', (array) ($this->result($this->roman, 'app.hello')['features'] ?? []));
        $this->protocol->useLevelSettings(
            static fn(Member $m, ?Project $project): array => ['prefersReducedMotion' => $project !== null],
            fn(int $id): ?Project => $this->projects->find($id),
        );
        self::assertContains('settings', (array) ($this->result($this->roman, 'app.hello')['features'] ?? []));
        self::assertEquals((object) ['prefersReducedMotion' => false], $this->result($this->roman, 'chat.settings', ['chat' => $private])['settings'] ?? null);
        $shared = $this->create($this->roman, 'shared', $this->project->id);
        self::assertEquals((object) ['prefersReducedMotion' => true], $this->result($this->vera, 'chat.settings', ['chat' => $shared])['settings'] ?? null);
        self::assertNotSame(0, $this->refusal($this->vera, 'chat.settings', ['chat' => $private]), 'the chat of another member is not read');
    }

    /** spec: brief/client-app.md#файл-настроек */
    public function testTheSettingsOfAPrivateChatFollowTheProjectItsTurnsWorkIn(): void {
        $this->protocol->useLevelSettings(
            static fn(Member $m, ?Project $project): array => ['prefersReducedMotion' => $project !== null],
            $this->projects->find(...),
        );
        $chat = $this->create($this->roman, 'private', null);
        $inProject = fn(): mixed => ((array) ($this->result($this->roman, 'chat.settings', ['chat' => $chat])['settings'] ?? []))['prefersReducedMotion'] ?? null;
        self::assertFalse($inProject());
        $this->conversations->openConversation($this->roman->id, WebsocketMessenger::NAME, $chat);
        $this->projects->activate(WebsocketMessenger::NAME, $chat, $this->project->id);
        self::assertTrue($inProject(), 'the agent or /project chose the project in the chat');
        $contexts = new ConversationContexts($this->conversations, $this->projects);
        $contexts->switchTo($this->roman, WebsocketMessenger::NAME, $chat, 'personal');
        self::assertFalse($inProject(), 'the member went back to their own context');
        $contexts->switchTo($this->roman, WebsocketMessenger::NAME, $chat, 'Work');
        self::assertTrue($inProject(), 'the context of the conversation is the project');
    }

    /** spec: brief/client-app.md#подсказка-следующего-сообщения */
    public function testTheNextMessageIsSuggestedWhereTheMemberWrites(): void {
        /** @var \ArrayObject<int, array{int, string, ?int, ?string}> $asked */
        $asked = new \ArrayObject();
        $this->protocol->useNextMessage(static function (Member $m, string $chat, ?int $project, ?string $model) use ($asked): string {
            $asked->append([$m->id, $chat, $project, $model]);
            return 'Да, продолжай';
        }, static fn(Member $m): array => ['author/a']);
        self::assertContains('suggest', (array) ($this->result($this->roman, 'app.hello')['features'] ?? []));
        $private = 'ws:p' . $this->roman->id;
        self::assertSame(['models' => ['author/a']], $this->result($this->roman, 'suggest.models'));
        self::assertSame(['text' => 'Да, продолжай'], $this->result($this->roman, 'chat.suggest', ['chat' => $private]));
        $this->result($this->roman, 'chat.suggest', ['chat' => $private, 'model' => 'author/a']);
        $shared = $this->create($this->roman, 'shared', $this->project->id);
        self::assertSame(['text' => 'Да, продолжай'], $this->result($this->roman, 'chat.suggest', ['chat' => $shared]));
        self::assertSame(['text' => null], $this->result($this->oleg, 'chat.suggest', ['chat' => $shared]), 'one who only reads writes no next message');
        self::assertNotSame(0, $this->refusal($this->vera, 'chat.suggest', ['chat' => $private]));
        self::assertSame([[$this->roman->id, $private, null, null], [$this->roman->id, $private, null, 'author/a'], [$this->roman->id, $shared, $this->project->id, null]], $asked->getArrayCopy());
    }

    /** @return array<array-key, mixed> */
    private function result(Member $m, string $method, mixed $params = [], int $device = 1): array {
        $result = $this->protocol->call($m, $device, $method, $params);
        self::assertIsArray($result);
        return $result;
    }

    private function refusal(Member $m, string $method, mixed $params = [], int $device = 1): int {
        try {
            $this->protocol->call($m, $device, $method, $params);
        } catch (RpcError $e) {
            return $e->getCode();
        }
        self::fail('No refusal of ' . $method);
    }

    /**
     * @return list<array{int, string}> the notifications so far
     */
    private function told(): array {
        return $this->told;
    }

    private function create(Member $m, string $kind, ?int $project, string $title = 'Chat'): string {
        $id = $this->result($m, 'chats.create', ['kind' => $kind, 'project' => $project, 'title' => $title])['id'] ?? null;
        self::assertIsString($id);
        return $id;
    }

    /**
     * @return array<array-key, mixed> the item of a chat in the member's list
     * @phpstan-impure the list changes between calls
     */
    private function item(Member $m, string $chat): array {
        $items = $this->result($m, 'chats.list')['items'] ?? null;
        self::assertIsArray($items);
        foreach (array_filter($items, 'is_array') as $item) {
            if (($item['id'] ?? null) === $chat) {
                return $item;
            }
        }
        self::fail('No ' . $chat . ' in the list');
    }

    public function testHelloNamesTheFeaturesOfTheServer(): void {
        self::assertSame(['marks', 'members', 'bulk', 'newer', 'share', 'project', 'info', 'model', 'compaction', 'mirror'], $this->result($this->vera, 'app.hello')['features'] ?? null);
        $bare = new AppProtocol(
            new AppChats(new InMemoryAppChatRepository(), $this->projects, new InMemoryGroupRepository(), $this->members, new NullLogger()),
            new AppHistory(new InMemoryAppMessageRepository(), 'Mercurius'),
            new WebsocketMessenger(),
            static fn(IncomingMessage $m): bool => true,
            new NullLogger(),
        );
        $hello = $bare->call($this->vera, 1, 'app.hello', []);
        self::assertIsArray($hello);
        self::assertSame(['members', 'bulk', 'newer', 'share', 'mirror'], $hello['features'] ?? null);
        $missing = [];
        foreach (['chats.read', 'chats.pin', 'projects.list', 'projects.get', 'projects.files', 'chat.info'] as $method) {
            try {
                $bare->call($this->vera, 1, $method, ['chat' => 'ws:p' . $this->vera->id, 'project' => 1, 'pinned' => true]);
            } catch (\Mercurius\Device\MethodNotFound) {
                $missing[] = $method;
            }
        }
        self::assertSame(['chats.read', 'chats.pin', 'projects.list', 'projects.get', 'projects.files', 'chat.info'], $missing, 'not served without their service');
        try {
            $bare->call($this->agentOwner, 1, 'chat.models', ['chat' => 'ws:p' . $this->agentOwner->id]);
            self::fail('no service — no method');
        } catch (\Mercurius\Device\MethodNotFound) {
        }
    }

    public function testUnreadCountsMessagesAfterTheReadMarkButNotOnesOwn(): void {
        $chat = $this->create($this->vera, 'shared', $this->project->id);
        // the first list marks the chat read for each member
        self::assertSame(0, $this->item($this->vera, $chat)['unread'] ?? null);
        self::assertSame(0, $this->item($this->oleg, $chat)['unread'] ?? null);
        $this->messenger->send(new OutgoingMessage($chat, 'one'));
        $this->messenger->send(new OutgoingMessage($chat, 'two'));
        self::assertSame([2, false], [$this->item($this->vera, $chat)['unread'] ?? null, $this->item($this->vera, $chat)['pinned'] ?? null]);
        self::assertSame(2, $this->item($this->oleg, $chat)['unread'] ?? null, 'a reader of the project has their own count');

        $this->told = [];
        self::assertSame(['ok' => true], $this->result($this->vera, 'chats.read', ['chat' => $chat]));
        self::assertSame([[$this->vera->id, 'chats.changed']], $this->told(), 'the devices of the member are told');
        self::assertSame(0, $this->item($this->vera, $chat)['unread'] ?? null);

        // one's own message is never unread, and writing marks the chat read
        $this->messenger->send(new OutgoingMessage($chat, 'three'));
        $this->result($this->vera, 'chat.submit', ['chat' => $chat, 'text' => 'mine', 'clientId' => 'a1']);
        self::assertSame(0, $this->item($this->vera, $chat)['unread'] ?? null);
        self::assertSame(4, $this->item($this->oleg, $chat)['unread'] ?? null);
    }

    public function testUnreadStopsAtNinetyNine(): void {
        $chat = $this->create($this->vera, 'private', null);
        $this->item($this->vera, $chat);
        for ($i = 0; $i < 120; $i++) {
            $this->messenger->send(new OutgoingMessage($chat, 'm' . $i));
        }
        self::assertSame(AppChatMarks::UNREAD_MAX, $this->item($this->vera, $chat)['unread'] ?? null);
    }

    /** spec: brief/client-app.md#отметки-чатов — a chat without a mark is read up to the first list that shows it */
    public function testAChatWithoutAMarkIsReadUpToTheFirstList(): void {
        $chat = $this->create($this->vera, 'private', null);
        for ($i = 0; $i < 5; $i++) {
            $this->messenger->send(new OutgoingMessage($chat, 'old ' . $i));
        }
        self::assertSame(0, $this->item($this->vera, $chat)['unread'] ?? null, 'old messages do not light up after an update');
        self::assertNotNull($this->markRows->of($this->vera->id)[$chat]['readAt'] ?? null, 'the list kept the mark');

        $this->messenger->send(new OutgoingMessage($chat, 'new'));
        self::assertSame(1, $this->item($this->vera, $chat)['unread'] ?? null);

        // a mark gone past the bound is set again by the next list
        $this->markRows->forget($this->vera->id, $chat);
        self::assertSame(0, $this->item($this->vera, $chat)['unread'] ?? null);
        self::assertArrayHasKey($chat, $this->markRows->of($this->vera->id));
    }

    public function testTheListIsBoundedPerDevice(): void {
        for ($i = 0; $i < AppProtocol::READS_PER_MINUTE; $i++) {
            $this->result($this->vera, 'chats.list', [], 9);
        }
        self::assertSame(-32005, $this->refusal($this->vera, 'chats.list', [], 9));
        self::assertSame(-32005, $this->refusal($this->vera, 'chat.history', ['chat' => 'ws:p' . $this->vera->id], 9), 'one bound with the pages of the history');
        $this->result($this->vera, 'chats.list', [], 10);
    }

    public function testAPinIsTheMembersOwnAndBounded(): void {
        $chat = $this->create($this->vera, 'shared', $this->project->id);
        $this->told = [];
        self::assertSame(['ok' => true], $this->result($this->vera, 'chats.pin', ['chat' => $chat, 'pinned' => true]));
        self::assertSame([[$this->vera->id, 'chats.changed']], $this->told());
        self::assertTrue($this->item($this->vera, $chat)['pinned'] ?? null);
        self::assertFalse($this->item($this->oleg, $chat)['pinned'] ?? null);

        for ($i = 1; $i < AppChatMarkRepository::PINNED_MAX; $i++) {
            $this->markRows->pin($this->vera->id, 'ws:c' . (1000 + $i), true);
        }
        $other = $this->create($this->vera, 'private', null);
        self::assertSame(-32005, $this->refusal($this->vera, 'chats.pin', ['chat' => $other, 'pinned' => true]));
        self::assertSame(['ok' => true], $this->result($this->vera, 'chats.pin', ['chat' => $chat, 'pinned' => false]));
        self::assertSame(['ok' => true], $this->result($this->vera, 'chats.pin', ['chat' => $other, 'pinned' => true]));

        self::assertSame(-32602, $this->refusal($this->vera, 'chats.pin', ['chat' => $chat]), 'pinned is required');
        self::assertSame(-32602, $this->refusal($this->vera, 'chats.pin', ['chat' => $chat, 'pinned' => 'yes']));
    }

    public function testAChatOneDoesNotReadIsNotMarked(): void {
        $foreign = $this->create($this->roman, 'private', null);
        foreach ([$foreign, 'ws:c999', 'ws:p' . $this->roman->id, 'telegram:-100', str_repeat('x', 81)] as $chat) {
            self::assertContains($this->refusal($this->vera, 'chats.read', ['chat' => $chat]), [-32004, -32602], $chat);
            self::assertContains($this->refusal($this->vera, 'chats.pin', ['chat' => $chat, 'pinned' => true]), [-32004, -32602], $chat);
        }
        self::assertSame([], $this->markRows->of($this->vera->id));
        // its own personal chat is one it reads
        self::assertSame(['ok' => true], $this->result($this->vera, 'chats.read', ['chat' => 'ws:p' . $this->vera->id]));
    }

    public function testMarksAreBoundedPerDeviceBeforeTheRights(): void {
        for ($i = 0; $i < AppProtocol::MARKS_PER_MINUTE; $i++) {
            $this->refusal($this->vera, 'chats.read', ['chat' => 'ws:c999'], 7);
        }
        self::assertSame(-32005, $this->refusal($this->vera, 'chats.read', ['chat' => 'ws:p' . $this->vera->id], 7));
        self::assertSame(-32005, $this->refusal($this->vera, 'chats.pin', ['chat' => 'ws:p' . $this->vera->id, 'pinned' => true], 7));
        $this->now += 61.0;
        self::assertSame(['ok' => true], $this->result($this->vera, 'chats.read', ['chat' => 'ws:p' . $this->vera->id], 7));
    }

    public function testMarksGoWithTheChatAndWithLeavingIt(): void {
        $chat = $this->create($this->vera, 'shared', $this->project->id);
        $this->result($this->roman, 'chats.join', ['chat' => $chat]);
        $this->result($this->vera, 'chats.pin', ['chat' => $chat, 'pinned' => true]);
        $this->result($this->roman, 'chats.read', ['chat' => $chat]);

        $this->result($this->roman, 'chats.leave', ['chat' => $chat]);
        self::assertSame([], $this->markRows->of($this->roman->id));
        self::assertArrayHasKey($chat, $this->markRows->of($this->vera->id));

        $this->result($this->vera, 'chats.delete', ['chat' => $chat]);
        self::assertSame([], $this->markRows->of($this->vera->id));
    }

    public function testThePeopleOfAChat(): void {
        $chat = $this->create($this->vera, 'shared', $this->project->id);
        $this->result($this->roman, 'chats.join', ['chat' => $chat]);

        self::assertSame(['items' => [
            ['id' => $this->vera->id, 'name' => 'Vera', 'creator' => true],
            ['id' => $this->roman->id, 'name' => 'Roman', 'creator' => false],
        ]], $this->result($this->oleg, 'chats.members', ['chat' => $chat]));
        $mine = $this->create($this->vera, 'private', null);
        self::assertSame(-32004, $this->refusal($this->oleg, 'chats.members', ['chat' => $mine]));
        self::assertSame(-32602, $this->refusal($this->oleg, 'chats.members', []));
    }

    public function testMentionOnlyIsASwitchOfASharedChat(): void {
        $shared = $this->create($this->vera, 'shared', $this->project->id);
        $private = $this->create($this->vera, 'private', null);
        $this->told = [];

        self::assertSame(['ok' => true], $this->result($this->vera, 'chats.mentionOnly', ['chat' => $shared, 'on' => true]));
        self::assertTrue($this->item($this->vera, $shared)['mentionOnly'] ?? null);
        self::assertContains([$this->vera->id, 'chats.changed'], $this->told());
        self::assertSame(-32003, $this->refusal($this->vera, 'chats.mentionOnly', ['chat' => $private, 'on' => true]));
        self::assertSame(-32003, $this->refusal($this->oleg, 'chats.mentionOnly', ['chat' => $shared, 'on' => false]), 'a reader does not manage it');
        self::assertSame(-32602, $this->refusal($this->vera, 'chats.mentionOnly', ['chat' => $shared, 'on' => 'yes']));
        // the project owner and the agent owner do
        $this->result($this->roman, 'chats.mentionOnly', ['chat' => $shared, 'on' => false]);
        $this->result($this->agentOwner, 'chats.mentionOnly', ['chat' => $shared, 'on' => true]);
    }

    /** The projects come by a method: after the hello a frame of the WebSocket API would reach the device as an event. */
    public function testTheProjectsAMemberSees(): void {
        $items = $this->result($this->oleg, 'projects.list', [])['items'] ?? null;
        self::assertIsArray($items);
        self::assertCount(1, $items);
        $first = $items[0] ?? null;
        self::assertIsArray($first);
        self::assertSame([$this->project->id, 'Work', 'read'], [$first['id'] ?? null, $first['name'] ?? null, $first['access'] ?? null]);
        self::assertSame(['items' => []], $this->result($this->person('81', 'Pavel'), 'projects.list', []), 'none of a project one is not in');
    }

    /** spec: brief/client-app.md#создание-и-удаление-проекта-в-приложении */
    public function testAnOwnerOfTheAgentCreatesAProjectAndNobodyElse(): void {
        $made = $this->result($this->agentOwner, 'projects.create', ['name' => ' Garden ']);
        self::assertTrue($made['ok'] ?? null);
        self::assertSame('Garden', $this->projects->byName('Garden')?->name);
        self::assertIsArray($made['project'] ?? null);
        self::assertSame('Garden', $made['project']['name'] ?? null);
        self::assertFalse($this->result($this->agentOwner, 'projects.create', ['name' => 'garden'])['ok'] ?? null, 'the name is taken');
        self::assertFalse($this->result($this->agentOwner, 'projects.create', ['name' => "a\n/stop"])['ok'] ?? null, 'a name is one line');
        self::assertFalse($this->result($this->agentOwner, 'projects.create', ['name' => str_repeat('a', 101)])['ok'] ?? null);
        self::assertSame(-32003, $this->refusal($this->roman, 'projects.create', ['name' => 'Mine']), 'a member asks the agent: the owner decides by a card');
        self::assertNull($this->projects->byName('Mine'));
    }

    /** spec: brief/client-app.md#создание-и-удаление-проекта-в-приложении */
    public function testAProjectIsDeletedByItsOwnerAndByAnOwnerOfTheAgent(): void {
        /** @var \ArrayObject<int, int> $deleted */
        $deleted = new \ArrayObject();
        $this->pages->useDeleting(function (Project $p) use ($deleted): array {
            $deleted->append($p->id);
            $this->projects->delete($p->id);
            return ['ok' => true, 'text' => 'gone'];
        });
        self::assertContains('projects.edit', (array) ($this->result($this->vera, 'app.hello')['features'] ?? []));
        $ask = ['project' => $this->project->id, 'name' => 'Work'];
        self::assertSame(-32004, $this->refusal($this->person('80', 'Natalia'), 'projects.delete', $ask), 'a project without access looks missing');
        self::assertSame(-32003, $this->refusal($this->oleg, 'projects.delete', $ask));
        self::assertSame(-32003, $this->refusal($this->vera, 'projects.delete', $ask));
        $this->projects->share($this->project->id, $this->vera->id, 'full', $this->roman->id);
        self::assertSame(-32003, $this->refusal($this->vera, 'projects.delete', $ask), 'the full access gives access on, it does not delete');
        self::assertSame(-32602, $this->refusal($this->roman, 'projects.delete', ['project' => $this->project->id]));
        self::assertFalse($this->result($this->roman, 'projects.delete', ['project' => $this->project->id, 'name' => 'Old'])['ok'] ?? null, 'renamed meanwhile');
        self::assertSame([], $deleted->getArrayCopy());

        self::assertSame(['ok' => true, 'text' => 'gone'], $this->result($this->roman, 'projects.delete', $ask));
        self::assertSame(-32004, $this->refusal($this->roman, 'projects.delete', $ask));
        $second = $this->projects->create('Second', '', $this->roman->id);
        self::assertTrue($this->result($this->agentOwner, 'projects.delete', ['project' => $second->id, 'name' => 'Second'])['ok'] ?? null);
        self::assertSame([$this->project->id, $second->id], $deleted->getArrayCopy());
    }

    /** spec: brief/client-app.md#создание-и-удаление-проекта-в-приложении */
    public function testEveryDeviceIsToldOnceThatTheProjectsChanged(): void {
        $this->told = [];
        $this->protocol->projectsChanged();
        $this->protocol->projectsChanged();
        \Amp\delay(1.1);
        self::assertSame(
            [$this->agentOwner->id, $this->roman->id, $this->vera->id, $this->oleg->id],
            array_column(array_filter($this->told(), static fn(array $t): bool => $t[1] === 'projects.changed'), 0),
        );
    }

    public function testTheProjectOfAPage(): void {
        $card = $this->result($this->oleg, 'projects.get', ['project' => $this->project->id]);
        self::assertSame(['Work', 'read', ['id' => $this->roman->id, 'name' => 'Roman']], [$card['name'] ?? null, $card['access'] ?? null, $card['owner'] ?? null]);
        $outsider = $this->person('80', 'Natalia');
        self::assertSame(-32004, $this->refusal($outsider, 'projects.get', ['project' => $this->project->id]));
        self::assertSame(-32602, $this->refusal($this->oleg, 'projects.get', ['project' => 'x']));
        self::assertSame(-32602, $this->refusal($this->oleg, 'projects.files', ['project' => $this->project->id, 'path' => '../x']));
        self::assertSame(-32004, $this->refusal($outsider, 'projects.files', ['project' => $this->project->id]));
        self::assertSame(-32004, $this->refusal($this->oleg, 'projects.files', ['project' => $this->project->id]), 'no sandbox here: the folder looks missing');
    }

    public function testTheHeaderOfAChatShowsTheModelOnlyToTheAgentOwner(): void {
        $shared = $this->create($this->vera, 'shared', $this->project->id);
        $this->result($this->agentOwner, 'chats.join', ['chat' => $shared]);

        // spec: brief/models.md#команды-model-и-effort — a user chooses where they write: oleg only reads this project
        self::assertSame(['project' => $this->project->id, 'model' => 'openrouter/some-model', 'effort' => 'high', 'usage' => null, 'context' => null, 'choice' => null], $this->result($this->oleg, 'chat.info', ['chat' => $shared]));
        self::assertSame(
            ['project' => $this->project->id, 'model' => 'openrouter/some-model', 'effort' => 'high', 'usage' => ['day' => 1.2346], 'context' => null, 'choice' => ['model' => null, 'effort' => null]],
            $this->result($this->agentOwner, 'chat.info', ['chat' => $shared]),
        );
        self::assertEquals([EffortScope::project($this->project->id), EffortScope::project($this->project->id)], $this->scopes, 'a shared chat takes the scope of its project');

        $this->scopes = [];
        $own = $this->result($this->agentOwner, 'chat.info', ['chat' => 'ws:p' . $this->agentOwner->id]);
        self::assertArrayHasKey('project', $own);
        self::assertSame([null, 'high'], [$own['project'], $own['effort'] ?? null]);
        self::assertEquals([EffortScope::member($this->agentOwner->id)], $this->scopes, 'a personal chat without a conversation — the member\'s own');
        $private = $this->create($this->agentOwner, 'private', null);
        $this->result($this->agentOwner, 'chat.info', ['chat' => $private]);
        self::assertNull($this->conversations->openId('ws', 'ws:p' . $this->agentOwner->id), 'reading the header opens no conversation');
        self::assertNull($this->conversations->openId('ws', $private));

        // a conversation switched into the project: its project and its scope
        $talk = $this->conversations->openConversation($this->agentOwner->id, 'ws', 'ws:p' . $this->agentOwner->id);
        $this->conversations->setContext($talk, 'project:' . $this->project->id);
        $this->scopes = [];
        self::assertSame($this->project->id, $this->result($this->agentOwner, 'chat.info', ['chat' => 'ws:p' . $this->agentOwner->id])['project'] ?? null);
        self::assertEquals([EffortScope::project($this->project->id)], $this->scopes);

        // an unset model is null, not an empty name
        $this->model = '';
        $unset = $this->result($this->agentOwner, 'chat.info', ['chat' => $shared]);
        self::assertArrayHasKey('model', $unset);
        self::assertNull($unset['model']);

        self::assertSame(-32004, $this->refusal($this->oleg, 'chat.info', ['chat' => 'ws:p' . $this->agentOwner->id]));
        self::assertSame(-32004, $this->refusal($this->oleg, 'chat.info', ['chat' => 'ws:c999']));
    }

    /** spec: brief/models.md#модель-чата — the agent owner picks the model of a chat out of the lists */
    public function testTheAgentOwnerChoosesTheModelOfAChat(): void {
        $shared = $this->create($this->vera, 'shared', $this->project->id);
        $this->result($this->agentOwner, 'chats.join', ['chat' => $shared]);
        $items = [['model' => 'openrouter:acme/main', 'roles' => ['main']], ['model' => 'openrouter:acme/strong', 'roles' => ['strong']]];

        self::assertTrue(in_array('model', (array) ($this->result($this->agentOwner, 'app.hello')['features'] ?? []), true));
        self::assertSame(['items' => $items, 'choice' => null, 'efforts' => ['none', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'], 'effort' => null, 'categories' => []], $this->result($this->agentOwner, 'chat.models', ['chat' => $shared]));

        self::assertSame(['model' => 'openrouter:acme/strong'], $this->result($this->agentOwner, 'chat.model', ['chat' => $shared, 'model' => 'openrouter:acme/strong']));
        self::assertSame(['ws' . "\0" . $shared . "\0" => 'openrouter:acme/strong'], $this->chatModels->models, 'kept by the place of the chat');
        $info = $this->result($this->agentOwner, 'chat.info', ['chat' => $shared]);
        self::assertSame(['openrouter:acme/strong', ['model' => 'openrouter:acme/strong', 'effort' => null]], [$info['model'] ?? null, $info['choice'] ?? null], 'the header shows the chosen model');
        self::assertSame('openrouter:acme/strong', $this->result($this->agentOwner, 'chat.models', ['chat' => $shared])['choice'] ?? null);
        $own = $this->result($this->agentOwner, 'chat.info', ['chat' => 'ws:p' . $this->agentOwner->id]);
        self::assertSame(['openrouter/some-model', ['model' => null, 'effort' => null]], [$own['model'] ?? null, $own['choice'] ?? null], 'another chat goes by the roles');

        self::assertSame(['model' => null], $this->result($this->agentOwner, 'chat.model', ['chat' => $shared, 'model' => null]));
        self::assertSame([], $this->chatModels->models);

        // what is not in the lists, and a call without the model
        self::assertSame(-32602, $this->refusal($this->agentOwner, 'chat.model', ['chat' => $shared, 'model' => 'openrouter:acme/other']));
        self::assertSame(-32602, $this->refusal($this->agentOwner, 'chat.model', ['chat' => $shared]));
        self::assertSame(-32602, $this->refusal($this->agentOwner, 'chat.model', ['chat' => $shared, 'model' => 7]));
        // without the permission models the model is neither seen nor chosen
        $this->withoutModels(function () use ($shared): void {
            self::assertFalse(in_array('model', (array) ($this->result($this->vera, 'app.hello')['features'] ?? []), true));
            self::assertSame(-32003, $this->refusal($this->vera, 'chat.models', ['chat' => $shared]));
            self::assertSame(-32003, $this->refusal($this->vera, 'chat.model', ['chat' => $shared, 'model' => 'openrouter:acme/strong']));
        });
        // with it, but only reading the chat: nothing is chosen there
        self::assertSame(-32003, $this->refusal($this->oleg, 'chat.models', ['chat' => $shared]));
        self::assertSame(-32003, $this->refusal($this->oleg, 'chat.model', ['chat' => $shared, 'model' => 'openrouter:acme/strong']));
        // a chat one does not read is not there
        self::assertSame(-32004, $this->refusal($this->oleg, 'chat.model', ['chat' => 'ws:p' . $this->agentOwner->id, 'model' => 'openrouter:acme/strong']));
        self::assertSame([], $this->chatModels->models);
    }

    /** spec: brief/models.md#усилие-чата — the effort of a chat is a level, or left to the roles */
    public function testTheEffortOfAChatIsChosenAndGivenBack(): void {
        $own = 'ws:p' . $this->agentOwner->id;

        self::assertSame(['effort' => 'xhigh'], $this->result($this->agentOwner, 'chat.effort', ['chat' => $own, 'effort' => 'xhigh']));
        self::assertSame(['ws' . "\0" . $own . "\0" => 'xhigh'], $this->chatEfforts->efforts);
        $info = $this->result($this->agentOwner, 'chat.info', ['chat' => $own]);
        self::assertSame(['xhigh', ['model' => null, 'effort' => 'xhigh']], [$info['effort'] ?? null, $info['choice'] ?? null], 'the header shows the chosen effort');
        self::assertSame('xhigh', $this->result($this->agentOwner, 'chat.models', ['chat' => $own])['effort'] ?? null);

        self::assertSame(['effort' => null], $this->result($this->agentOwner, 'chat.effort', ['chat' => $own, 'effort' => null]));
        self::assertSame([], $this->chatEfforts->efforts);
        self::assertSame('high', $this->result($this->agentOwner, 'chat.info', ['chat' => $own])['effort'] ?? null, 'the effort of the main role again');

        self::assertSame(-32602, $this->refusal($this->agentOwner, 'chat.effort', ['chat' => $own, 'effort' => 'enormous']));
        self::assertSame(-32602, $this->refusal($this->agentOwner, 'chat.effort', ['chat' => $own]));
        $this->withoutModels(fn() => self::assertSame(-32003, $this->refusal($this->vera, 'chat.effort', ['chat' => 'ws:p' . $this->vera->id, 'effort' => 'high'])));
        self::assertSame([], $this->chatEfforts->efforts);
    }

    /** Runs a check while the role of the users has no permission models. */
    private function withoutModels(\Closure $check): void {
        $before = $this->vera->role->granted();
        \OpenCCK\Domain\Entity\Role::define($this->vera->role->value, $this->vera->role->title(), $this->vera->role->position(), array_values(array_filter($before, static fn(\OpenCCK\Domain\Entity\Permission $p): bool => $p !== \OpenCCK\Domain\Entity\Permission::Models)));
        try {
            $check();
        } finally {
            \OpenCCK\Domain\Entity\Role::define($this->vera->role->value, $this->vera->role->title(), $this->vera->role->position(), $before);
        }
    }

    /** spec: brief/models.md#команды-model-и-effort — the permission models (a user has it) lets a member choose, and see what is chosen */
    public function testAMemberWithThePermissionModelsChoosesToo(): void {
        $before = $this->vera->role->granted();
        self::assertContains(\OpenCCK\Domain\Entity\Permission::Models, $before, 'the starting role of the users has it');
        try {
            $own = 'ws:p' . $this->vera->id;
            self::assertTrue(in_array('model', (array) ($this->result($this->vera, 'app.hello')['features'] ?? []), true));
            self::assertSame(['model' => 'openrouter:acme/strong'], $this->result($this->vera, 'chat.model', ['chat' => $own, 'model' => 'openrouter:acme/strong']));
            self::assertSame(['effort' => 'low'], $this->result($this->vera, 'chat.effort', ['chat' => $own, 'effort' => 'low']));
            $info = $this->result($this->vera, 'chat.info', ['chat' => $own]);
            self::assertSame(['openrouter:acme/strong', 'low', ['model' => 'openrouter:acme/strong', 'effort' => 'low']], [$info['model'] ?? null, $info['effort'] ?? null, $info['choice'] ?? null]);
            self::assertNull($info['usage'] ?? null, 'the spend stays the agent owner\'s');
        } finally {
            \OpenCCK\Domain\Entity\Role::define($this->vera->role->value, $this->vera->role->title(), $this->vera->role->position(), $before);
        }
    }

    /**
     * spec: brief/models.md#модель-чата-по-категориям — the other categories in the menu of a chat
     * spec: brief/client-app.md#сведения-для-шапки-чата — a change made anywhere reaches the devices of the chat
     */
    public function testAChatIsGivenAModelOfAnotherCategoryAndItsReadersAreTold(): void {
        $shared = $this->create($this->vera, 'shared', $this->project->id);
        $listed = $this->listed;
        $listed->useCategories(static fn(string $category): array => $category === 'speech' ? ['parakeet:unified-asr-0.6b', 'nemotron:asr-streaming-0.6b'] : []);
        $listed->onChange($this->protocol->choiceChanged(...));
        $this->told = [];

        self::assertSame([['category' => 'speech', 'items' => ['parakeet:unified-asr-0.6b', 'nemotron:asr-streaming-0.6b'], 'choice' => null]], $this->result($this->vera, 'chat.models', ['chat' => $shared])['categories'] ?? null);
        self::assertSame(['model' => 'nemotron:asr-streaming-0.6b'], $this->result($this->vera, 'chat.model', ['chat' => $shared, 'model' => 'nemotron:asr-streaming-0.6b', 'category' => 'speech']));
        self::assertSame([['category' => 'speech', 'items' => ['parakeet:unified-asr-0.6b', 'nemotron:asr-streaming-0.6b'], 'choice' => 'nemotron:asr-streaming-0.6b']], $this->result($this->vera, 'chat.models', ['chat' => $shared])['categories'] ?? null);
        self::assertSame(self::sorted([$this->agentOwner->id, $this->vera->id, $this->roman->id, $this->oleg->id]), $this->toldChoice(), 'everyone who sees the chat in the list, readers too');

        self::assertSame(-32602, $this->refusal($this->vera, 'chat.model', ['chat' => $shared, 'model' => 'parakeet:unified-asr-0.6b', 'category' => 'sleep']));
        self::assertSame(-32602, $this->refusal($this->vera, 'chat.model', ['chat' => $shared, 'model' => 'openrouter:acme/main', 'category' => 'speech']));
        self::assertSame(-32003, $this->refusal($this->oleg, 'chat.model', ['chat' => $shared, 'model' => 'parakeet:unified-asr-0.6b', 'category' => 'speech']), 'a reader chooses nothing');
        // a change from a messenger or the agent is told the same way
        $this->told = [];
        $listed->chooseIn($this->vera, 'speech', 'ws', $shared, '', null);
        self::assertContains($this->vera->id, $this->toldChoice());
    }

    /** @return list<int> the members told `chat.choice`, each once */
    private function toldChoice(): array {
        $ids = [];
        foreach ($this->told as [$id, $method]) {
            if ($method === 'chat.choice') {
                $ids[] = $id;
            }
        }
        return self::sorted(array_values(array_unique($ids)));
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private static function sorted(array $ids): array {
        sort($ids);
        return $ids;
    }

    public function testTheModelOfAPlaceIsKeptByThePlaceItself(): void {
        self::assertSame(['telegram', '-100123', '7'], \OpenCCK\App\Api\AppChatModel::place('telegram:-100123#7'));
        self::assertSame(['ws', 'ws:c5', ''], \OpenCCK\App\Api\AppChatModel::place('ws:c5'));
    }

    /** spec: brief/agent-loop.md#точка-сжатия-чата — how full the conversation is and its point: to who may set it */
    public function testTheHeaderTellsTheContextOfTheConversationToWhoChoosesInTheChat(): void {
        $shared = $this->create($this->vera, 'shared', $this->project->id);
        $context = function (Member $m) use ($shared): mixed {
            $info = $this->result($m, 'chat.info', ['chat' => $shared]);
            self::assertArrayHasKey('context', $info);
            return $info['context'];
        };

        self::assertNull($context($this->agentOwner), 'no conversation yet');
        $talk = $this->conversations->openConversation($this->vera->id, 'ws', $shared);
        $empty = ['used' => null, 'limit' => 98_304, 'window' => 1_000_000, 'known' => true, 'value' => null, 'source' => 'default', 'moved' => null, 'held' => null, 'can' => true];
        $seen = ['can' => false] + $empty;
        self::assertEquals($seen, $context($this->agentOwner), 'a conversation without a recorded call; the agent owner is not in this chat');
        self::assertEquals($empty, $context($this->vera), 'she writes here and may choose the model');

        $this->calls->record(new LlmCall($talk, 'agent', 'big/model', null, null, 1000, 10, 3000, 5, 0, null, 1));
        $this->calls->record(new LlmCall($talk, 'compaction', 'cheap/model', null, null, 90_000, 10, 0, 5, 0, null, 1));
        $this->calls->record(new LlmCall($talk, 'agent', 'big/model', null, 'timeout', 0, 10, 0, 5, 0, null, 1));
        $count = count($this->calls->calls);
        // the prompt is input, cache read and cache write together
        self::assertEquals(['used' => 4005] + $seen, $context($this->agentOwner));
        self::assertEquals(['used' => 4005] + $empty, $context($this->vera));
        self::assertNull($context($this->oleg), 'a reader chooses nothing');
        self::assertNull($this->result($this->vera, 'chat.info', ['chat' => $shared])['usage'], 'the spend stays the agent owner\'s');
        self::assertSame($count, count($this->calls->calls), 'reading the header records nothing');
        self::assertSame($talk, $this->conversations->openId('ws', $shared));
    }

    /** spec: brief/agent-loop.md#точка-сжатия-чата */
    public function testTheCompactionPointOfAChatIsSetFromTheApp(): void {
        $shared = $this->create($this->vera, 'shared', $this->project->id);
        $this->conversations->openConversation($this->vera->id, 'ws', $shared);
        self::assertContains('compaction', (array) ($this->result($this->vera, 'app.hello')['features'] ?? []));
        $this->told = [];

        $set = $this->result($this->vera, 'chat.compaction', ['chat' => $shared, 'value' => '40%'])['context'] ?? null;
        self::assertIsArray($set);
        self::assertSame([400_000, '40%', 'chat'], [$set['limit'] ?? null, $set['value'] ?? null, $set['source'] ?? null]);
        self::assertContains($this->roman->id, $this->toldChoice(), 'the devices read the header again');

        foreach (['abc', '200%', 40, ['40%'], str_repeat('1', 17)] as $bad) {
            self::assertSame(-32602, $this->refusal($this->vera, 'chat.compaction', ['chat' => $shared, 'value' => $bad]));
        }
        self::assertSame(-32602, $this->refusal($this->vera, 'chat.compaction', ['chat' => $shared]), 'no value is no choice');
        self::assertSame(-32003, $this->refusal($this->oleg, 'chat.compaction', ['chat' => $shared, 'value' => 'auto']));
        $back = (array) ($this->result($this->vera, 'chat.compaction', ['chat' => $shared, 'value' => null])['context'] ?? null);
        self::assertSame('default', $back['source'] ?? null);

        // spec: brief/agent-loop.md#уровни-точки-сжатия — one value for all private chats of the member
        self::assertSame(-32602, $this->refusal($this->vera, 'chat.compaction', ['chat' => $shared, 'value' => '40%', 'mine' => true]), 'a shared chat is nobody\'s own');
        $own = 'ws:p' . $this->vera->id;
        $this->conversations->setPrivateChat($this->conversations->openConversation($this->vera->id, 'ws', $own), true);
        $this->result($this->vera, 'chat.compaction', ['chat' => $own, 'value' => 'auto']);
        $mine = (array) ($this->result($this->vera, 'chat.compaction', ['chat' => $own, 'value' => '30%', 'mine' => true])['context'] ?? null);
        self::assertSame(['30%', 'member'], [$mine['value'] ?? null, $mine['source'] ?? null], 'the value of this chat gives way');
    }

    /** spec: brief/client-app.md#расход-беседы */
    public function testTheSpendOfTheConversationGoesToTheAgentOwnerWhoReadsTheChat(): void {
        $conversations = new \OpenCCK\Test\Support\InMemoryConversationRepository();
        $this->protocol->useInfo(new AppChatInfo($this->chatRows, $this->projects, $conversations, new ConversationContexts($conversations, $this->projects),
            static fn(?EffortScope $scope): string => 'high', static fn(): string => 'a/m', static fn(): float => 1.0,
            spentIn: static fn(int $conversation): array => ['usd' => 0.038512, 'unknown' => 2]));
        $own = 'ws:p' . $this->agentOwner->id;
        $info = $this->result($this->agentOwner, 'chat.info', ['chat' => $own]);
        self::assertNull($info['spend'], 'no conversation yet');
        self::assertSame(['day' => 1.0], $info['usage'], 'what a released client reads stays');
        $conversations->openConversation($this->agentOwner->id, 'ws', $own);
        $info = $this->result($this->agentOwner, 'chat.info', ['chat' => $own]);
        self::assertSame(['usd' => 0.0385, 'unknown' => 2], $info['spend']);

        $mine = 'ws:p' . $this->roman->id;
        $conversations->openConversation($this->roman->id, 'ws', $mine);
        $info = $this->result($this->roman, 'chat.info', ['chat' => $mine]);
        self::assertNull($info['spend'], 'the spend is the agent owner\'s to see');
    }
}
