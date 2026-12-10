<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Mercurius\Device\MethodNotFound;
use Mercurius\Device\RpcError;
use Mercurius\Messenger\ChatType;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Api\AppChats;
use OpenCCK\App\Api\AppHistory;
use OpenCCK\App\Api\AppProtocol;
use OpenCCK\App\Service\GroupGate;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Test\Support\InMemoryAppChatRepository;
use OpenCCK\Test\Support\InMemoryAppMessageRepository;
use OpenCCK\Test\Support\InMemoryGroupRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use OpenCCK\Test\Support\RecordingConnection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * spec: brief/client-app.md#протокол-клиентского-приложения — the methods of the client app over the device entrance
 * spec: brief/client-app.md#досылка-и-квитанции — receipts, repeats and the replay of events
 */
final class AppProtocolTest extends TestCase {
    private InMemoryMemberRepository $members;
    private InMemoryProjectRepository $projects;
    private InMemoryGroupRepository $groups;
    private InMemoryAppChatRepository $chatRows;
    private AppChats $chats;
    private WebsocketMessenger $messenger;
    private AppProtocol $protocol;
    private Member $agentOwner;
    private Member $roman;
    private Member $vera;
    private Member $oleg;
    private Project $project;
    /** @var list<IncomingMessage> */
    private array $heard = [];
    /** @var list<array{int, string}> member and chat of every stop */
    private array $stops = [];
    private ?int $startedBy = null;
    private float $now = 1000.0;

    protected function setUp(): void {
        parent::setUp();
        $this->members = new InMemoryMemberRepository();
        $this->agentOwner = $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->roman = $this->person('77', 'Roman');
        $this->vera = $this->person('78', 'Vera');
        $this->oleg = $this->person('79', 'Oleg');
        $this->projects = new InMemoryProjectRepository();
        $this->groups = new InMemoryGroupRepository();
        $this->chatRows = new InMemoryAppChatRepository();
        $this->chats = new AppChats($this->chatRows, $this->projects, $this->groups, $this->members, new NullLogger());
        $history = new AppHistory(new InMemoryAppMessageRepository(), 'Mercurius', $this->chatRows);
        $this->messenger = new WebsocketMessenger();
        $this->messenger->useAudience($this->chats->audience(...));
        $this->messenger->useKinds($this->chats->kind(...));
        $this->messenger->useRecorder($history->sent(...));
        $this->protocol = new AppProtocol(
            $this->chats,
            $history,
            $this->messenger,
            function (IncomingMessage $m): void {
                $this->heard[] = $m;
            },
            new NullLogger(),
            ['ws', 'telegram'],
            function (Member $m, string $chat): bool {
                $this->stops[] = [$m->id, $chat];
                return true;
            },
            fn(string $chat): ?int => $this->startedBy,
            fn(): float => $this->now,
            new \OpenCCK\App\Api\AppLayouts(new \OpenCCK\Test\Support\InMemoryAppLayoutRepository(), $this->chats, new NullLogger()),
        );
        // Roman owns the project, Vera and Oleg write in it
        $this->project = $this->projects->create('Work', 'goal', $this->roman->id);
        $this->projects->share($this->project->id, $this->vera->id, 'write', $this->roman->id);
        $this->projects->share($this->project->id, $this->oleg->id, 'write', $this->roman->id);
    }

    private function person(string $id, string $name): Member {
        $m = $this->members->createVisitor('telegram', $id, $name);
        return $this->members->decideVisitor($m->id, Role::user(), MemberStatus::Active) ?? $m;
    }

    private function call(Member $m, string $method, mixed $params = [], int $device = 1): mixed {
        return $this->protocol->call($m, $device, $method, $params);
    }

    /** @return array{int, string} the code and the message of the refusal */
    private function refusal(Member $m, string $method, mixed $params = [], int $device = 1): array {
        try {
            $this->call($m, $method, $params, $device);
        } catch (RpcError $e) {
            return [$e->getCode(), $e->getMessage()];
        }
        self::fail('No refusal of ' . $method);
    }

