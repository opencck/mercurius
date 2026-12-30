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
 * spec: brief/client-app.md#устройство-протокола — the methods of the client app over the device entrance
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
    private \OpenCCK\App\Api\AppFiles $files;
    private \OpenCCK\App\Api\AppFileTickets $tickets;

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
        $this->files = new \OpenCCK\App\Api\AppFiles(clock: fn(): float => $this->now);
        $this->tickets = new \OpenCCK\App\Api\AppFileTickets(fn(): float => $this->now);
        $this->messenger->useRecorder(function (string $chat, array $frame) use ($history): void {
            $history->sent($chat, $frame);
            $this->files->recorded($chat, $frame);
        });
        $layouts = new \OpenCCK\App\Api\AppLayouts(new \OpenCCK\Test\Support\InMemoryAppLayoutRepository(), $this->chats, new NullLogger());
        $layouts->useJobs(static fn(Member $m, string $context): bool => $context === 'member:' . $m->id);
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
            $layouts,
            $this->files,
            $this->tickets,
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

    /** spec: brief/client-app.md#подробности-шага — no such step and no right to see it are answered alike */
    public function testWhatIsBehindAStepIsAskedByItsNumber(): void {
        $rows = new \OpenCCK\Test\Support\InMemoryRunStepRepository();
        $this->protocol->useSteps(new \OpenCCK\App\Api\AppSteps($rows, $this->chatRows, $this->projects));
        $chat = 'ws:p' . $this->roman->id;
        $rows->add(1, 'c', $chat, 's', false, [], 'member:' . $this->roman->id, ['files' => [], 'command' => 'ls']);
        $rows->add(1, 'c', $chat, 's', false, [], 'owners', ['files' => []]);

        self::assertSame('ls', $this->result($this->roman, 'chat.step', ['chat' => $chat, 'step' => 1])['command'] ?? null);
        // the end of an output is told only to a client that asks for the whole
        $rows->add(1, 'c', $chat, 's', false, [], 'member:' . $this->roman->id, ['files' => [], 'command' => 'make', 'exit' => 1, 'output' => ['a'], 'tail' => ['z'], 'total' => 30]);
        self::assertArrayNotHasKey('tail', $this->result($this->roman, 'chat.step', ['chat' => $chat, 'step' => 3]));
        self::assertSame(['z'], $this->result($this->roman, 'chat.step', ['chat' => $chat, 'step' => 3, 'full' => true])['tail'] ?? null);
        self::assertSame([], $this->result($this->roman, 'chat.step', ['chat' => $chat, 'step' => 1, 'full' => true])['tail'] ?? null, 'a step kept before the end was');
        self::assertSame(-32602, $this->refusal($this->roman, 'chat.step', ['chat' => $chat, 'step' => 3, 'full' => 'yes'])[0]);
        self::assertSame($this->refusal($this->roman, 'chat.step', ['chat' => $chat, 'step' => 99]), $this->refusal($this->vera, 'chat.step', ['chat' => $chat, 'step' => 3, 'full' => true], 2));
        $none = $this->refusal($this->roman, 'chat.step', ['chat' => $chat, 'step' => 99]);
        self::assertSame($none, $this->refusal($this->roman, 'chat.step', ['chat' => $chat, 'step' => 2]));
        self::assertSame($none, $this->refusal($this->vera, 'chat.step', ['chat' => $chat, 'step' => 1], 2));
        self::assertContains('steps', (array) ($this->result($this->roman, 'app.hello')['features'] ?? []));
    }

    /** spec: brief/client-app.md#подробности-шага — the steps of a run, read by its number */
    public function testTheStepsOfARunAreAskedByItsNumber(): void {
        try {
            $this->protocol->call($this->roman, 1, 'run.steps', ['run' => 1]);
            self::fail('a server that keeps no steps knows no such method');
        } catch (\Mercurius\Device\MethodNotFound) {
        }
        $rows = new \OpenCCK\Test\Support\InMemoryRunStepRepository();
        $steps = new \OpenCCK\App\Api\AppSteps($rows, $this->chatRows, $this->projects);
        $steps->useRuns(fn(int $run): ?int => $run === 7 ? $this->roman->id : null, static fn(): bool => false);
        $this->protocol->useSteps($steps);
        $rows->add(7, 'c', 'telegram:55', '', false, ['tool' => 'run_command', 'kind' => 'command'], 'member:' . $this->roman->id, ['files' => [], 'command' => 'ls', 'output' => ['a'], 'tail' => ['z'], 'total' => 30]);

        $told = $this->result($this->roman, 'run.steps', ['run' => 7]);
        self::assertSame([true, null, 's1', 'run_command'], [array_key_exists('chat', $told), $told['chat'], self::items($told, 'steps')[0]['step'] ?? null, self::items($told, 'steps')[0]['tool'] ?? null]);
        self::assertArrayNotHasKey('tail', $this->result($this->roman, 'run.step', ['run' => 7, 'step' => 1]));
        self::assertSame(['z'], $this->result($this->roman, 'run.step', ['run' => 7, 'step' => 1, 'full' => true])['tail'] ?? null);
        $none = $this->refusal($this->roman, 'run.steps', ['run' => 99]);
        self::assertSame($none, $this->refusal($this->vera, 'run.steps', ['run' => 7], 2), 'no run and no right are answered alike');
        self::assertSame($none, $this->refusal($this->vera, 'run.step', ['run' => 7, 'step' => 1], 2));
        self::assertSame(-32602, $this->refusal($this->roman, 'run.steps', ['run' => 'x'])[0]);
        $hello = $this->result($this->roman, 'app.hello');
        self::assertContains('runs', (array) ($hello['features'] ?? []));
        self::assertArrayNotHasKey('runLinks', $hello);
        // spec: brief/client-app.md#панель-просмотра — the client opens the links of the summaries of this agent itself
        $this->protocol->useRunLinks(['https://t.me/some_bot?startapp=run_', 'https://a.example/?run=']);
        self::assertSame(['https://t.me/some_bot?startapp=run_', 'https://a.example/?run='], $this->result($this->roman, 'app.hello')['runLinks'] ?? null);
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
            'limits' => ['upload' => 20_000_000, 'text' => 65536, 'files' => 10, 'page' => 100, 'chats' => 500],
            'rights' => ['agentOwner' => false],
            'manage' => [],
            'features' => ['members', 'bulk', 'newer', 'share', 'stream', 'mirror'],
        ], $hello);
        self::assertSame(['agentOwner' => true], $this->result($this->agentOwner, 'app.hello')['rights'] ?? null);
    }

    public function testPingAnswersEmpty(): void {
        self::assertSame([], $this->call($this->vera, 'app.ping'), 'the liveness check of a client that cannot ping the socket');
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

    /**
     * spec: brief/client-app.md#секрет-набранный-в-приложении — a secret typed in the app reaches the chat service
     *      only: the other devices, the replay and the history get the command with its value masked
     */
    public function testASecretOfACommandStaysOutOfTheHistoryAndTheEvents(): void {
        $device = $this->connect($this->vera);
        $personal = 'ws:p' . $this->vera->id;

        $this->call($this->vera, 'chat.submit', ['chat' => $personal, 'text' => '/secret db-password s3cr3t-value', 'clientId' => 's1']);
        $this->call($this->vera, 'chat.submit', ['chat' => $personal, 'text' => '/set OPENROUTER_API_KEY sk-or-v1-abcdef', 'clientId' => 's2']);

        self::assertSame('/secret db-password s3cr3t-value', $this->heard[0]->text, 'the chat service gets the value to keep it');
        $texts = array_map(static fn(array $i): mixed => $i['text'] ?? null, self::items($this->result($this->vera, 'chat.history', ['chat' => $personal])));
        self::assertSame(['/secret db-password •••', '/set OPENROUTER_API_KEY •••'], $texts);
        $seen = json_encode([$device->frames, $this->result($this->vera, 'chat.since', ['chat' => $personal, 'seq' => 0, 'epoch' => $this->messenger->epoch()])], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('s3cr3t-value', $seen);
        self::assertStringNotContainsString('sk-or-v1-abcdef', $seen);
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

        for ($i = 0; $i < AppProtocol::READS_PER_MINUTE; $i++) {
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
        self::assertSame(['id' => $chat, 'kind' => 'shared', 'project' => $this->project->id, 'title' => 'Site', 'mentionOnly' => false, 'mirror' => false, 'archived' => false, 'lastMessageAt' => null, 'canWrite' => true, 'canManage' => true, 'canShare' => false], $created);

        self::assertSame(['ok' => true], $this->call($this->vera, 'chats.mirror', ['chat' => $chat, 'on' => true]));
        self::assertSame(['ok' => true], $this->call($this->vera, 'chats.mirror', ['chat' => $chat, 'on' => false]));
        self::assertSame(['ok' => true], $this->call($this->vera, 'chats.rename', ['chat' => $chat, 'title' => 'Shop']));
        self::assertSame(['ok' => true], $this->call($this->vera, 'chats.archive', ['chat' => $chat, 'archived' => true]));
        self::assertSame(['Shop'], array_column(self::items($this->result($this->vera, 'chats.list', ['archived' => true])), 'title'));
        self::assertSame(['items' => []], $this->call($this->vera, 'chats.list', ['archived' => false]));
        self::assertSame(['ok' => true], $this->call($this->vera, 'chats.delete', ['chat' => $chat]));
        self::assertSame(array_fill(0, 6, 'chats.changed'), $changed, 'created, the mirror twice, renamed, archived, deleted');

        self::assertSame([-32602, 'title'], $this->refusal($this->vera, 'chats.create', ['kind' => 'private', 'title' => '']));
        self::assertSame(-32004, $this->refusal($this->vera, 'chats.rename', ['chat' => $chat, 'title' => 'x'])[0]);
        self::assertSame(-32602, $this->refusal($this->vera, 'chats.rename', ['chat' => 5, 'title' => 'x'])[0]);
    }

    /**
     * A dictation of the client app: the sound uploaded apart, recognised by the models of speech and given back as
     * text for the input; never a file of a message.
     *
     * @param list<string> $heard what each recognition gets
     */
    private function dictation(array &$heard, ?string $answer = 'Привет, мой ключ sk-or-v1-0123456789abcdef0123456789abcdef', bool $allowed = true): void {
        $this->protocol->useSpeech(static fn(): bool => true);
        $this->protocol->useDictation(new \OpenCCK\App\Api\AppDictation(
            $this->files,
            $this->messenger,
            static function (Member $m, string $bytes, string $name, ?string $model) use (&$heard, $answer): ?string {
                $heard[] = $model === null ? $bytes : $model . ':' . $bytes;
                return $answer;
            },
            static fn(Member $m): bool => $allowed,
            new NullLogger(),
        ));
    }

    /**
     * Announces and puts the bytes of an upload as the handler of the tickets does: the id of the upload.
     *
     * @param array<string, mixed> $params
     */
    private function uploaded(Member $m, array $params, string $bytes): string {
        $got = $this->result($m, 'files.upload', $params);
        $id = $got['file'] ?? null;
        self::assertIsString($id);
        $this->files->arrived($id, $this->messenger->keepUpload('p' . $m->id, 'a.webm', 'audio/webm', $bytes));
        return $id;
    }

    /** spec: brief/client-app.md#диктовка-удержанием-пробела — the text of a dictation goes to the input, masked */
    public function testADictationIsRecognisedIntoTextForTheInput(): void {
        $heard = [];
        $this->dictation($heard);
        self::assertContains('dictation', $this->features());
        $own = 'ws:p' . $this->vera->id;
        $id = $this->uploaded($this->vera, ['chat' => $own, 'name' => 'd.webm', 'size' => 5, 'mime' => 'audio/webm', 'dictation' => true, 'duration' => 3], 'sound');

        $text = $this->result($this->vera, 'speech.text', ['file' => $id])['text'] ?? null;

        self::assertSame(['sound'], $heard);
        self::assertIsString($text);
        self::assertStringStartsWith('Привет, мой ключ ', $text);
        self::assertStringNotContainsString('0123456789abcdef0123', $text, 'masked as the agent sees speech');
        self::assertSame(-32004, $this->refusal($this->vera, 'speech.text', ['file' => $id])[0], 'the sound is gone after its text');
        self::assertSame([], $this->heard, 'nothing reached the chat');
    }

    public function testASoundOfADictationIsNoFileOfAMessage(): void {
        $heard = [];
        $this->dictation($heard);
        $own = 'ws:p' . $this->vera->id;
        $id = $this->uploaded($this->vera, ['chat' => $own, 'name' => 'd.webm', 'size' => 5, 'mime' => 'audio/webm', 'dictation' => true], 'sound');

        self::assertSame(-32602, $this->refusal($this->vera, 'chat.submit', ['chat' => $own, 'text' => 'x', 'clientId' => 'd1', 'files' => [['file' => $id]]])[0]);
    }

    public function testADictationIsBoundedAndOnlyOfItsOwnMember(): void {
        $heard = [];
        $this->dictation($heard);
        $own = 'ws:p' . $this->vera->id;
        self::assertSame(-32602, $this->refusal($this->vera, 'files.upload', ['chat' => $own, 'name' => 'd.webm', 'size' => 2_000_001, 'mime' => 'audio/webm', 'dictation' => true])[0]);
        self::assertSame(-32602, $this->refusal($this->vera, 'files.upload', ['chat' => $own, 'name' => 'd.txt', 'size' => 5, 'mime' => 'text/plain', 'dictation' => true])[0]);
        $id = $this->uploaded($this->vera, ['chat' => $own, 'name' => 'd.webm', 'size' => 5, 'mime' => 'audio/webm', 'dictation' => true], 'sound');
        self::assertSame(-32004, $this->refusal($this->oleg, 'speech.text', ['file' => $id])[0], 'a sound of another member');
        $plain = $this->uploaded($this->vera, ['chat' => $own, 'name' => 'f.webm', 'size' => 5, 'mime' => 'audio/webm'], 'sound');
        self::assertSame(-32004, $this->refusal($this->vera, 'speech.text', ['file' => $plain])[0], 'an upload for a message is not a dictation');
        // two calls above and the rest here make the bound a minute of the device: the next one is refused
        for ($i = 0; $i < \OpenCCK\App\Api\AppDictation::PER_MINUTE - 2; $i++) {
            $this->refusal($this->vera, 'speech.text', ['file' => 'u0']);
        }
        self::assertSame([-32005, 'too often'], $this->refusal($this->vera, 'speech.text', ['file' => $id]));
    }

    /** spec: brief/client-app.md#потоковая-диктовка */
    public function testADictationStreamIsOfferedWhileAModelTakesItAndGivesTheText(): void {
        $heard = [];
        $this->dictation($heard);
        $model = null;
        $fed = '';
        $this->protocol->useSpeechStreams(new \OpenCCK\App\Api\AppSpeechStreams(
            static function () use (&$model): ?string {
                return $model;
            },
            static function (Member $m, string $ref) use (&$fed): \OpenCCK\Infrastructure\Media\SpeechStream {
                return new class ($fed) implements \OpenCCK\Infrastructure\Media\SpeechStream {
                    public function __construct(private string &$fed) {}
                    public function push(string $pcm): void {
                        $this->fed .= $pcm;
                    }
                    public function partial(): string {
                        return 'раз два';
                    }
                    public function finish(\Amp\Cancellation $cancellation): string {
                        return 'раз два три';
                    }
                    public function cancel(): void {}
                };
            },
            static fn(Member $m): bool => true,
            static function (string $ref, int $ms, ?string $error): void {},
            new NullLogger(),
        ));
        $features = fn(): array => (array) ($this->result($this->vera, 'app.hello')['features'] ?? []);
        self::assertNotContains('dictation.stream', $features());
        try {
            $this->call($this->vera, 'speech.stream.open', []);
            self::fail('a stream without a model that takes it');
        } catch (\Mercurius\Device\MethodNotFound) {
            // no method while no model takes a stream
        }
        $model = 'openai:gpt-live-transcribe';
        self::assertContains('dictation.stream', $features());

        $id = $this->result($this->vera, 'speech.stream.open', [])['stream'] ?? null;
        self::assertIsString($id);
        self::assertSame(['text' => 'раз два'], $this->result($this->vera, 'speech.stream.audio', ['stream' => $id, 'pcm' => base64_encode("\x01\x00\x02\x00")]));
        self::assertSame("\x01\x00\x02\x00", $fed);
        self::assertSame(-32602, $this->refusal($this->vera, 'speech.stream.audio', ['stream' => $id, 'pcm' => '***'])[0]);
        self::assertSame(-32004, $this->refusal($this->oleg, 'speech.stream.audio', ['stream' => $id, 'pcm' => 'AAA='])[0], 'a stream of another member');
        self::assertSame(['text' => 'раз два три'], $this->result($this->vera, 'speech.stream.close', ['stream' => $id]));
        self::assertSame(-32004, $this->refusal($this->vera, 'speech.stream.close', ['stream' => $id])[0]);
    }

    /**
     * spec: brief/client-app.md#живой-разговор — a conversation in a chat: each utterance is the member's message of that
     * chat, heard by the agent as typed; an answer is said aloud while a model of speech synthesis is set
     */
    public function testALiveConversationPutsWhatIsSaidIntoTheChat(): void {
        $this->protocol->useSpeech(static fn(): bool => true);
        $talks = new \OpenCCK\App\Api\AppConversations(
            static fn(): string => 'parakeet:unified-asr-0.6b',
            static fn(Member $m, string $ref): \OpenCCK\Infrastructure\Media\SpeechStream => new class implements \OpenCCK\Infrastructure\Media\SpeechStream {
                public function push(string $pcm): void {}
                public function partial(): string {
                    return 'какая';
                }
                public function finish(\Amp\Cancellation $cancellation): string {
                    return 'Какая завтра погода?';
                }
                public function cancel(): void {}
            },
            static fn(Member $m, string $chat): ?array => null,
            static fn(): bool => false,
            static fn(Member $m): bool => true,
            static function (string $ref, int $ms, ?string $error): void {},
            new NullLogger(),
        );
        $spoken = [];
        $this->protocol->useConversations($talks, static function (Member $m, string $text, ?string $model) use (&$spoken): array {
            $spoken[] = $text . ($model === null ? '' : ' @' . $model);
            return ['bytes' => 'OGG', 'type' => 'audio/ogg'];
        }, static fn(): bool => true, static fn(): array => ['openrouter:acme/voice', 'openai:tts', 'heygen/voice-1:free']);
        // spec: brief/client-app.md#голос-в-настройках-клиента — the model of a conversation is the server's stream
        self::assertSame(['model' => ['id' => 'parakeet:unified-asr-0.6b', 'title' => 'unified-asr-0.6b (parakeet)']], $this->result($this->vera, 'conversation.model'));
        // spec: brief/client-app.md#голос-в-настройках-клиента — the voices the device may choose among
        self::assertSame(['models' => [['id' => 'openrouter:acme/voice', 'title' => 'acme/voice (openrouter)'], ['id' => 'openai:tts', 'title' => 'tts (openai)'], ['id' => 'heygen/voice-1:free', 'title' => 'heygen/voice-1:free']]], $this->result($this->vera, 'speech.voices'));
        $features = $this->features();
        self::assertContains('conversation', $features);
        self::assertContains('conversation.voice', $features);
        self::assertNotContains('conversation.speakers', $features);

        $own = 'ws:p' . $this->vera->id;
        $id = $this->result($this->vera, 'conversation.open', ['chat' => $own])['conversation'] ?? null;
        self::assertIsString($id);
        $loud = '';
        for ($i = 0; $i < 4000; $i++) {
            $loud .= pack('v', ((int) (8000.0 * sin((float) $i / 3.0))) & 0xFFFF);
        }
        $quiet = str_repeat("\x00", 8000);
        $this->result($this->vera, 'conversation.audio', ['conversation' => $id, 'pcm' => base64_encode($loud)]);
        $heard = $this->result($this->vera, 'conversation.audio', ['conversation' => $id, 'pcm' => base64_encode($loud)]);
        self::assertSame(['text' => 'какая', 'open' => true], $heard);
        for ($i = 0; $i < 2; $i++) {
            $this->result($this->vera, 'conversation.audio', ['conversation' => $id, 'pcm' => base64_encode($loud)]);
        }
        for ($i = 0; $i < 7; $i++) {
            $this->result($this->vera, 'conversation.audio', ['conversation' => $id, 'pcm' => base64_encode($quiet)]);
        }
        \Amp\delay(0.01);
        self::assertSame(['Какая завтра погода?'], array_map(static fn(IncomingMessage $m): string => $m->text, $this->heard));
        self::assertSame([$own, 'p' . $this->vera->id], [$this->heard[0]->chatId, $this->heard[0]->userId]);

        $said = $this->result($this->vera, 'conversation.speak', ['conversation' => $id, 'text' => 'Завтра солнечно.']);
        self::assertSame(['audio' => base64_encode('OGG'), 'type' => 'audio/ogg'], $said);
        self::assertSame(['Завтра солнечно.'], $spoken);
        $this->result($this->vera, 'conversation.speak', ['conversation' => $id, 'text' => 'Да.', 'model' => 'openai:tts']);
        self::assertSame('Да. @openai:tts', end($spoken), 'the voice the device chose');
        self::assertSame(-32602, $this->refusal($this->vera, 'conversation.speak', ['conversation' => $id, 'text' => 'Нет.', 'model' => 'openai:other'])[0], 'only a voice of the list');
        // another member cannot feed or speak in it; a closed conversation takes nothing
        self::assertSame(-32004, $this->refusal($this->oleg, 'conversation.audio', ['conversation' => $id, 'pcm' => base64_encode($quiet)])[0]);
        $this->result($this->vera, 'conversation.close', ['conversation' => $id]);
        self::assertSame(-32004, $this->refusal($this->vera, 'conversation.speak', ['conversation' => $id, 'text' => 'ещё'])[0]);
        // a chat the member may not write to has no conversation
        self::assertSame(-32004, $this->refusal($this->vera, 'conversation.open', ['chat' => 'ws:p' . $this->oleg->id])[0]);
    }

    /** spec: brief/client-app.md#выбор-модели-диктовки */
    public function testTheMemberDictatesWithAModelOfTheirList(): void {
        $heard = [];
        $this->dictation($heard);
        $opened = [];
        $this->protocol->useSpeechStreams(new \OpenCCK\App\Api\AppSpeechStreams(
            static fn(): string => 'parakeet:unified-asr-0.6b',
            static function (Member $m, string $ref) use (&$opened): \OpenCCK\Infrastructure\Media\SpeechStream {
                $opened[] = $ref;
                return new class implements \OpenCCK\Infrastructure\Media\SpeechStream {
                    public function push(string $pcm): void {}
                    public function partial(): string {
                        return '';
                    }
                    public function finish(\Amp\Cancellation $cancellation): string {
                        return 'готово';
                    }
                    public function cancel(): void {}
                };
            },
            static fn(Member $m): bool => true,
            static function (string $ref, int $ms, ?string $error): void {},
            new NullLogger(),
        ));
        $this->protocol->useSpeechModels(new \OpenCCK\App\Api\AppSpeechModels(
            static fn(Member $m): array => ['openrouter:openai/whisper-1', 'nemotron:asr-streaming-0.6b'],
            static fn(string $ref): bool => str_starts_with($ref, 'nemotron:') || str_starts_with($ref, 'parakeet:'),
            static fn(): string => 'parakeet:unified-asr-0.6b',
        ));
        self::assertContains('dictation.models', $this->features());
        $list = $this->result($this->vera, 'speech.models', []);
        self::assertSame('parakeet:unified-asr-0.6b', $list['default'] ?? null);
        $byId = array_column((array) ($list['models'] ?? []), 'traits', 'id');
        self::assertSame(['file'], $byId['openrouter:openai/whisper-1'] ?? null);
        self::assertSame(['file', 'stream'], $byId['nemotron:asr-streaming-0.6b'] ?? null);

        self::assertSame(-32602, $this->refusal($this->vera, 'speech.stream.open', ['model' => 'openrouter:openai/whisper-1'])[0], 'a model without a stream');
        self::assertSame(-32602, $this->refusal($this->vera, 'speech.stream.open', ['model' => 'openai:not-on-the-list'])[0]);
        $this->result($this->vera, 'speech.stream.open', ['model' => 'nemotron:asr-streaming-0.6b']);
        $this->result($this->vera, 'speech.stream.open', []);
        self::assertSame(['nemotron:asr-streaming-0.6b', 'parakeet:unified-asr-0.6b'], $opened, 'the chosen model, then the server\'s');

        $own = 'ws:p' . $this->vera->id;
        $id = $this->uploaded($this->vera, ['chat' => $own, 'name' => 'd.webm', 'size' => 5, 'mime' => 'audio/webm', 'dictation' => true], 'sound');
        $this->result($this->vera, 'speech.text', ['file' => $id, 'model' => 'openrouter:openai/whisper-1']);
        self::assertSame(['openrouter:openai/whisper-1:sound'], $heard);
    }

    public function testADictationFollowsTheWayOfTheMemberAndTheModels(): void {
        $heard = [];
        $this->dictation($heard, allowed: false);
        $own = 'ws:p' . $this->vera->id;
        $id = $this->uploaded($this->vera, ['chat' => $own, 'name' => 'd.webm', 'size' => 5, 'mime' => 'audio/webm', 'dictation' => true], 'sound');
        self::assertSame(-32003, $this->refusal($this->vera, 'speech.text', ['file' => $id])[0], 'the member turned speech off');
        self::assertSame([], $heard);

        $this->dictation($heard, answer: null);
        $id = $this->uploaded($this->vera, ['chat' => $own, 'name' => 'd.webm', 'size' => 5, 'mime' => 'audio/webm', 'dictation' => true], 'sound');
        self::assertSame(-32000, $this->refusal($this->vera, 'speech.text', ['file' => $id])[0], 'no model answered');
    }

    public function testWithoutRecognitionThereIsNoDictation(): void {
        self::assertNotContains('dictation', $this->features());
        $this->expectException(MethodNotFound::class);
        $this->call($this->vera, 'speech.text', ['file' => 'u1']);
    }

    /** spec: brief/client-app.md#вид-чат — a reply with the piece of the message the member selected */
    public function testAReplyCarriesAQuoteOfThePieceSelected(): void {
        $shared = $this->create($this->vera, 'shared', $this->project->id);
        $this->call($this->oleg, 'chats.join', ['chat' => $shared]);
        $this->call($this->oleg, 'chat.submit', ['chat' => $shared, 'text' => "План:\n- **первый** шаг\n- второй шаг", 'clientId' => 'q0']);
        $replied = $this->heard[0]->messageId;

        $this->call($this->vera, 'chat.submit', ['chat' => $shared, 'text' => 'почему?', 'clientId' => 'q1', 'replyTo' => $replied, 'quote' => "первый шаг\nвторой"]);
        self::assertSame("первый шаг\nвторой", $this->heard[1]->quote, 'the agent hears the piece, as from Telegram');

        $this->call($this->vera, 'chat.submit', ['chat' => $shared, 'text' => 'а это?', 'clientId' => 'q2', 'replyTo' => $replied, 'quote' => 'Олег никогда такого не писал']);
        self::assertNull($this->heard[2]->quote, 'words that are not in the message are not put into the mouth of another');

        $page = self::items($this->result($this->vera, 'chat.history', ['chat' => $shared]));
        self::assertCount(3, $page);
        [$first, $second, $third] = [$page[0] ?? [], $page[1] ?? [], $page[2] ?? []];
        self::assertSame("первый шаг\nвторой", $second['quote'] ?? null);
        self::assertArrayNotHasKey('quote', $third);
        self::assertArrayNotHasKey('quote', $first, 'a message without a quote keeps its old shape');

        self::assertSame(-32602, $this->refusal($this->vera, 'chat.submit', ['chat' => $shared, 'text' => 'x', 'clientId' => 'q3', 'quote' => 'шаг'])[0], 'a quote of a reply only');
        self::assertSame(-32602, $this->refusal($this->vera, 'chat.submit', ['chat' => $shared, 'text' => 'x', 'clientId' => 'q4', 'replyTo' => $replied, 'quote' => str_repeat('я', 1025)])[0]);
    }

    /** spec: brief/client-app.md#чаты-клиентского-приложения — several chats in one call, each by its own rights */
    public function testSeveralChatsAreDeletedInOneCall(): void {
        $changed = 0;
        $this->protocol->attach($this->vera->id, function () use (&$changed): bool {
            $changed++;
            return true;
        });
        $a = $this->create($this->vera, 'private', null, 'A');
        $b = $this->create($this->vera, 'private', null, 'B');
        $romans = $this->create($this->roman, 'private', null, 'Roman’s');
        $this->call($this->vera, 'chat.submit', ['chat' => $a, 'text' => 'kept', 'clientId' => 'h1']);
        $changed = 0;

        $result = $this->result($this->vera, 'chats.delete', ['chats' => [$a, $b, $a, $romans, 'ws:c999999', 'telegram:-5']]);

        self::assertSame([$a, $b], $result['deleted'] ?? null);
        self::assertSame([
            ['chat' => $romans, 'reason' => 'not_found'],
            ['chat' => 'ws:c999999', 'reason' => 'not_found'],
            ['chat' => 'telegram:-5', 'reason' => 'not_found'],
        ], $result['refused'] ?? null, 'a foreign chat looks like a missing one, as in the call for one chat');
        self::assertSame([], self::items($this->result($this->vera, 'chats.list', [])));
        self::assertGreaterThan(0, $changed);
        self::assertSame(-32004, $this->refusal($this->vera, 'chat.history', ['chat' => $a])[0], 'its history went with it');
        self::assertSame(-32004, $this->refusal($this->roman, 'chat.history', ['chat' => 'ws:c0'])[0]);
        self::assertSame('Roman’s', self::items($this->result($this->roman, 'chats.list', []))[0]['title'] ?? null);
    }

    /** spec: brief/client-app.md#личный-чат-становится-общим */
    public function testAPrivateChatOfTheProjectIsMadeShared(): void {
        self::assertContains('share', (array) ($this->result($this->vera, 'app.hello')['features'] ?? []));
        $chat = $this->create($this->vera, 'private', $this->project->id, 'Draft');
        $this->call($this->vera, 'chat.submit', ['chat' => $chat, 'text' => 'before', 'clientId' => 's1']);
        $told = [];
        $this->protocol->attach($this->oleg->id, static function (string $method) use (&$told): bool {
            $told[] = $method;
            return true;
        });

        self::assertSame(-32004, $this->refusal($this->oleg, 'chats.share', ['chat' => $chat])[0]);
        self::assertSame(['ok' => true], $this->call($this->vera, 'chats.share', ['chat' => $chat]));

        self::assertSame(['chats.changed'], $told, 'whoever reads the project is told of the new chat');
        $row = self::items($this->result($this->oleg, 'chats.list', []))[0] ?? [];
        self::assertSame([$chat, 'shared', 'Draft', false, false], [$row['id'] ?? null, $row['kind'] ?? null, $row['title'] ?? null, $row['canWrite'] ?? null, $row['canManage'] ?? null]);
        self::assertSame('before', self::items($this->result($this->oleg, 'chat.history', ['chat' => $chat]))[0]['text'] ?? null, 'what was written before is seen');
        self::assertSame([-32003, 'forbidden'], $this->refusal($this->vera, 'chats.share', ['chat' => $chat]));
        self::assertSame(-32004, $this->refusal($this->vera, 'chats.share', ['chat' => 'telegram:-5'])[0]);
        $this->chats->useConversations(static fn(string $chat): bool => true, static fn(string $chat): null => null);
        self::assertSame([-32005, 'busy'], $this->refusal($this->vera, 'chats.share', ['chat' => $this->create($this->vera, 'private', $this->project->id, 'Busy')]));
    }

    public function testADeletionListIsBoundedAndCostsOneCall(): void {
        $chats = array_map(fn(int $i): string => 'ws:c' . (900000 + $i), range(1, 51));
        self::assertSame(-32602, $this->refusal($this->vera, 'chats.delete', ['chats' => $chats])[0]);
        self::assertSame(-32602, $this->refusal($this->vera, 'chats.delete', ['chats' => []])[0]);
        self::assertSame(-32602, $this->refusal($this->vera, 'chats.delete', ['chats' => [5]])[0]);
        self::assertSame(-32602, $this->refusal($this->vera, 'chats.delete', ['chats' => 'ws:c1'])[0]);
        // the four refusals above spent the bound too: it comes before the check
        for ($i = 0; $i < 26; $i++) {
            $this->call($this->vera, 'chats.delete', ['chats' => array_slice($chats, 0, 50)]);
        }
        self::assertSame([-32005, 'too often'], $this->refusal($this->vera, 'chats.delete', ['chats' => ['ws:c1']]));
    }

    public function testUnknownMethodIsMethodNotFound(): void {
        $this->expectException(MethodNotFound::class);
        $this->call($this->vera, 'manage.skills', []);
    }

    /** spec: brief/client-app.md#устройство-протокола — the question is a chat event too */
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
        for ($i = 0; $i < AppProtocol::READS_PER_MINUTE; $i++) {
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
        self::assertContains(['layout.changed', ['project' => $this->project->id, 'version' => 1, 'window' => 'main']], $told);

        $got = $this->result($this->vera, 'layout.get', ['project' => $this->project->id]);
        self::assertSame($layout, $got['layout'] ?? null);
        self::assertSame(1, $got['version'] ?? null);
        self::assertEquals(new \stdClass(), $this->result($this->vera, 'layout.get', [])['layout'] ?? null, 'chats without a project have none yet');
    }

    /** spec: brief/client-app.md#окна-приложения — the windows of the member, each with its layout, on every device */
    public function testTheWindowsOfTheMemberAreKeptWithTheirLayouts(): void {
        $windows = new \OpenCCK\App\Api\AppWindows(new \OpenCCK\Test\Support\InMemoryAppWindowRepository(), $this->chats);
        $windows->useJobs(static fn(Member $m, string $context): bool => $context === 'member:' . $m->id);
        $this->protocol->useWindows($windows);
        $told = [];
        $this->protocol->attach($this->vera->id, function (string $method, mixed $params) use (&$told): bool {
            $told[] = $method;
            return true;
        });
        $chat = $this->create($this->vera, 'shared', $this->project->id);
        $place = ['screen' => ['x' => 1920, 'y' => 0, 'w' => 2560, 'h' => 1400], 'x' => 0.1, 'y' => 0.05, 'w' => 0.5, 'h' => 0.9, 'maximized' => false];
        $kept = $this->result($this->vera, 'windows.put', ['window' => ['id' => 'w2', 'view' => 'console', 'project' => $this->project->id, 'chats' => [$chat, 'ws:p999999', $chat], 'active' => 'ws:p999999', 'place' => $place]]);
        self::assertSame(['id' => 'w2', 'view' => 'console', 'project' => $this->project->id, 'chats' => [$chat], 'active' => null, 'place' => $place], $kept['window'] ?? null, 'a chat one does not read is not kept');
        self::assertContains('windows.changed', $told);
        // spec: brief/client-app.md#задания-и-службы-в-приложении — a panel of jobs is a tab the window keeps
        $own = 'jobs:member:' . $this->vera->id;
        $machines = 'machines:member:' . $this->vera->id;
        $jobs = $this->result($this->vera, 'windows.put', ['window' => ['id' => 'w4', 'view' => 'console', 'chats' => [$own, 'jobs:global', $machines]]]);
        self::assertSame([$own, $machines], is_array($jobs['window'] ?? null) ? $jobs['window']['chats'] ?? null : null, 'a context of jobs one does not see is not kept; a panel of machines is kept');
        $file = 'file:text:sandbox:member:' . $this->vera->id . ':/' . str_repeat('a-long-name-of-a-folder/', 10) . 'App.php';
        $files = $this->result($this->vera, 'windows.put', ['window' => ['id' => 'w4', 'view' => 'console', 'chats' => [$file, 'file:text:sandbox:global:/MEMORY.md']]]);
        self::assertSame([$file], is_array($files['window'] ?? null) ? $files['window']['chats'] ?? null : null, 'a file of a context one does not see is not kept');
        $this->result($this->vera, 'layout.put', ['project' => null, 'layout' => ['schema' => 1, 'panes' => [['id' => 'p1', 'chat' => $file]], 'tree' => ['root' => []]]]);
        /** @var mixed $layout */
        $layout = $this->result($this->vera, 'layout.get', ['project' => null])['layout'] ?? null;
        self::assertSame([['id' => 'p1', 'chat' => $file]], is_array($layout) ? $layout['panes'] ?? null : null, 'a file is a pane of the layout');
        $this->call($this->vera, 'windows.remove', ['id' => 'w4']);
        $this->call($this->vera, 'windows.put', ['window' => ['id' => 'main', 'view' => 'chat']]);
        self::assertSame(['main', 'w2'], array_column(self::items($this->result($this->vera, 'windows.list')), 'id'), 'the first window first');

        // each window has its own layout of consoles
        $layout = ['schema' => 1, 'panes' => [['id' => 'a', 'chat' => $chat]], 'tree' => []];
        $this->call($this->vera, 'layout.put', ['project' => $this->project->id, 'window' => 'w2', 'layout' => $layout]);
        self::assertSame($layout, $this->result($this->vera, 'layout.get', ['project' => $this->project->id, 'window' => 'w2'])['layout'] ?? null);
        self::assertEquals(new \stdClass(), $this->result($this->vera, 'layout.get', ['project' => $this->project->id])['layout'] ?? null, 'the first window has its own');
        self::assertSame(-32602, $this->refusal($this->vera, 'layout.get', ['project' => $this->project->id, 'window' => 'W 2'])[0]);

        self::assertSame(['ok' => true], $this->call($this->vera, 'windows.remove', ['id' => 'w2']));
        self::assertSame(['ok' => false], $this->call($this->vera, 'windows.remove', ['id' => 'main']), 'the first window stays');
        $odd = $this->result($this->vera, 'windows.put', ['window' => ['id' => 'w3', 'view' => 'chat', 'place' => ['screen' => ['x' => 0, 'y' => 0, 'w' => 0, 'h' => 10], 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1]]]);
        self::assertIsArray($odd['window'] ?? null);
        self::assertNull($odd['window']['place'] ?? null, 'a place that is no place is not kept');
        self::assertSame(-32602, $this->refusal($this->vera, 'windows.put', ['window' => ['id' => 'W 3', 'view' => 'chat']])[0]);
    }

    /** spec: brief/client-app.md#окна-приложения — a client took the first window of another device for its own and closed its tabs */
    public function testEachDeviceHasItsOwnFirstWindow(): void {
        $this->protocol->useWindows(new \OpenCCK\App\Api\AppWindows(new \OpenCCK\Test\Support\InMemoryAppWindowRepository(), $this->chats));
        $chat = $this->create($this->vera, 'shared', $this->project->id);
        $own = 'ws:p' . $this->vera->id;
        $this->call($this->vera, 'windows.put', ['window' => ['id' => 'main', 'view' => 'console', 'chats' => [$own]]], 1);
        self::assertSame([], self::items($this->result($this->vera, 'windows.list', [], 2)), 'the first window of a device is no window of another one');
        $this->call($this->vera, 'windows.put', ['window' => ['id' => 'main', 'view' => 'console', 'project' => $this->project->id, 'chats' => [$chat]]], 2);
        $this->call($this->vera, 'windows.put', ['window' => ['id' => 'w2', 'view' => 'chat', 'chats' => [$chat]]], 2);
        $first = self::items($this->result($this->vera, 'windows.list', [], 1));
        self::assertSame(['main', 'w2'], array_column($first, 'id'), 'the other windows are the same on every device');
        self::assertSame([[$own], [$chat]], array_column($first, 'chats'));
        self::assertSame([[$chat], [$chat]], array_column(self::items($this->result($this->vera, 'windows.list', [], 2)), 'chats'));
    }

    /** spec: brief/client-app.md#вид-чат — the open projects of the list, the same on every device of the member */
    public function testTheOpenNodesOfTheListAreKeptAndToldToOtherDevices(): void {
        $this->protocol->useSidebarNodes(new \OpenCCK\App\Api\AppSidebarNodes(new \OpenCCK\Test\Support\InMemoryAppSidebarNodeRepository(), $this->chats));
        $told = [];
        $this->protocol->attach($this->vera->id, function (string $method, mixed $params) use (&$told): bool {
            $told[] = [$method, $params];
            return true;
        });
        self::assertContains('sidebar', $this->features());
        self::assertEquals(['nodes' => new \stdClass(), 'version' => 0], $this->call($this->vera, 'sidebar.get'));

        $nodes = ['none' => false, 'project:' . $this->project->id => true, 'archive:' . $this->project->id => true, 'archive:none' => true];
        self::assertSame(['version' => 1], $this->call($this->vera, 'sidebar.put', ['nodes' => $nodes]));
        self::assertContains(['sidebar.changed', ['version' => 1]], $told);
        self::assertSame(['nodes' => $nodes, 'version' => 1], $this->call($this->vera, 'sidebar.get'));
        self::assertEquals(['nodes' => new \stdClass(), 'version' => 0], $this->call($this->oleg, 'sidebar.get'), 'each member has their own');
    }

    public function testANodeOfAProjectNoLongerSeenIsDroppedWhenGiven(): void {
        $this->protocol->useSidebarNodes(new \OpenCCK\App\Api\AppSidebarNodes(new \OpenCCK\Test\Support\InMemoryAppSidebarNodeRepository(), $this->chats));
        $p = $this->project->id;
        $this->call($this->vera, 'sidebar.put', ['nodes' => ['project:' . $p => true, 'archive:' . $p => false, 'project:999999' => true, 'none' => true]]);
        $this->projects->unshare($p, $this->vera->id);

        self::assertSame(['nodes' => ['none' => true], 'version' => 1], $this->call($this->vera, 'sidebar.get'));
    }

    public function testTheOpenNodesAreCheckedAsUntrustedData(): void {
        $this->protocol->useSidebarNodes(new \OpenCCK\App\Api\AppSidebarNodes(new \OpenCCK\Test\Support\InMemoryAppSidebarNodeRepository(), $this->chats));
        $bad = [
            null, 'none', [true], ['none' => 1], ['project:0' => true], ['project:01' => true], ['project:x' => true],
            ['archive:' => true], ['chat:5' => true], ['project:12345678901' => true],
            array_fill_keys(array_map(static fn(int $i): string => 'project:' . $i, range(1, 501)), true),
        ];
        foreach ($bad as $nodes) {
            self::assertSame(-32602, $this->refusal($this->vera, 'sidebar.put', ['nodes' => $nodes])[0], (string) json_encode($nodes));
        }
        self::assertSame(['version' => 1], $this->call($this->vera, 'sidebar.put', ['nodes' => []]), 'nothing chosen is a choice too');
    }

    public function testWithoutTheStoreThereAreNoOpenNodes(): void {
        self::assertNotContains('sidebar', $this->features());
        $this->expectException(MethodNotFound::class);
        $this->call($this->vera, 'sidebar.get');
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
        // spec: brief/client-app.md#раскладка-панелей — the zoom of a pane: a whole percent within the bounds, or none
        foreach ([49, 201, '125', 1.5, null] as $zoom) {
            self::assertSame(-32602, $this->refusal($this->vera, 'layout.put', ['project' => $p, 'layout' => ['schema' => 1, 'panes' => [['id' => 'a', 'chat' => $own, 'zoom' => $zoom]], 'tree' => []]])[0]);
        }
        $this->call($this->vera, 'layout.put', ['project' => $p, 'layout' => ['schema' => 1, 'panes' => [['id' => 'a', 'chat' => $own, 'zoom' => 125], ['id' => 'b', 'chat' => $own]], 'tree' => []]]);
        $kept = $this->result($this->vera, 'layout.get', ['project' => $p])['layout'] ?? null;
        self::assertIsArray($kept);
        self::assertSame([['id' => 'a', 'chat' => $own, 'zoom' => 125], ['id' => 'b', 'chat' => $own]], $kept['panes'] ?? null);
        self::assertSame(-32602, $this->refusal($this->vera, 'layout.put', ['project' => $p, 'layout' => ['schema' => 1, 'panes' => [['id' => '../x', 'chat' => $own]], 'tree' => []]])[0]);
        self::assertSame(-32602, $this->refusal($this->vera, 'layout.put', ['project' => $p, 'layout' => ['schema' => 1, 'panes' => [], 'tree' => ['big' => str_repeat('x', 70000)]]])[0]);
        $this->call($this->vera, 'layout.put', ['project' => $p, 'layout' => ['schema' => 1, 'panes' => [['id' => 'a', 'chat' => 'ws:p' . $this->roman->id], ['id' => 'b', 'chat' => $own], ['id' => 'c', 'chat' => 'file:text:sandbox:member:' . $this->vera->id . ':/a\\b']], 'tree' => []]]);
        /** @var mixed $kept */
        $kept = $this->result($this->vera, 'layout.get', ['project' => $p])['layout'] ?? null;
        self::assertSame([['id' => 'b', 'chat' => $own]], is_array($kept) ? $kept['panes'] ?? null : null, 'a pane one does not read is left out, the rest is kept');
        $foreign = $this->projects->create('Secret', 'goal', $this->roman->id);
        self::assertSame(-32004, $this->refusal($this->vera, 'layout.get', ['project' => $foreign->id])[0]);
        self::assertSame(-32004, $this->refusal($this->vera, 'layout.put', ['project' => $foreign->id, 'layout' => ['schema' => 1, 'panes' => [], 'tree' => []]])[0]);
    }

    /** The ticket of an address the protocol gave. */
    private static function ticket(mixed $url): string {
        self::assertIsString($url);
        self::assertMatchesRegularExpression('~^/api/app/files/[A-Za-z0-9_-]{43}$~D', $url);
        return substr($url, strlen('/api/app/files/'));
    }

    /** What PUT /api/app/files/<ticket> does with the bytes: the handler has its own test. */
    private function put(mixed $url, string $bytes): void {
        $entry = $this->tickets->take(self::ticket($url), \OpenCCK\App\Api\AppFileTickets::UPLOAD);
        self::assertNotNull($entry);
        $upload = $this->files->expected($entry['file']);
        self::assertNotNull($upload);
        $this->files->arrived($entry['file'], $this->messenger->keepUpload('p' . $entry['member'], $upload['name'], $upload['mime'], $bytes));
    }

    /** spec: brief/client-app.md#файлы-клиентского-приложения */
    public function testAFileIsUploadedSentWithAMessageAndDownloadedByAnotherMember(): void {
        $shared = $this->create($this->vera, 'shared', $this->project->id);
        $this->call($this->oleg, 'chats.join', ['chat' => $shared]);
        $oleg = $this->connect($this->oleg);

        $upload = $this->result($this->vera, 'files.upload', ['chat' => $shared, 'name' => '../отчёт.pdf', 'size' => 4, 'mime' => 'application/pdf']);
        self::assertIsString($upload['file'] ?? null);
        $this->put($upload['url'] ?? null, '%PDF');
        $this->call($this->vera, 'chat.submit', ['chat' => $shared, 'text' => 'вот', 'clientId' => 'f1', 'files' => [['file' => $upload['file']]]]);

        self::assertCount(1, $this->heard);
        self::assertSame('отчёт.pdf', $this->heard[0]->attachments[0]->fileName);
        $id = $this->heard[0]->attachments[0]->fileId;
        $event = array_values(array_filter($oleg->frames, static fn(array $f): bool => ($f['type'] ?? null) === 'message'))[0] ?? [];
        self::assertSame([['name' => 'отчёт.pdf', 'mime' => 'application/pdf', 'size' => 4, 'file' => $id, 'kind' => 'document']], $event['files'] ?? null);
        $items = self::items($this->result($this->oleg, 'chat.history', ['chat' => $shared]));
        self::assertSame([['name' => 'отчёт.pdf', 'mime' => 'application/pdf', 'size' => 4, 'file' => $id, 'kind' => 'document']], $items[0]['files'] ?? null, 'the history names the file');

        $entry = $this->tickets->take(self::ticket($this->result($this->oleg, 'files.get', ['chat' => $shared, 'file' => $id])['url'] ?? null), \OpenCCK\App\Api\AppFileTickets::DOWNLOAD);
        self::assertSame([1, $this->oleg->id, $shared, $id], [$entry['device'] ?? null, $entry['member'] ?? null, $entry['chat'] ?? null, $entry['file'] ?? null]);
        self::assertSame('%PDF', $this->files->get($shared, $id)['bytes'] ?? null);

        self::assertSame(-32602, $this->refusal($this->vera, 'chat.submit', ['chat' => $shared, 'text' => 'again', 'clientId' => 'f2', 'files' => [['file' => $upload['file']]]])[0], 'an upload goes once');
    }

    /** spec: brief/client-app.md#отзыв-сообщения — a message the model has not taken comes back whole and leaves the chat */
    public function testAWaitingMessageIsWithdrawnByItsAuthor(): void {
        /** @var \ArrayObject<string, true> $waiting chat and message */
        $waiting = new \ArrayObject();
        self::assertNotContains('withdraw', $this->features());
        self::assertSame(-32004, $this->refusal($this->vera, 'chat.withdraw', ['chat' => 'ws:p' . $this->vera->id, 'messages' => ['c1']])[0]);
        $this->protocol->useWithdrawal(
            static function (string $chat, string $message) use ($waiting): bool {
                $there = $waiting->offsetExists($chat . ' ' . $message);
                if ($there) {
                    $waiting->offsetUnset($chat . ' ' . $message);
                }
                return $there;
            },
            static function (string $chat) use ($waiting): array {
                $ids = [];
                foreach (array_keys($waiting->getArrayCopy()) as $key) {
                    if (str_starts_with($key, $chat . ' ')) {
                        $ids[] = substr($key, strlen($chat) + 1);
                    }
                }
                return $ids;
            },
        );
        self::assertContains('withdraw', $this->features());
        $shared = $this->create($this->vera, 'shared', $this->project->id);
        $this->call($this->oleg, 'chats.join', ['chat' => $shared]);
        $upload = $this->result($this->vera, 'files.upload', ['chat' => $shared, 'name' => 'a.pdf', 'size' => 4, 'mime' => 'application/pdf']);
        $this->put($upload['url'] ?? null, '%PDF');
        $first = $this->result($this->vera, 'chat.submit', ['chat' => $shared, 'text' => 'первое', 'clientId' => 'w1', 'files' => [['file' => $upload['file'] ?? '']]])['ack'] ?? null;
        $second = $this->result($this->vera, 'chat.submit', ['chat' => $shared, 'text' => 'второе', 'clientId' => 'w2'])['ack'] ?? null;
        self::assertIsString($first);
        self::assertIsString($second);
        $waiting[$shared . ' ' . $first] = true;
        self::assertSame([$first], $this->result($this->oleg, 'chat.history', ['chat' => $shared])['waiting'] ?? null);

        self::assertSame(['withdrawn' => []], $this->call($this->oleg, 'chat.withdraw', ['chat' => $shared, 'messages' => [$first]]), 'the message of another member stays');
        self::assertCount(1, $waiting);
        $oleg = $this->connect($this->oleg);
        $got = $this->result($this->vera, 'chat.withdraw', ['chat' => $shared, 'messages' => [$first, $second, 'c-unknown']])['withdrawn'] ?? null;

        self::assertIsArray($got);
        self::assertCount(1, $got, 'the delivered and the unknown ones are not there');
        self::assertIsArray($got[0]);
        self::assertSame([$first, 'первое'], [$got[0]['message'] ?? null, $got[0]['text'] ?? null]);
        self::assertSame([['file' => $upload['file'] ?? null, 'name' => 'a.pdf', 'mime' => 'application/pdf', 'size' => 4, 'kind' => 'document']], $got[0]['files'] ?? null);
        self::assertSame([], $got[0]['lost'] ?? null);
        self::assertSame('delete', array_column($oleg->frames, 'type')[count($oleg->frames) - 1] ?? null, 'the others see it go');
        self::assertSame(['второе'], array_column(self::items($this->result($this->vera, 'chat.history', ['chat' => $shared])), 'text'));
        $this->call($this->vera, 'chat.submit', ['chat' => $shared, 'text' => 'исправлено', 'clientId' => 'w3', 'files' => [['file' => $upload['file'] ?? '']]]);
        self::assertSame('a.pdf', $this->heard[2]->attachments[0]->fileName, 'its file goes again');
        foreach ([[], 'c1', array_fill(0, 51, 'c1'), [1]] as $bad) {
            self::assertSame(-32602, $this->refusal($this->vera, 'chat.withdraw', ['chat' => $shared, 'messages' => $bad])[0]);
        }
    }

    /**
     * spec: brief/client-app.md#голос-в-клиентском-приложении — a recorded voice is uploaded as a voice with its duration,
     * reaches the agent as the member's voice message, and the chat, the history and the other devices see its kind
     */
    public function testAVoiceIsUploadedAsAVoiceMessage(): void {
        $shared = $this->create($this->vera, 'shared', $this->project->id);
        $this->call($this->oleg, 'chats.join', ['chat' => $shared]);
        $oleg = $this->connect($this->oleg);

        $upload = $this->result($this->vera, 'files.upload', ['chat' => $shared, 'name' => 'voice.webm', 'size' => 4, 'mime' => 'audio/webm', 'voice' => true, 'duration' => 7]);
        $this->put($upload['url'] ?? null, 'OPUS');
        $this->call($this->vera, 'chat.submit', ['chat' => $shared, 'text' => '', 'clientId' => 'v1', 'files' => [['file' => $upload['file']]]]);

        $voice = $this->heard[0]->attachments[0];
        self::assertSame([\Mercurius\Messenger\AttachmentKind::Voice, 7, false], [$voice->kind, $voice->duration, $voice->forwarded]);
        $expected = [['name' => 'voice.webm', 'mime' => 'audio/webm', 'size' => 4, 'file' => $voice->fileId, 'kind' => 'voice', 'duration' => 7, 'transcript' => null]];
        $event = array_values(array_filter($oleg->frames, static fn(array $f): bool => ($f['type'] ?? null) === 'message'))[0] ?? [];
        self::assertSame($expected, $event['files'] ?? null);
        self::assertSame($expected, self::items($this->result($this->oleg, 'chat.history', ['chat' => $shared]))[0]['files'] ?? null);

        // what it said comes later, as an event of the chat, and stays in the history
        $this->messenger->transcribed($shared, $this->heard[0]->messageId, $voice->fileId, 'привет');
        $said = end($oleg->frames);
        self::assertIsArray($said);
        self::assertSame(['transcript', $this->heard[0]->messageId, $voice->fileId, 'привет'], [$said['type'] ?? null, $said['message'] ?? null, $said['file'] ?? null, $said['text'] ?? null]);
        self::assertSame('transcript', AppProtocol::event($said)['type']);
        self::assertSame('привет', self::firstFile(self::items($this->result($this->oleg, 'chat.history', ['chat' => $shared]))[0])['transcript'] ?? null);
    }

    /** spec: brief/client-app.md#голос-в-клиентском-приложении — only a sound is a voice, for at most ten minutes */
    public function testAVoiceUploadNeedsASoundAndAPlainDuration(): void {
        $own = 'ws:p' . $this->vera->id;
        foreach ([
            ['voice' => true],
            ['voice' => true, 'mime' => 'image/png'],
            ['voice' => 'yes', 'mime' => 'audio/ogg'],
            ['voice' => true, 'mime' => 'audio/ogg', 'duration' => 0],
            ['voice' => true, 'mime' => 'audio/ogg', 'duration' => 601],
            ['voice' => true, 'mime' => 'audio/ogg', 'duration' => '7'],
            ['mime' => 'application/pdf', 'duration' => 7],
            ['voice' => true, 'mime' => 'video/webm', 'duration' => 7],
            ['mime' => 'video/webm', 'duration' => 601],
        ] as $params) {
            self::assertSame(-32602, $this->refusal($this->vera, 'files.upload', ['chat' => $own, 'name' => 'a', 'size' => 1] + $params)[0], (string) json_encode($params));
        }
        self::assertIsArray($this->call($this->vera, 'files.upload', ['chat' => $own, 'name' => 'a.ogg', 'size' => 1, 'mime' => 'audio/ogg', 'voice' => true, 'duration' => 600]));
        self::assertIsArray($this->call($this->vera, 'files.upload', ['chat' => $own, 'name' => 'a.ogg', 'size' => 1, 'mime' => 'audio/ogg', 'voice' => false]));
    }

    /** spec: brief/client-app.md#фото-и-видео-с-камеры — a video taken in the input carries its length to the agent */
    public function testAVideoFromTheCameraCarriesItsLength(): void {
        $own = 'ws:p' . $this->vera->id;
        $upload = $this->result($this->vera, 'files.upload', ['chat' => $own, 'name' => 'video.webm', 'size' => 4, 'mime' => 'video/webm', 'duration' => 12]);
        $this->put($upload['url'] ?? null, 'VP8!');
        $this->call($this->vera, 'chat.submit', ['chat' => $own, 'text' => 'смотри', 'clientId' => 'c1', 'files' => [['file' => $upload['file']]]]);
        $video = $this->heard[0]->attachments[0];
        self::assertSame([\Mercurius\Messenger\AttachmentKind::Video, 12], [$video->kind, $video->duration]);
    }

    /** spec: brief/client-app.md#голос-в-клиентском-приложении — the record button shows only while speech can be recognised */
    public function testHelloNamesVoiceWhileSpeechIsRecognised(): void {
        $speech = false;
        $this->protocol->useSpeech(static function () use (&$speech): bool {
            return $speech;
        });
        self::assertNotContains('voice', $this->features());
        $speech = true;
        self::assertContains('voice', $this->features());
    }

    /** spec: brief/client-app.md#голос-в-клиентском-приложении — a voice of the agent comes as a voice, a sound as audio */
    public function testAFileOfTheAgentNamesItsKindInTheEvent(): void {
        $own = 'ws:p' . $this->vera->id;
        $this->messenger->sendMedia($own, \Mercurius\Messenger\MediaKind::Voice, 'speech.ogg', 'OggS');
        $this->messenger->sendFile($own, 'song.mp3', 'ID3');

        $kinds = array_map(static fn(array $i): mixed => self::firstFile($i)['kind'] ?? null, self::items($this->result($this->vera, 'chat.history', ['chat' => $own])));
        self::assertSame(['voice', 'audio'], $kinds);
    }

    /** @return array<array-key, mixed> */
    private function features(): array {
        $features = $this->result($this->vera, 'app.hello')['features'] ?? null;
        self::assertIsArray($features);
        return $features;
    }

    /**
     * @param array<array-key, mixed> $item an item of a page of the history
     * @return array<array-key, mixed>
     */
    private static function firstFile(array $item): array {
        $files = $item['files'] ?? null;
        self::assertIsArray($files);
        $first = $files[0] ?? null;
        self::assertIsArray($first);
        return $first;
    }

    public function testAFileSentInlineIsKeptForDownloadToo(): void {
        $own = 'ws:p' . $this->vera->id;
        $this->call($this->vera, 'chat.submit', ['chat' => $own, 'text' => '', 'clientId' => 'i1', 'files' => [['name' => 'a.txt', 'mime' => 'text/plain', 'content_base64' => base64_encode('hi')]]]);

        $id = $this->heard[0]->attachments[0]->fileId;
        self::assertSame('hi', $this->files->get($own, $id)['bytes'] ?? null);
        self::assertIsString($this->result($this->vera, 'files.get', ['chat' => $own, 'file' => $id])['url'] ?? null);
    }

    public function testAnUploadOfAnotherMemberOrChatIsRefused(): void {
        $shared = $this->create($this->vera, 'shared', $this->project->id);
        $this->call($this->oleg, 'chats.join', ['chat' => $shared]);
        $upload = $this->result($this->vera, 'files.upload', ['chat' => $shared, 'name' => 'a.txt', 'size' => 2]);
        $this->put($upload['url'] ?? null, 'hi');

        self::assertSame(-32602, $this->refusal($this->oleg, 'chat.submit', ['chat' => $shared, 'clientId' => 'o1', 'files' => [['file' => $upload['file'] ?? null]]])[0]);
        self::assertSame(-32602, $this->refusal($this->vera, 'chat.submit', ['chat' => 'ws:p' . $this->vera->id, 'clientId' => 'v1', 'files' => [['file' => $upload['file'] ?? null]]])[0]);
        self::assertSame(-32602, $this->refusal($this->vera, 'chat.submit', ['chat' => $shared, 'clientId' => 'v2', 'files' => [['file' => 'unknown']]])[0]);
        self::assertSame(-32602, $this->refusal($this->vera, 'chat.submit', ['chat' => $shared, 'clientId' => 'v3', 'files' => [['file_id' => 'ws:u1']]])[0], 'the id of the adapter is not taken from a client');
        self::assertSame([], $this->heard);
        $this->call($this->vera, 'chat.submit', ['chat' => $shared, 'clientId' => 'v4', 'files' => [['file' => $upload['file'] ?? null]]]);
        self::assertCount(1, $this->heard, 'a refused message did not spend the upload');
    }

    public function testAnUploadNeedsTheRightToWriteAndPlainParams(): void {
        $foreign = $this->create($this->roman, 'private', null);
        $archived = $this->create($this->vera, 'private', null);
        $this->call($this->vera, 'chats.archive', ['chat' => $archived]);
        $own = 'ws:p' . $this->vera->id;

        self::assertSame(-32004, $this->refusal($this->vera, 'files.upload', ['chat' => $foreign, 'name' => 'a', 'size' => 1])[0]);
        self::assertSame(-32003, $this->refusal($this->vera, 'files.upload', ['chat' => $archived, 'name' => 'a', 'size' => 1])[0]);
        foreach ([
            ['name' => "\x01/", 'size' => 1],
            ['name' => 'a', 'size' => 0],
            ['name' => 'a', 'size' => WebsocketMessenger::UPLOAD_MAX + 1],
            ['name' => 'a', 'size' => '5'],
            ['name' => 'a', 'size' => 1, 'mime' => 'text/html; charset=utf-8'],
            ['name' => 'a', 'size' => 1, 'mime' => 5],
        ] as $params) {
            self::assertSame(-32602, $this->refusal($this->vera, 'files.upload', ['chat' => $own] + $params)[0], (string) json_encode($params));
        }
        self::assertIsArray($this->call($this->vera, 'files.upload', ['chat' => $own, 'name' => 'a', 'size' => WebsocketMessenger::UPLOAD_MAX]));
        for ($i = 1; $i < 10; $i++) {
            $this->call($this->vera, 'files.upload', ['chat' => $own, 'name' => 'a', 'size' => WebsocketMessenger::UPLOAD_MAX]);
        }
        self::assertSame([-32005, 'too many uploads'], $this->refusal($this->vera, 'files.upload', ['chat' => $own, 'name' => 'a', 'size' => 1]), 'past the budget of the member');
    }

    public function testADownloadNeedsTheRightToReadAndAKeptFile(): void {
        $own = 'ws:p' . $this->vera->id;
        $this->messenger->sendFile($own, 'r.txt', 'report');
        $id = $this->connectAndLastFileId($own);

        self::assertSame(-32004, $this->refusal($this->oleg, 'files.get', ['chat' => $own, 'file' => $id])[0]);
        self::assertSame([-32004, 'gone'], $this->refusal($this->vera, 'files.get', ['chat' => $own, 'file' => 'm-unknown']));
        self::assertIsString($this->result($this->vera, 'files.get', ['chat' => $own, 'file' => $id])['url'] ?? null);
    }

    private function connectAndLastFileId(string $chat): string {
        $frames = $this->messenger->since($chat, 0, $this->messenger->epoch()) ?? [];
        $files = array_values(array_filter($frames, static fn(array $f): bool => ($f['type'] ?? null) === 'file'));
        $id = end($files)['id'] ?? null;
        self::assertIsString($id);
        return $id;
    }

    public function testFileCallsAreBoundedBeforeTheRights(): void {
        for ($i = 0; $i < AppProtocol::FILES_PER_MINUTE; $i++) {
            self::assertSame(-32004, $this->refusal($this->vera, 'files.get', ['chat' => 'ws:p999999', 'file' => 'm1'])[0]);
        }
        self::assertSame([-32005, 'too often'], $this->refusal($this->vera, 'files.upload', ['chat' => 'ws:p' . $this->vera->id, 'name' => 'a', 'size' => 1]));
    }

    public function testABigFileEventNamesTheFileToAskFor(): void {
        $event = AppProtocol::event(['type' => 'file', 'id' => 'm5', 'name' => 'v.mp4', 'content_base64' => str_repeat('A', 300_000), 'chat' => 'ws:p1', 'seq' => 2]);

        self::assertIsArray($event['payload']);
        self::assertSame([true, 'm5'], [$event['payload']['too_big'] ?? null, $event['payload']['file'] ?? null]);
        self::assertArrayNotHasKey('content_base64', $event['payload']);
    }

    /** spec: brief/client-app.md#изменение-командой — the hint of the input and the form of settings */
    public function testCommandsAreListedByTheRightsOfTheMember(): void {
        $member = array_column(self::items($this->result($this->vera, 'commands.list')), 'name');
        $owner = array_column(self::items($this->result($this->agentOwner, 'commands.list')), 'name');

        self::assertContains('/new', $member);
        self::assertNotContains('/set', $member);
        self::assertContains('/set', $owner);
    }

    public function testSettingsGoOnlyToTheAgentOwnerAndNeverWithASecret(): void {
        $this->protocol->useSettings(static fn(): array => [
            ['key' => 'PLACE_FEED_DAYS', 'group' => 'g', 'about' => 'a', 'value' => '0', 'source' => 's'],
            ['key' => 'OPENROUTER_API_KEY', 'group' => 'g', 'about' => 'a', 'value' => 'set', 'source' => 's'],
        ]);

        self::assertSame(-32003, $this->refusal($this->vera, 'manage.settings')[0]);
        $items = self::items($this->result($this->agentOwner, 'manage.settings'));
        self::assertSame(['PLACE_FEED_DAYS', 'OPENROUTER_API_KEY'], array_column($items, 'key'));
        self::assertSame('int', $items[0]['kind'] ?? null);
    }

    /** spec: brief/client-app.md#вход-в-клиентское-приложение — devices of the member over the protocol */
    public function testDevicesOfTheMemberOverTheProtocol(): void {
        $machines = new \OpenCCK\Test\Support\InMemoryMachineRepository();
        $this->protocol->useDevices(new \OpenCCK\App\Api\AppDevices($machines, new \OpenCCK\App\Machine\MachineHub(), new \OpenCCK\App\Machine\EnrollCode($machines), 'https://agent.example', 'SHA256:' . str_repeat('ab', 32), new NullLogger()));
        $mine = $machines->add($this->vera->id, null, 'laptop', \OpenCCK\Domain\Machine\Machine::TYPE_CHAT, 'SHA256:' . str_repeat('01', 32), 'pem', ['os' => 'linux', 'arch' => 'amd64', 'host' => 'h', 'user' => 'u'], \OpenCCK\Domain\Machine\Machine::ACTIVE, 'ws:p' . $this->vera->id, null);
        $theirs = $machines->add($this->roman->id, null, 'pc', \OpenCCK\Domain\Machine\Machine::TYPE_CHAT, 'SHA256:' . str_repeat('02', 32), 'pem', ['os' => 'linux', 'arch' => 'amd64', 'host' => 'h', 'user' => 'u'], \OpenCCK\Domain\Machine\Machine::ACTIVE, 'ws:p' . $this->roman->id, null);

        $list = self::items($this->result($this->vera, 'devices.list', [], $mine->id));
        self::assertSame([[$mine->id, true]], array_map(static fn(array $d): array => [$d['id'] ?? null, $d['current'] ?? null], $list));
        self::assertSame(-32004, $this->refusal($this->vera, 'devices.revoke', ['device' => $theirs->id])[0]);
        self::assertSame(-32602, $this->refusal($this->vera, 'devices.rename', ['device' => $mine->id, 'name' => 'a b'])[0]);
        $line = $this->result($this->vera, 'devices.invite')['line'] ?? null;
        self::assertIsString($line);
        self::assertStringStartsWith('mdc1.', $line);
        self::assertSame(['ok' => true], $this->call($this->vera, 'devices.revoke', ['device' => $mine->id]));
    }

    /**
     * spec: brief/client-app.md#доступ-агента-к-устройству-из-клиента — «Connect this computer»: a machine code for the
     *       signed-in member by the rules of machine_connect
     */
    public function testAMachineCodeForTheSignedInMember(): void {
        $machines = new \OpenCCK\Test\Support\InMemoryMachineRepository();
        $codes = new \OpenCCK\App\Machine\EnrollCode($machines);
        $this->protocol->useDevices(new \OpenCCK\App\Api\AppDevices($machines, new \OpenCCK\App\Machine\MachineHub(), $codes, 'https://agent.example', 'SHA256:' . str_repeat('ab', 32), new NullLogger()));
        $features = fn(Member $m): array => (array) ($this->result($m, 'app.hello')['features'] ?? []);
        try {
            $maker = $this->members->decideVisitor($this->members->createVisitor('telegram', '81', 'Maker')->id, Role::define('maker', 'Maker', 25, [\OpenCCK\Domain\Entity\Permission::Machines]), MemberStatus::Active);
            self::assertNotNull($maker);

            self::assertContains('machines', $features($this->agentOwner));
            self::assertContains('machines', $features($maker));
            self::assertNotContains('machines', $features($this->vera), 'no right — the client offers nothing');

            $got = $this->result($this->agentOwner, 'machines.code', ['os' => 'windows', 'arch' => 'amd64']);
            self::assertSame(['code', 'server', 'serverKey', 'expires'], array_keys($got));
            self::assertIsString($got['code']);
            self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $got['code']);
            self::assertSame(['https://agent.example', 'SHA256:' . str_repeat('ab', 32)], [$got['server'], $got['serverKey']]);
            self::assertIsInt($got['expires']);
            self::assertGreaterThan(time(), $got['expires']);
            self::assertNull($codes->holder($got['code'], \OpenCCK\Domain\Machine\Machine::TYPE_CHAT), 'a machine code, not a desktop one');
            $grant = $codes->spend($got['code']);
            self::assertNotNull($grant);
            self::assertSame([$this->agentOwner->id, null, 'ws:p' . $this->agentOwner->id], [$grant['memberId'], $grant['projectId'], $grant['chatId']], 'the member\'s own context; news go to their chat of the app');

            [$code, $message] = $this->refusal($this->vera, 'machines.code', ['os' => 'linux', 'arch' => 'amd64']);
            self::assertSame(-32003, $code);
            self::assertStringContainsString('connect machines', $message);
            self::assertSame(-32602, $this->refusal($maker, 'machines.code', ['os' => 'beos', 'arch' => 'amd64'])[0]);
            self::assertSame(-32602, $this->refusal($maker, 'machines.code', ['os' => 'linux', 'arch' => 'mips'])[0]);
            for ($i = 0; $i < \OpenCCK\App\Machine\EnrollCode::MAX_LIVE; ++$i) {
                $this->result($maker, 'machines.code', ['os' => 'linux', 'arch' => 'arm64'], 2);
            }
            [$code, $message] = $this->refusal($maker, 'machines.code', ['os' => 'linux', 'arch' => 'arm64'], 2);
            self::assertSame([-32005, true], [$code, str_contains($message, (string) \OpenCCK\App\Machine\EnrollCode::MAX_LIVE)], 'the limit of live codes, as the tool has');
        } finally {
            Role::reset();
        }
    }
}