    /** @return array<array-key, mixed> the result of a call that answers with an object */
    private function result(Member $m, string $method, mixed $params = [], int $device = 1): array {
        $result = $this->call($m, $method, $params, $device);
        self::assertIsArray($result);
        return $result;
    }

    /** A new chat: its id. */
    private function create(Member $m, string $kind, ?int $project, string $title = 'Chat'): string {
        $id = $this->result($m, 'chats.create', ['kind' => $kind, 'project' => $project, 'title' => $title])['id'] ?? null;
        self::assertIsString($id);
        return $id;
    }

    /**
     * @param array<array-key, mixed> $page
     * @return list<array<array-key, mixed>>
     */
    private static function items(array $page, string $key = 'items'): array {
        $items = $page[$key] ?? null;
        self::assertIsArray($items);
        return array_values(array_filter($items, 'is_array'));
    }

    private function connect(Member $m): RecordingConnection {
        $c = new RecordingConnection();
        $this->messenger->attach('ws:p' . $m->id, $c);
        return $c;
    }

    public function testHelloNamesProtocolEpochAndLimits(): void {
        $hello = $this->call($this->vera, 'app.hello');

        self::assertSame([
            'protocol' => 1,
            'epoch' => $this->messenger->epoch(),
            'member' => ['id' => $this->vera->id, 'name' => 'Vera'],
            'messengers' => ['ws', 'telegram'],
            'limits' => ['text' => 65536, 'files' => 10, 'page' => 100, 'chats' => 500],
            'rights' => ['agentOwner' => false],
        ], $hello);
        self::assertSame(['agentOwner' => true], $this->result($this->agentOwner, 'app.hello')['rights'] ?? null);
    }

    public function testSubmitToOwnPrivateAndToAppChat(): void {
        $private = $this->create($this->vera, 'private', null);
        $shared = $this->create($this->vera, 'shared', $this->project->id);

        $own = $this->call($this->vera, 'chat.submit', ['chat' => 'ws:p' . $this->vera->id, 'text' => 'hi', 'clientId' => 'a1']);
        $this->call($this->vera, 'chat.submit', ['chat' => $private, 'text' => 'notes', 'clientId' => 'a2']);
        $this->call($this->vera, 'chat.submit', ['chat' => $shared, 'text' => 'team', 'clientId' => 'a3']);

        self::assertIsArray($own);
        self::assertFalse($own['duplicate']);
        self::assertSame($this->heard[0]->messageId, $own['ack']);
        self::assertSame(
            [['ws:p' . $this->vera->id, true, 'p' . $this->vera->id], [$private, true, 'p' . $this->vera->id], [$shared, false, 'p' . $this->vera->id]],
            array_map(static fn(IncomingMessage $m): array => [$m->chatId, $m->isPrivateChat, $m->userId], $this->heard),
        );
        self::assertSame(ChatType::Group, $this->heard[2]->chatKind);
        $items = self::items($this->result($this->vera, 'chat.history', ['chat' => $shared]));
        self::assertSame([['team', 'person', $this->vera->id]], array_map(static fn(array $i): array => [$i['text'] ?? null, $i['author'] ?? null, $i['member'] ?? null], $items));
        self::assertNotNull($this->chatRows->find((int) substr($shared, 4))?->lastMessageAt, 'the list of chats is ordered by the last message');
    }

    public function testSubmitTwiceWithSameClientIdRunsOnce(): void {
        $first = $this->call($this->vera, 'chat.submit', ['chat' => 'ws:p' . $this->vera->id, 'text' => 'hi', 'clientId' => 'same']);
        $second = $this->call($this->vera, 'chat.submit', ['chat' => 'ws:p' . $this->vera->id, 'text' => 'hi', 'clientId' => 'same']);

        self::assertCount(1, $this->heard);
        self::assertIsArray($first);
        self::assertSame(['ack' => $first['ack'], 'duplicate' => true], $second);
        self::assertCount(1, self::items($this->result($this->vera, 'chat.history', ['chat' => 'ws:p' . $this->vera->id])), 'one message in the history');
    }

    public function testSubmitToChatWithoutWriteIsNotFound(): void {
        $foreign = $this->create($this->roman, 'private', null);
        $own = $this->create($this->vera, 'private', null);
        $this->call($this->vera, 'chats.archive', ['chat' => $own]);
        $vera = $this->connect($this->vera);

        self::assertSame(-32004, $this->refusal($this->vera, 'chat.submit', ['chat' => $foreign, 'text' => 'x', 'clientId' => 'a'])[0]);
        self::assertSame(-32004, $this->refusal($this->vera, 'chat.submit', ['chat' => 'ws:p' . $this->roman->id, 'text' => 'x', 'clientId' => 'b'])[0]);
        self::assertSame(-32004, $this->refusal($this->vera, 'chat.submit', ['chat' => 'ws:c999', 'text' => 'x', 'clientId' => 'c'])[0]);
        self::assertSame(-32003, $this->refusal($this->vera, 'chat.submit', ['chat' => $own, 'text' => 'x', 'clientId' => 'd'])[0], 'an archived chat is read, not written');
        self::assertSame(-32602, $this->refusal($this->vera, 'chat.submit', ['chat' => 'ws:p' . $this->vera->id, 'text' => 'x'])[0], 'clientId is required');
        self::assertSame(-32602, $this->refusal($this->vera, 'chat.submit', ['chat' => 'ws:p' . $this->vera->id, 'text' => 'x', 'clientId' => 'bad id!'])[0]);

        self::assertSame([], $this->heard);
        self::assertSame([], array_filter($vera->frames, static fn(array $f): bool => ($f['type'] ?? null) === 'ack'), 'no receipt for a refused message');
    }

    public function testSinceAfterRestartNeedsSnapshot(): void {
        $chat = $this->create($this->vera, 'private', null);
        $this->messenger->send(new OutgoingMessage($chat, 'one'));
        $this->messenger->send(new OutgoingMessage($chat, 'two'));

        $events = self::items($this->result($this->vera, 'chat.since', ['chat' => $chat, 'seq' => 1, 'epoch' => $this->messenger->epoch()]), 'events');
        self::assertCount(1, $events);
        $payload = $events[0]['payload'] ?? null;
        self::assertIsArray($payload);
        self::assertSame([$chat, 2, 'message', 'two'], [$events[0]['chat'] ?? null, $events[0]['seq'] ?? null, $events[0]['type'] ?? null, $payload['text'] ?? null]);

        self::assertSame(['snapshot' => true], $this->call($this->vera, 'chat.since', ['chat' => $chat, 'seq' => 1, 'epoch' => 'another-start']));
        self::assertSame(-32004, $this->refusal($this->oleg, 'chat.since', ['chat' => $chat, 'seq' => 0, 'epoch' => $this->messenger->epoch()])[0]);
    }

    public function testRemovedMemberGetsNoEventsAndNotFound(): void {
        // Natalia has no access to the project: only the project owner may invite her
        $natalia = $this->person('80', 'Natalia');
        $chat = $this->create($this->roman, 'shared', $this->project->id);
        $this->call($this->roman, 'chats.invite', ['chat' => $chat, 'member' => $natalia->id]);
        $seen = $this->connect($natalia);
        $this->messenger->send(new OutgoingMessage($chat, 'before'));
        self::assertCount(1, $seen->frames);

        $this->call($natalia, 'chats.leave', ['chat' => $chat]);
        $this->messenger->send(new OutgoingMessage($chat, 'after'));

        self::assertCount(1, $seen->frames, 'no event after leaving');
        self::assertSame(-32004, $this->refusal($natalia, 'chat.since', ['chat' => $chat, 'seq' => 0, 'epoch' => $this->messenger->epoch()])[0]);
        self::assertSame(-32004, $this->refusal($natalia, 'chat.history', ['chat' => $chat])[0]);
        self::assertSame(-32004, $this->refusal($natalia, 'chat.submit', ['chat' => $chat, 'text' => 'x', 'clientId' => 'a'])[0]);
        // a reader of the project who is not a member of the chat reads it, but gets no live events
        $oleg = $this->connect($this->oleg);
        $this->messenger->send(new OutgoingMessage($chat, 'later'));
        self::assertSame([], $oleg->frames);
        self::assertSame(['before', 'after', 'later'], array_column(self::items($this->result($this->oleg, 'chat.history', ['chat' => $chat])), 'text'));
    }

    public function testSharedChatMessageIsAddressedUnlessMentionOnly(): void {
        $gate = new GroupGate($this->groups, $this->members, $this->messenger, '42', 'agent', null, new NullLogger());
        $gate->knowMention('ws', '@agent');
        $gate->addressedAlways(fn(IncomingMessage $m): bool => $this->chats->answersEvery($m->chatId));
        $chat = $this->create($this->vera, 'shared', $this->project->id);

        $this->call($this->vera, 'chat.submit', ['chat' => $chat, 'text' => 'hello', 'clientId' => 'a']);
        self::assertTrue($gate->addressed($this->heard[0]), 'every message of a shared chat');
        $this->call($this->vera, 'chats.mentionOnly', ['chat' => $chat, 'on' => true]);
        $this->call($this->vera, 'chat.submit', ['chat' => $chat, 'text' => 'hello', 'clientId' => 'b']);
        $this->call($this->vera, 'chat.submit', ['chat' => $chat, 'text' => '@agent hello', 'clientId' => 'c']);

        self::assertSame([false, true], [$gate->addressed($this->heard[1]), $gate->addressed($this->heard[2])], 'on mention only');
        $private = $this->create($this->vera, 'private', null);
        self::assertFalse($this->chats->answersEvery($private), 'a private chat goes past the group gate');
    }

    public function testStopStopsTheRunOfThatChat(): void {
        $chat = $this->create($this->vera, 'private', null);

        self::assertSame(['stopped' => true], $this->call($this->vera, 'chat.stop', ['chat' => $chat]));
        self::assertSame(['stopped' => true], $this->call($this->vera, 'chat.stop', ['chat' => 'ws:p' . $this->vera->id]));

        self::assertSame([[$this->vera->id, $chat], [$this->vera->id, 'ws:p' . $this->vera->id]], $this->stops);
        self::assertSame(-32004, $this->refusal($this->oleg, 'chat.stop', ['chat' => $chat])[0]);
    }

    public function testStopInSharedChatOnlyByAuthorOrOwners(): void {
        $chat = $this->create($this->vera, 'shared', $this->project->id);
        $this->call($this->oleg, 'chats.join', ['chat' => $chat]);

        // Oleg asked: Oleg, the project owner and the agent owner stop; the creator does not
        $this->startedBy = $this->oleg->id;
        self::assertSame([-32003, 'forbidden'], $this->refusal($this->vera, 'chat.stop', ['chat' => $chat]));
        foreach ([$this->oleg, $this->roman, $this->agentOwner] as $m) {
            self::assertSame(['stopped' => true], $this->call($m, 'chat.stop', ['chat' => $chat]));
        }
        // who asked is not known: the creator stops, another member does not
        $this->startedBy = null;
        self::assertSame(['stopped' => true], $this->call($this->vera, 'chat.stop', ['chat' => $chat]));
        self::assertSame(-32003, $this->refusal($this->oleg, 'chat.stop', ['chat' => $chat])[0]);
        self::assertCount(4, $this->stops);
    }

    public function testTooFrequentCallsAreRefused(): void {
        for ($i = 0; $i < 30; $i++) {
            $this->create($this->vera, 'private', null, 'Chat ' . $i);
        }
        self::assertSame([-32005, 'too often'], $this->refusal($this->vera, 'chats.create', ['kind' => 'private', 'title' => 'One more']));
        self::assertIsArray($this->call($this->vera, 'chats.create', ['kind' => 'private', 'title' => 'Another device'], 2), 'the bound is per device');

        for ($i = 0; $i < 120; $i++) {
            $this->call($this->vera, 'chat.history', ['chat' => 'ws:p' . $this->vera->id]);
        }
        self::assertSame([-32005, 'too often'], $this->refusal($this->vera, 'chat.since', ['chat' => 'ws:p' . $this->vera->id, 'seq' => 0, 'epoch' => 'x']));

        $this->now += 61.0;
        self::assertIsArray($this->call($this->vera, 'chats.create', ['kind' => 'private', 'title' => 'A minute later']));
    }

    public function testChatsAreListedAndManaged(): void {
        $changed = [];
        $this->protocol->attach($this->vera->id, function (string $method, mixed $params) use (&$changed): bool {
            $changed[] = $method;
            return true;
        });
        $created = $this->result($this->vera, 'chats.create', ['kind' => 'shared', 'project' => $this->project->id, 'title' => 'Site']);
        $chat = $created['id'] ?? null;
        self::assertIsString($chat);
        self::assertSame(['id' => $chat, 'kind' => 'shared', 'project' => $this->project->id, 'title' => 'Site', 'mentionOnly' => false, 'archived' => false, 'lastMessageAt' => null, 'canWrite' => true], $created);

        self::assertSame(['ok' => true], $this->call($this->vera, 'chats.rename', ['chat' => $chat, 'title' => 'Shop']));
        self::assertSame(['ok' => true], $this->call($this->vera, 'chats.archive', ['chat' => $chat, 'archived' => true]));
        self::assertSame(['Shop'], array_column(self::items($this->result($this->vera, 'chats.list', ['archived' => true])), 'title'));
        self::assertSame(['items' => []], $this->call($this->vera, 'chats.list', ['archived' => false]));
        self::assertSame(['ok' => true], $this->call($this->vera, 'chats.delete', ['chat' => $chat]));
        self::assertSame(['chats.changed', 'chats.changed', 'chats.changed', 'chats.changed'], $changed);

        self::assertSame([-32602, 'title'], $this->refusal($this->vera, 'chats.create', ['kind' => 'private', 'title' => '']));
        self::assertSame(-32004, $this->refusal($this->vera, 'chats.rename', ['chat' => $chat, 'title' => 'x'])[0]);
        self::assertSame(-32602, $this->refusal($this->vera, 'chats.rename', ['chat' => 5, 'title' => 'x'])[0]);
    }

    public function testUnknownMethodIsMethodNotFound(): void {
        $this->expectException(MethodNotFound::class);
        $this->call($this->vera, 'manage.skills', []);
    }

    /** spec: brief/client-app.md#протокол-клиентского-приложения — the question is a chat event too */
    public function testAMessageOfAMemberReachesTheOtherMembersLive(): void {
        $shared = $this->create($this->vera, 'shared', $this->project->id);
        $this->call($this->oleg, 'chats.join', ['chat' => $shared]);
        $oleg = $this->connect($this->oleg);

        $this->call($this->vera, 'chat.submit', ['chat' => $shared, 'text' => 'вопрос', 'clientId' => 'secret1']);

        $messages = array_values(array_filter($oleg->frames, static fn(array $f): bool => ($f['type'] ?? null) === 'message'));
        self::assertCount(1, $messages);
        self::assertSame(['вопрос', 'p' . $this->vera->id, $this->vera->id], [$messages[0]['text'] ?? null, $messages[0]['from'] ?? null, $messages[0]['member'] ?? null]);
        self::assertStringNotContainsString('secret1', (string) json_encode($oleg->frames));
        self::assertCount(1, self::items($this->result($this->vera, 'chat.history', ['chat' => $shared])), 'kept once');
    }

    /** probing chats one may not read is bounded like reading them */
    public function testTheBoundComesBeforeTheRights(): void {
        for ($i = 0; $i < 120; $i++) {
            self::assertSame(-32004, $this->refusal($this->vera, 'chat.history', ['chat' => 'ws:p999999'])[0]);
        }
        self::assertSame([-32005, 'too often'], $this->refusal($this->vera, 'chat.since', ['chat' => 'ws:p999999', 'seq' => 0, 'epoch' => 'x']));
    }

    public function testWritingAndManagingAreBoundedToo(): void {
        $own = 'ws:p' . $this->vera->id;
        for ($i = 0; $i < 60; $i++) {
            $this->call($this->vera, 'chat.submit', ['chat' => $own, 'text' => 'm' . $i, 'clientId' => 'k' . $i]);
        }
        self::assertSame([-32005, 'too often'], $this->refusal($this->vera, 'chat.submit', ['chat' => $own, 'text' => 'more', 'clientId' => 'k99']));

        $shared = $this->create($this->vera, 'shared', $this->project->id);
        for ($i = 0; $i < 29; $i++) {
            $this->call($this->vera, 'chats.rename', ['chat' => $shared, 'title' => 'T' . $i]);
        }
        self::assertSame([-32005, 'too often'], $this->refusal($this->vera, 'chats.rename', ['chat' => $shared, 'title' => 'again']));
    }

    /** spec: brief/client-app.md#раскладка-панелей — one layout per member and project, on every device */
    public function testALayoutIsKeptPerProjectAndToldToOtherDevices(): void {
        $told = [];
        $this->protocol->attach($this->vera->id, function (string $method, mixed $params) use (&$told): bool {
            $told[] = [$method, $params];
            return true;
        });
        $chat = $this->create($this->vera, 'shared', $this->project->id);
        $layout = ['schema' => 1, 'panes' => [['id' => 'a', 'chat' => $chat], ['id' => 'b', 'chat' => 'ws:p' . $this->vera->id]], 'tree' => ['root' => ['size' => 0.5]]];

        self::assertSame(['version' => 1], $this->call($this->vera, 'layout.put', ['project' => $this->project->id, 'layout' => $layout]));
        self::assertContains(['layout.changed', ['project' => $this->project->id, 'version' => 1]], $told);

        $got = $this->result($this->vera, 'layout.get', ['project' => $this->project->id]);
        self::assertSame($layout, $got['layout'] ?? null);
        self::assertSame(1, $got['version'] ?? null);
        self::assertEquals(new \stdClass(), $this->result($this->vera, 'layout.get', [])['layout'] ?? null, 'chats without a project have none yet');
    }

    public function testAPaneOfAChatNoLongerReadIsDroppedWhenGiven(): void {
        $chat = $this->create($this->vera, 'shared', $this->project->id);
        $layout = ['schema' => 1, 'panes' => [['id' => 'a', 'chat' => $chat]], 'tree' => ['x' => 1]];
        $this->call($this->vera, 'layout.put', ['project' => $this->project->id, 'layout' => $layout]);
        $this->call($this->vera, 'chats.leave', ['chat' => $chat]);
        $this->projects->unshare($this->project->id, $this->vera->id);
        $this->projects->share($this->project->id, $this->vera->id, 'read', $this->roman->id);
        $this->call($this->roman, 'chats.delete', ['chat' => $chat]);

        $got = $this->result($this->vera, 'layout.get', ['project' => $this->project->id]);
        /** @var mixed $layout */
        $layout = $got['layout'] ?? null;
        self::assertIsArray($layout);
        self::assertSame([], $layout['panes'] ?? null);
        self::assertSame(['a'], $got['dropped'] ?? null);
    }

    public function testALayoutIsCheckedAsUntrustedData(): void {
        $p = $this->project->id;
        $own = 'ws:p' . $this->vera->id;
        self::assertSame(-32602, $this->refusal($this->vera, 'layout.put', ['project' => $p, 'layout' => ['schema' => 0, 'panes' => [], 'tree' => []]])[0]);
        self::assertSame(-32602, $this->refusal($this->vera, 'layout.put', ['project' => $p, 'layout' => ['schema' => 1, 'panes' => [['id' => '../x', 'chat' => $own]], 'tree' => []]])[0]);
        self::assertSame(-32602, $this->refusal($this->vera, 'layout.put', ['project' => $p, 'layout' => ['schema' => 1, 'panes' => [], 'tree' => ['big' => str_repeat('x', 70000)]]])[0]);
        self::assertSame(-32003, $this->refusal($this->vera, 'layout.put', ['project' => $p, 'layout' => ['schema' => 1, 'panes' => [['id' => 'a', 'chat' => 'ws:p' . $this->roman->id]], 'tree' => []]])[0], 'a pane of a chat one does not read');
        $foreign = $this->projects->create('Secret', 'goal', $this->roman->id);
        self::assertSame(-32004, $this->refusal($this->vera, 'layout.get', ['project' => $foreign->id])[0]);
        self::assertSame(-32004, $this->refusal($this->vera, 'layout.put', ['project' => $foreign->id, 'layout' => ['schema' => 1, 'panes' => [], 'tree' => []]])[0]);
    }
}
