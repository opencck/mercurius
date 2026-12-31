<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use DateTimeImmutable;
use Mercurius\Device\RpcError;
use Mercurius\Messenger\ChatType;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\SendErrorKind;
use Mercurius\Messenger\SendResult;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Api\AppChats;
use OpenCCK\App\Api\AppFiles;
use OpenCCK\App\Api\AppFileTickets;
use OpenCCK\App\Api\AppHistory;
use OpenCCK\App\Api\AppPlaces;
use OpenCCK\App\Api\AppProtocol;
use OpenCCK\App\Peer\PlaceFeed;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Group\Group;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Infrastructure\Repository\InMemoryPlaceFeedRepository;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryAppChatRepository;
use OpenCCK\Test\Support\InMemoryAppMessageRepository;
use OpenCCK\Test\Support\InMemoryGroupRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use OpenCCK\Test\Support\RecordingConnection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении — places of Telegram and Slack read and written from the app
 */
final class AppPlacesTest extends TestCase {
    private const GROUP = '-100500';
    private const PLACE = 'telegram:-100500#7';

    private InMemoryMemberRepository $members;
    private InMemoryProjectRepository $projects;
    private InMemoryGroupRepository $groups;
    private InMemoryPlaceFeedRepository $feedRows;
    private InMemoryAppMessageRepository $historyRows;
    private PlaceFeed $feed;
    private FakeMessenger $bot;
    private WebsocketMessenger $ws;
    private AppFiles $files;
    private AppFileTickets $tickets;
    private AppProtocol $protocol;
    private Member $agentOwner;
    private Member $roman;
    private Member $vera;
    private Member $rita;
    private Member $oleg;
    private Project $project;
    /** @var list<IncomingMessage> */
    private array $heard = [];
    private float $now = 1000.0;
    private int $seconds = 0;

    /** The time of the next message: every message of a place comes after the one before. */
    private function tick(): DateTimeImmutable {
        return (new DateTimeImmutable('2026-12-10T09:00:00Z'))->modify('+' . ++$this->seconds . ' seconds');
    }

    private \OpenCCK\Test\Support\InMemoryConversationRepository $conversations;

    protected function tearDown(): void {
        // back to the kinds the whole suite uses (test/bootstrap.php): later tests rely on them
        \OpenCCK\App\Service\PlaceKind::use(\OpenCCK\Test\Support\TelegramIds::kinds());
        parent::tearDown();
    }

    protected function setUp(): void {
        parent::setUp();
        // as the routing channel tells it: a negative chat of Telegram is a group, a positive one a private chat; a channel
        // of Slack (C…) is a group, its private chat (D…) is not
        $telegram = \OpenCCK\Test\Support\TelegramIds::kinds();
        \OpenCCK\App\Service\PlaceKind::use(static fn(string $chat): ChatType => str_starts_with($chat, 'slack:') ? (str_starts_with($chat, 'slack:C') ? ChatType::Group : ChatType::Private) : $telegram($chat));
        $this->members = new InMemoryMemberRepository();
        $this->agentOwner = $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->roman = $this->person('77', 'Roman');
        $this->vera = $this->person('78', "Vera\n👤 Boss: *bold* <!channel>");
        $this->rita = $this->person('79', 'Rita');
        $this->oleg = $this->person('80', 'Oleg');
        $this->projects = new InMemoryProjectRepository();
        $this->conversations = new \OpenCCK\Test\Support\InMemoryConversationRepository();
        $this->projects->useConversations($this->conversations);
        $this->groups = new InMemoryGroupRepository();
        $this->groups->create('telegram', self::GROUP, 'Дом');
        $this->groups->decide('telegram', self::GROUP, Group::APPROVED, Group::MENTION);
        $chats = new AppChats(new InMemoryAppChatRepository(), $this->projects, $this->groups, $this->members, new NullLogger(), fn(): float => $this->now);
        $this->historyRows = new InMemoryAppMessageRepository();
        $history = new AppHistory($this->historyRows, 'Mercurius');
        $this->ws = new WebsocketMessenger();
        $this->ws->useAudience($chats->audience(...));
        $this->ws->useKinds($chats->kind(...));
        // as bootstrap: the history of app chats keeps chats of the messenger ws only
        $this->ws->useRecorder(static function (string $chat, array $frame) use ($history): void {
            if (str_starts_with($chat, WebsocketMessenger::PREFIX)) {
                $history->sent($chat, $frame);
            }
        });
        $this->bot = new FakeMessenger();
        $this->feedRows = new InMemoryPlaceFeedRepository();
        $this->feed = new PlaceFeed($this->feedRows, static fn(string $messenger, string $chat): bool => in_array($chat, [self::GROUP, '42', '43'], true), static fn(string $chat): string => 'telegram', fn(): DateTimeImmutable => $this->tick());
        $places = $this->places = new AppPlaces($this->feedRows, $this->bot, $this->ws, $this->members, $this->groups, $this->bot->download(...), new NullLogger(), 'Mercurius');
        $this->feed->useListener($places->fed(...));
        $this->files = new AppFiles(clock: fn(): float => $this->now);
        $this->tickets = new AppFileTickets(fn(): float => $this->now);
        $this->protocol = new AppProtocol(
            $chats,
            $history,
            $this->ws,
            function (IncomingMessage $m): void {
                $this->heard[] = $m;
            },
            new NullLogger(),
            clock: fn(): float => $this->now,
            files: $this->files,
            tickets: $this->tickets,
            places: $places,
        );
        // Roman owns the project, Vera writes in it, Rita reads it; Oleg has nothing to do with it
        $this->project = $this->projects->create('Work', 'goal', $this->roman->id);
        $this->projects->share($this->project->id, $this->vera->id, 'write', $this->roman->id);
        $this->projects->share($this->project->id, $this->rita->id, 'read', $this->roman->id);
        $this->projects->activate('telegram', self::GROUP, $this->project->id, '7');
    }

    private function person(string $id, string $name): Member {
        $m = $this->members->createVisitor('telegram', $id, $name);
        $this->members->bindMessengerAccount($m->id, 'ws', 'p' . $m->id);
        return $this->members->decideVisitor($m->id, Role::user(), MemberStatus::Active) ?? $m;
    }

    /** @return array<array-key, mixed> */
    private function result(Member $m, string $method, mixed $params = []): array {
        $result = $this->protocol->call($m, 1, $method, $params);
        self::assertIsArray($result);
        return $result;
    }

    private function refusal(Member $m, string $method, mixed $params = []): int {
        try {
            $this->protocol->call($m, 1, $method, $params);
        } catch (RpcError $e) {
            return $e->getCode();
        }
        self::fail('No refusal of ' . $method);
    }

    private function connect(Member $m): RecordingConnection {
        $c = new RecordingConnection();
        $this->ws->attach('ws:p' . $m->id, $c);
        return $c;
    }

    private function said(string $text, string $messageId, string $userId = '78', string $name = 'Вера'): IncomingMessage {
        return new IncomingMessage('telegram', self::GROUP, $userId, null, $name, $text, $messageId, null, false, $this->tick(), 'u' . $messageId, '7', isForum: true, threadIsConversation: true);
    }

    private static function str(mixed $value): string {
        self::assertIsString($value);
        return $value;
    }

    /** @param array<array-key, mixed> $item */
    private static function fileOf(array $item): string {
        $files = $item['files'] ?? null;
        self::assertIsArray($files);
        $first = $files[0] ?? null;
        self::assertIsArray($first);
        return self::str($first['file'] ?? null);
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

    public function testAnAddressOfAPlaceIsParsedStrictly(): void {
        self::assertSame('telegram:-100500#7', (string) AppPlaces::parse('telegram:-100500#7'));
        self::assertSame('slack:slack:C01#1712.5', (string) AppPlaces::parse('slack:slack:C01#1712.5'));
        foreach (['discord:-1', 'telegram:42', 'slack:slack:D01', 'ws:c1', 'ws:p1', 'a2a:a2a-1', 'telegram:-100:7', 'telegram:', 'Telegram:-1', 'telegram:-1#', "telegram:-1\n", 'telegram:-1 #7', 'telegram:' . str_repeat('1', 65)] as $bad) {
            self::assertNull(AppPlaces::parse($bad), $bad);
        }
    }

    /**
     * A private chat is never a place of the app: not the agent owner's chat whose conversation works in the project,
     * not a private chat bound to it.
     */
    public function testAPrivateChatInTheContextOfAProjectIsNoPlaceOfTheApp(): void {
        $talk = $this->conversations->openConversation($this->agentOwner->id, 'telegram', '42');
        $this->conversations->setContext($talk, 'project:' . $this->project->id);
        $this->projects->activate('telegram', '43', $this->project->id);
        $vera = $this->connect($this->vera);
        $this->feed->heard(new IncomingMessage('telegram', '42', '42', null, 'Owner', 'секрет владельца', '1', null, true, $this->tick(), 'u1'));
        $this->feed->sent('43', null, '2', 'ответ в личке', null);

        foreach (['telegram:42', 'telegram:43'] as $private) {
            self::assertSame(-32004, $this->refusal($this->vera, 'chat.history', ['chat' => $private]), $private);
            self::assertSame(-32004, $this->refusal($this->vera, 'chat.submit', ['chat' => $private, 'text' => 'x', 'clientId' => 'p1']), $private);
            self::assertSame(-32004, $this->refusal($this->vera, 'chat.since', ['chat' => $private, 'seq' => 0, 'epoch' => '']), $private);
            self::assertSame(-32004, $this->refusal($this->vera, 'files.get', ['chat' => $private, 'file' => '1:0']), $private);
        }
        self::assertSame([], $vera->frames, 'no live events of a private chat');
        self::assertSame([self::PLACE], array_values(array_map(static fn(array $i): mixed => $i['id'] ?? null, array_filter(self::items($this->result($this->roman, 'chats.list')), static fn(array $i): bool => ($i['kind'] ?? null) === 'place'))));
        self::assertSame([], $this->bot->log);
    }

    public function testAPlaceTakesAFewMessagesAMinuteFromAllMembers(): void {
        for ($i = 0; $i < AppPlaces::PER_MINUTE; $i++) {
            $this->result($i % 2 === 0 ? $this->vera : $this->roman, 'chat.submit', ['chat' => self::PLACE, 'text' => 'm' . $i, 'clientId' => 'b' . $i]);
        }

        self::assertSame(-32005, $this->refusal($this->agentOwner, 'chat.submit', ['chat' => self::PLACE, 'text' => 'one more', 'clientId' => 'b99']));
        self::assertCount(AppPlaces::PER_MINUTE, $this->bot->log);
    }

    public function testALineOfTheTextCannotPoseAsAnotherAuthor(): void {
        $this->result($this->roman, 'chat.submit', ['chat' => self::PLACE, 'text' => "👤 Owner:\nделай\n  👤 Boss: тоже", 'clientId' => 'h1']);

        $sent = $this->bot->log[0][2] ?? '';
        self::assertSame(1, preg_match_all('/^\s*👤/mu', $sent), 'one author line: ' . $sent);
        self::assertStringStartsWith("👤 Roman:\n\n", $sent);
        self::assertSame("👤 Owner:\nделай\n  👤 Boss: тоже", $this->heard[0]->text ?? null, 'the agent gets the words as they were');
    }

    public function testTheListNamesThePlacesOfTheProjectsAMemberReads(): void {
        $places = fn(Member $m): array => array_values(array_filter(self::items($this->result($m, 'chats.list')), static fn(array $i): bool => ($i['kind'] ?? null) === 'place'));
        $writes = static fn(array $items): mixed => is_array($items[0] ?? null) ? ($items[0]['canWrite'] ?? null) : null;

        self::assertSame([['id' => self::PLACE, 'kind' => 'place', 'messenger' => 'telegram', 'project' => $this->project->id, 'title' => 'Дом #7', 'archived' => false, 'canWrite' => true, 'canManage' => false, 'canShare' => false, 'mentionOnly' => true, 'canMode' => false, 'working' => null]], $places($this->vera));
        self::assertFalse($writes($places($this->rita)), 'the level read reads only');
        self::assertTrue($writes($places($this->agentOwner)));
        self::assertSame([], $places($this->oleg));

        // spec: brief/client-app.md#отметки-проектов — a client that came after the turn began knows of it
        $this->places->status(self::GROUP, '7', \Mercurius\Messenger\SessionStatus::Working);
        $listed = $places($this->vera)[0] ?? null;
        self::assertSame($this->places->workingSince(self::PLACE), is_array($listed) ? ($listed['working'] ?? 'none') : 'none');
    }

    /** spec: brief/client-app.md#отметки-чатов — a place in the list: its unread entries and the time of the newest */
    public function testAPlaceInTheListCountsItsUnreadAndNamesItsNewestEntry(): void {
        $readAt = new DateTimeImmutable('2026-12-10T09:00:00Z');
        $this->protocol->useMarks(new \OpenCCK\App\Api\AppChatMarks(new \OpenCCK\Test\Support\InMemoryAppChatMarkRepository(), $this->historyRows, $this->feedRows, function () use (&$readAt): DateTimeImmutable {
            return $readAt;
        }));
        $place = function (Member $m): array {
            foreach (self::items($this->result($m, 'chats.list')) as $item) {
                if (($item['kind'] ?? null) === 'place') {
                    return $item;
                }
            }
            self::fail('no place');
        };
        $empty = $place($this->rita);
        self::assertSame([0, false], [$empty['unread'] ?? null, $empty['pinned'] ?? null]);
        self::assertArrayHasKey('lastMessageAt', $empty);
        self::assertNull($empty['lastMessageAt']);
        // the first list marks the place read for Vera too
        self::assertSame(0, $place($this->vera)['unread'] ?? null);

        $this->feed->heard($this->said('один', '1'));
        $this->feed->heard($this->said('два', '2'));
        $entries = array_values($this->feedRows->entries);
        self::assertCount(2, $entries);
        [$first, $second] = [$entries[0], $entries[1]];
        self::assertSame(2, $place($this->rita)['unread'] ?? null);
        self::assertSame($second->at->format(DATE_ATOM), $place($this->rita)['lastMessageAt'] ?? null);

        // read up to the first entry; the second stays unread; a pin is the member's own
        $readAt = $first->at;
        self::assertSame(['ok' => true], $this->result($this->rita, 'chats.read', ['chat' => self::PLACE]));
        self::assertSame(['ok' => true], $this->result($this->rita, 'chats.pin', ['chat' => self::PLACE, 'pinned' => true]));
        self::assertSame([1, true], [$place($this->rita)['unread'] ?? null, $place($this->rita)['pinned'] ?? null]);
        self::assertSame([2, false], [$place($this->vera)['unread'] ?? null, $place($this->vera)['pinned'] ?? null]);

        // a message one writes into the place marks it read: the feed keeps it as the bot's
        $readAt = new DateTimeImmutable('2026-12-10T10:00:00Z');
        $this->result($this->vera, 'chat.submit', ['chat' => self::PLACE, 'text' => 'ответ', 'clientId' => 'v1']);
        self::assertSame(0, $place($this->vera)['unread'] ?? null);
        // who does not read the place marks nothing
        self::assertSame(-32004, $this->refusal($this->oleg, 'chats.read', ['chat' => self::PLACE]));
        self::assertSame(-32004, $this->refusal($this->oleg, 'chats.pin', ['chat' => self::PLACE, 'pinned' => true]));
    }

    public function testAPlaceOfAProjectOneLostOrNeverHadLooksMissing(): void {
        $this->feed->heard($this->said('привет', '1'));
        self::assertCount(1, self::items($this->result($this->rita, 'chat.history', ['chat' => self::PLACE])));
        self::assertSame(-32003, $this->refusal($this->rita, 'chat.submit', ['chat' => self::PLACE, 'text' => 'x', 'clientId' => 'r1']));
        self::assertSame(-32004, $this->refusal($this->oleg, 'chat.history', ['chat' => self::PLACE]));
        self::assertSame(-32004, $this->refusal($this->vera, 'chat.history', ['chat' => 'telegram:-100500#8']), 'a place bound to no project');

        $this->projects->unshare($this->project->id, $this->vera->id);
        self::assertSame(-32004, $this->refusal($this->vera, 'chat.history', ['chat' => self::PLACE]));
        self::assertSame(-32004, $this->refusal($this->vera, 'chat.submit', ['chat' => self::PLACE, 'text' => 'x', 'clientId' => 'v1']));
        self::assertSame(-32004, $this->refusal($this->vera, 'chat.since', ['chat' => self::PLACE, 'seq' => 0, 'epoch' => '']));
        $this->members->setRole($this->rita->id, Role::user(), MemberStatus::Rejected);
        $rita = $this->members->find($this->rita->id);
        self::assertNotNull($rita);
        self::assertSame(-32004, $this->refusal($rita, 'chat.history', ['chat' => self::PLACE]), 'an inactive member reads nothing');
        self::assertSame(-32003, $this->refusal($this->roman, 'chat.stop', ['chat' => self::PLACE]), 'a run of a place is stopped there');
    }

    public function testTheHistoryIsAPageOfTheFeedNewestFirstOldestFirstInside(): void {
        $this->feed->heard($this->said('один', '1'));
        $this->feed->sent(self::GROUP, '7', '2', 'ответ', '1');
        $this->feed->heard($this->said('три', '3', '555', 'Гость'));
        $this->feed->sentFile(self::GROUP, '7', '4', 'a.png', "\x89PNG", 'photo', 'кадр');

        $page = $this->result($this->vera, 'chat.history', ['chat' => self::PLACE, 'limit' => 3]);
        $items = self::items($page);
        self::assertSame([['2', 'bot', null, 'Mercurius', 'ответ'], ['3', 'person', null, 'Гость', 'три'], ['4', 'bot', null, 'Mercurius', 'кадр']],
            array_map(static fn(array $i): array => [$i['id'], $i['author'], $i['member'], $i['name'], $i['text']], $items));
        self::assertCount(3, $items);
        $entry = $items[2]['entry'] ?? null;
        self::assertIsInt($entry);
        self::assertSame([['name' => 'a.png', 'mime' => 'image/png', 'size' => 4, 'file' => $entry . ':0']], $items[2]['files'] ?? null);
        self::assertIsInt($page['next']);
        $older = self::items($this->result($this->vera, 'chat.history', ['chat' => self::PLACE, 'before' => $page['next']]));
        self::assertSame([['1', 'person', $this->vera->id]], array_map(static fn(array $i): array => [$i['id'], $i['author'], $i['member']], $older), 'a person of the messenger who is a member is named');
        self::assertNull($this->result($this->vera, 'chat.history', ['chat' => self::PLACE, 'before' => $page['next']])['next']);
    }

    public function testOnlyTheAgentOwnerSwitchesTheModeOfAPlaceAndEveryReaderSeesIt(): void {
        // spec: brief/channels.md#режим-агента-в-месте
        /** @var \ArrayObject<int, array{string, bool}> $asked */
        $asked = new \ArrayObject();
        $this->protocol->useGroupMode(function (\OpenCCK\Domain\Messenger\Place $place, bool $free) use ($asked): bool {
            $asked->append([(string) $place, $free]);
            return $this->groups->setMode($place->messenger, $place->chatId, $free ? Group::FREE : Group::MENTION) !== null;
        });
        $item = function (Member $m): array {
            foreach (self::items($this->result($m, 'chats.list')) as $chat) {
                if (($chat['id'] ?? null) === self::PLACE) {
                    return [$chat['mentionOnly'] ?? null, $chat['canMode'] ?? null];
                }
            }
            self::fail('no place in the list');
        };
        self::assertSame([true, true], $item($this->agentOwner));
        self::assertSame([true, false], $item($this->roman), 'the owner of the project sees the mode and does not change it');

        self::assertSame(-32003, $this->refusal($this->roman, 'chats.mentionOnly', ['chat' => self::PLACE, 'on' => false]));
        self::assertSame(-32004, $this->refusal($this->oleg, 'chats.mentionOnly', ['chat' => self::PLACE, 'on' => false]), 'who does not read the place learns nothing');
        self::assertCount(0, $asked);

        self::assertSame(['ok' => true], $this->result($this->agentOwner, 'chats.mentionOnly', ['chat' => self::PLACE, 'on' => false]));
        self::assertSame([[self::PLACE, true]], $asked->getArrayCopy());
        self::assertSame([false, false], $item($this->vera));

        $this->groups->reset('telegram', self::GROUP);
        self::assertSame([null, null], $item($this->agentOwner), 'a group that waits for its card has no mode to switch');
        self::assertSame(-32004, $this->refusal($this->agentOwner, 'chats.mentionOnly', ['chat' => self::PLACE, 'on' => true]));
    }

    public function testANewerPageOfAPlaceFollowsARow(): void {
        foreach (['1' => 'один', '2' => 'два', '3' => 'три', '4' => 'четыре'] as $id => $text) {
            $this->feed->heard($this->said($text, (string) $id));
        }
        $all = self::items($this->result($this->vera, 'chat.history', ['chat' => self::PLACE]));
        self::assertCount(4, $all);
        $rows = array_map(static fn(array $i): mixed => $i['row'] ?? null, $all);
        self::assertSame(array_map(static fn(array $i): mixed => $i['entry'] ?? null, $all), $rows);

        $page = $this->result($this->vera, 'chat.history', ['chat' => self::PLACE, 'after' => $rows[0], 'limit' => 2]);
        self::assertSame(['два', 'три'], array_column(self::items($page), 'text'));
        self::assertSame($rows[2], $page['prev']);
        $end = $this->result($this->vera, 'chat.history', ['chat' => self::PLACE, 'after' => $page['prev']]);
        self::assertSame(['четыре'], array_column(self::items($end), 'text'));
        self::assertNull($end['prev']);
        self::assertSame(-32602, $this->refusal($this->vera, 'chat.history', ['chat' => self::PLACE, 'after' => 1, 'before' => 9]), 'one direction a page');

        $at = $this->result($this->vera, 'chat.history', ['chat' => self::PLACE, 'at' => '3', 'limit' => 2]);
        self::assertSame(['два', 'три'], array_column(self::items($at), 'text'), 'the page ends with the message');
        self::assertSame([$rows[1], $rows[2]], [$at['next'], $at['prev']]);
        self::assertNull($this->result($this->vera, 'chat.history', ['chat' => self::PLACE, 'at' => '4'])['prev']);
        self::assertSame([], self::items($this->result($this->vera, 'chat.history', ['chat' => self::PLACE, 'at' => 'nothing'])));
        self::assertSame(-32602, $this->refusal($this->vera, 'chat.history', ['chat' => self::PLACE, 'at' => '3', 'before' => 9]));
        self::assertSame(-32602, $this->refusal($this->vera, 'chat.history', ['chat' => self::PLACE, 'at' => str_repeat('x', 300)]));
    }

    public function testNewEntriesAreLiveEventsOfThePlaceForItsReadersAndAreReplayed(): void {
        $vera = $this->connect($this->vera);
        $oleg = $this->connect($this->oleg);
        $epoch = $this->ws->epoch();

        $this->feed->heard($this->said('привет', '1', '555', 'Гость'));
        $this->feed->sent(self::GROUP, '7', '2', 'Выполняю…', null);
        $this->feed->edited(self::GROUP, '2', 'Готово');
        $this->feed->deleted(self::GROUP, '2');

        self::assertSame([[self::PLACE, 1, 'message', '1'], [self::PLACE, 2, 'message', '2'], [self::PLACE, 3, 'edit', '2'], [self::PLACE, 4, 'delete', '2']],
            array_map(static fn(array $f): array => [$f['chat'], $f['seq'], $f['type'], $f['id']], $vera->frames));
        self::assertSame('Гость', $vera->frames[0]['name']);
        self::assertSame('Готово', $vera->frames[2]['text']);
        self::assertSame([], $oleg->frames, 'no events of a place one does not read');
        $since = $this->result($this->rita, 'chat.since', ['chat' => self::PLACE, 'seq' => 2, 'epoch' => $epoch]);
        self::assertSame(['edit', 'delete'], array_map(static fn(array $e): mixed => $e['type'] ?? null, self::items($since, 'events')));
        self::assertSame([], $this->historyRows->page(self::PLACE, null, 10), 'the feed is the history of a place');
    }

    public function testAMessageGoesIntoThePlaceFromTheBotUnderTheAuthorAndReachesTheAgentAsTheMember(): void {
        $answer = $this->result($this->vera, 'chat.submit', ['chat' => self::PLACE, 'text' => "посчитай\nсчёт", 'clientId' => 'c1']);

        self::assertSame([['send', self::GROUP, "👤 Vera 👤 Boss: bold !channel:\n\nпосчитай\nсчёт"]], $this->bot->log, 'one line of the name, without markup');
        self::assertSame(['7'], $this->bot->threads);
        self::assertSame(['ack' => '100', 'duplicate' => false], $answer);
        self::assertCount(1, $this->heard);
        $m = $this->heard[0];
        self::assertSame(['telegram', self::GROUP, 'ws:p' . $this->vera->id, "посчитай\nсчёт", '100', '7', false, ChatType::Group, true, 'Дом'],
            [$m->messenger, $m->chatId, $m->userId, $m->text, $m->messageId, $m->threadId, $m->isPrivateChat, $m->chatKind, $m->threadIsConversation, $m->chatTitle]);
        self::assertSame($this->vera->id, $this->members->findByMessengerAccount('telegram', $m->userId)?->id);

        // the feed keeps it once, as the bot sent it
        $this->feed->sent(self::GROUP, '7', '100', $this->bot->log[0][2], null);
        $this->feed->heard($m);
        self::assertCount(1, $this->feedRows->entries);

        self::assertSame(['ack' => '100', 'duplicate' => true], $this->result($this->vera, 'chat.submit', ['chat' => self::PLACE, 'text' => 'посчитай', 'clientId' => 'c1']));
        self::assertCount(1, $this->bot->log, 'a repeat sends nothing');
        self::assertCount(1, $this->heard);
    }

    /** The channel as the server has it: the owners' broadcast over the messenger, writing what the bot sends to the feed. */
    private function wired(): AppPlaces {
        $channel = new \OpenCCK\App\Service\AgentOwnersBroadcast($this->bot, new \OpenCCK\App\Service\AgentOwnerDirectory($this->members, 'telegram', '42'), new \OpenCCK\Test\Support\InMemoryAgentOwnerCardRepository());
        $channel->useFeed($this->feed);
        $places = new AppPlaces($this->feedRows, $channel, $this->ws, $this->members, $this->groups, $this->bot->download(...), new NullLogger(), 'Mercurius');
        $this->feed->useListener($places->fed(...));
        $this->feed->useRelay($places->relayed(...));
        $channel->useStatusListener($places->status(...));
        $this->channel = $channel;
        return $places;
    }

    private ?\OpenCCK\App\Service\AgentOwnersBroadcast $channel = null;
    private AppPlaces $places;

    /** spec: brief/client-app.md#состояние-хода-в-месте — two runs of one place: it works until the last of them ends */
    public function testAPlaceWorksUntilItsLastRunEnds(): void {
        $places = $this->wired();
        $rita = $this->connect($this->rita);
        [$working, $idle] = [\Mercurius\Messenger\SessionStatus::Working, \Mercurius\Messenger\SessionStatus::Idle];
        $told = fn(): array => array_map(static fn(array $f): mixed => $f['status'] ?? null, $rita->frames);
        $seen = [];
        $look = static function () use ($places, &$seen): void {
            $seen[] = $places->workingSince(self::PLACE) !== null;
        };
        $look();
        $this->channel?->setStatus(self::GROUP, '7', $working);
        $look();
        $this->channel?->setStatus(self::GROUP, '7', $working);
        $this->channel?->setStatus(self::GROUP, '7', $idle);
        self::assertSame(['working'], $told(), 'one of the two still works');
        $look();
        $this->channel?->setStatus(self::GROUP, '7', $idle);
        $this->channel?->setStatus(self::GROUP, '7', $idle);
        self::assertSame(['working', 'idle', 'idle'], $told());
        $look();
        $this->channel?->setStatus('ws:p5', null, $working);
        self::assertNotNull($places->workingSince('ws:p5'), 'a chat of the app too');
        self::assertSame([false, true, true, false], $seen);
    }

    /** The line `👤 <name>:` is for the people of the messenger: in the app the message is the member's own. */
    public function testAMessageFromTheAppIsTheMembersOwnInTheApp(): void {
        $places = $this->wired();
        $rita = $this->connect($this->rita);
        $place = AppPlaces::parse(self::PLACE);
        self::assertNotNull($place);

        $places->submit($this->roman, $place, 'c1', "посчитай\n\nсчёт", static fn(): array => [['name' => 'plan.pdf', 'mime' => null, 'bytes' => '%PDF']]);
        $this->channel?->send(new \Mercurius\Messenger\OutgoingMessage(self::GROUP, "👤 Roman:\n\nэто написал агент", threadId: '7'));

        self::assertSame("👤 Roman:\n\nпосчитай\n\nсчёт", $this->bot->log[0][2], 'the messenger shows who wrote it');
        $seen = static fn(array $i): array => [$i['author'] ?? null, $i['member'] ?? null, $i['name'] ?? null, $i['text'] ?? null];
        $expected = [
            ['person', $this->roman->id, 'Roman', "посчитай\n\nсчёт"],
            ['person', $this->roman->id, 'Roman', ''],
            ['bot', null, 'Mercurius', "👤 Roman:\n\nэто написал агент"],
        ];
        self::assertSame($expected, array_map($seen, $rita->frames), 'as it comes');
        self::assertSame($expected, array_map($seen, self::items($this->result($this->rita, 'chat.history', ['chat' => self::PLACE]))), 'and in the history; the agent cannot pose as a member');
    }

    /** spec: brief/client-app.md#состояние-хода-в-месте — whoever started the run, the readers of the place see that the agent works */
    public function testThePlaceTellsItsReadersThatTheAgentWorks(): void {
        $this->wired();
        $rita = $this->connect($this->rita);
        $oleg = $this->connect($this->oleg);

        $this->channel?->setStatus(self::GROUP, '7', \Mercurius\Messenger\SessionStatus::Working);
        $this->channel?->setStatus(self::GROUP, '7', \Mercurius\Messenger\SessionStatus::Idle);
        $this->channel?->setStatus('42', null, \Mercurius\Messenger\SessionStatus::Working);

        self::assertSame([[self::PLACE, 'status', 'working'], [self::PLACE, 'status', 'idle']], array_map(static fn(array $f): array => [$f['chat'] ?? null, $f['type'] ?? null, $f['status'] ?? null], $rita->frames));
        self::assertIsString($rita->frames[0]['since'] ?? null);
        self::assertSame([], $oleg->frames);
    }

    /** spec: brief/client-app.md#состояние-хода-в-месте — the time of a turn is counted from its run */
    public function testAPlaceTellsWhenTheTurnBegan(): void {
        $places = $this->wired();
        $asked = [];
        $places->useBeginning(static function (string $chat) use (&$asked): string {
            $asked[] = $chat;
            return '2026-12-31T03:57:55+00:00';
        });
        $rita = $this->connect($this->rita);
        $this->channel?->setStatus(self::GROUP, '7', \Mercurius\Messenger\SessionStatus::Working);
        $this->channel?->setStatus(self::GROUP, '7', \Mercurius\Messenger\SessionStatus::Idle);
        self::assertSame('2026-12-31T03:57:55+00:00', $rita->frames[0]['since'] ?? null);
        self::assertSame([self::PLACE], $asked);
    }

    /** spec: brief/client-app.md#ход-ждёт-решения — a turn that waits for a card is not told as plain work */
    public function testThePlaceTellsThatTheTurnWaitsForADecision(): void {
        $this->wired();
        $rita = $this->connect($this->rita);
        $tell = fn(\Mercurius\Messenger\SessionStatus $s): ?bool => $this->channel?->setStatus(self::GROUP, '7', $s);

        $tell(\Mercurius\Messenger\SessionStatus::Working);
        $tell(\Mercurius\Messenger\SessionStatus::Waiting);
        // another run of the same place begins: the place works again
        $tell(\Mercurius\Messenger\SessionStatus::Working);
        $tell(\Mercurius\Messenger\SessionStatus::Idle);
        $tell(\Mercurius\Messenger\SessionStatus::Idle);

        self::assertSame(['working', 'waiting', 'working', 'idle'], array_map(static fn(array $f): mixed => $f['status'] ?? null, $rita->frames));
    }

    public function testARefusalOfTheMessengerIsAnErrorAndNothingReachesTheAgent(): void {
        $this->bot->sendResults[] = SendResult::failed(SendErrorKind::Forbidden, 'bot was kicked from the group');

        try {
            $this->protocol->call($this->vera, 1, 'chat.submit', ['chat' => self::PLACE, 'text' => 'x', 'clientId' => 'k1']);
            self::fail('refused');
        } catch (RpcError $e) {
            self::assertSame([AppPlaces::REFUSED, 'bot was kicked from the group'], [$e->getCode(), $e->getMessage()]);
        }
        self::assertSame([], $this->heard);
        $this->result($this->vera, 'chat.submit', ['chat' => self::PLACE, 'text' => 'x', 'clientId' => 'k1']);
        self::assertCount(1, $this->heard, 'a refused message may be sent again');
    }

    public function testUploadsGoAfterTheTextAndOnlyTheMembersOwnIntoThisPlace(): void {
        $upload = $this->result($this->vera, 'files.upload', ['chat' => self::PLACE, 'name' => 'plan.pdf', 'size' => 4, 'mime' => 'application/pdf']);
        $entry = $this->tickets->take(substr(self::str($upload['url'] ?? null), strlen(AppProtocol::FILES_PATH)), AppFileTickets::UPLOAD);
        self::assertNotNull($entry);
        $this->files->arrived($entry['file'], $this->ws->keepUpload('p' . $this->vera->id, 'plan.pdf', 'application/pdf', '%PDF'));
        $foreign = $this->result($this->roman, 'files.upload', ['chat' => self::PLACE, 'name' => 'x.txt', 'size' => 1]);

        self::assertSame(-32602, $this->refusal($this->vera, 'chat.submit', ['chat' => self::PLACE, 'text' => 'x', 'clientId' => 'f0', 'files' => [['file' => $foreign['file']]]]));
        self::assertSame(-32602, $this->refusal($this->vera, 'chat.submit', ['chat' => self::PLACE, 'text' => 'x', 'clientId' => 'f0', 'files' => [['name' => 'a', 'content_base64' => 'YQ==']]]));
        $this->bot->sendResults[] = SendResult::failed(SendErrorKind::Forbidden, 'kicked');
        self::assertSame(AppPlaces::REFUSED, $this->refusal($this->vera, 'chat.submit', ['chat' => self::PLACE, 'text' => 'план', 'clientId' => 'f1', 'files' => [['file' => $upload['file']]]]));
        self::assertCount(0, $this->bot->files, 'nothing is taken from a message the messenger refused');
        $this->result($this->vera, 'chat.submit', ['chat' => self::PLACE, 'text' => 'план', 'clientId' => 'f1', 'files' => [['file' => $upload['file']]]]);

        self::assertSame([[self::GROUP, 'plan.pdf', '%PDF']], $this->bot->files);
        self::assertSame(['7'], $this->bot->fileThreads);
        $told = $this->heard[0]->attachments ?? [];
        self::assertSame([['plan.pdf', 'application/pdf', 4]], array_map(static fn(\Mercurius\Messenger\Attachment $a): array => [$a->fileName, $a->mimeType, $a->size], $told), 'the agent gets the file with the words');
        self::assertSame('%PDF', $this->ws->download($told[0]->fileId, 100));
        self::assertSame(-32602, $this->refusal($this->vera, 'chat.submit', ['chat' => self::PLACE, 'text' => 'ещё', 'clientId' => 'f2', 'files' => [['file' => $upload['file']]]]), 'an upload goes once');
    }

    /** spec: brief/client-app.md#большие-файлы-чатов */
    public function testABigFileOfTheBotIsGivenFromTheShelfToTheReadersOfItsPlaceOnly(): void {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shelf-' . bin2hex(random_bytes(6));
        $shelf = new \OpenCCK\App\Api\FileShelf($root, 100_000_000, new NullLogger(), static fn(): ?float => null);
        $this->feed->useShelf($shelf);
        $path = $root . '.src';
        file_put_contents($path, str_repeat('x', \OpenCCK\App\Peer\PlaceFeed::FILE_MAX + 1));
        try {
            $this->feed->sentFileAt(self::GROUP, '7', '4', 'film.mp4', $path, 'video', null);
            $entry = $this->feedRows->page('telegram', self::GROUP, '7', null, null, null, 10)[0];
            $places = $this->places = new AppPlaces($this->feedRows, $this->bot, $this->ws, $this->members, $this->groups, $this->bot->download(...), new NullLogger(), shelf: $shelf);
            $place = AppPlaces::parse(self::PLACE);
            self::assertNotNull($place);
            $other = AppPlaces::parse('telegram:' . self::GROUP . '#8');
            self::assertNotNull($other);
            self::assertSame([true, false, false], [$places->shelved($place, $entry->id . ':0'), $places->shelved($other, $entry->id . ':0'), $places->shelved($place, $entry->id . ':1')]);
            $this->feed->deleted(self::GROUP, '4');
            self::assertFalse($shelf->has(\OpenCCK\App\Api\FileShelf::FEED, $entry->id . ':0'), 'a deleted message takes its file with it');
        } finally {
            unlink($path);
            @rmdir($root . '/' . sha1(\OpenCCK\App\Api\FileShelf::FEED));
            @rmdir($root);
        }
    }

    /** spec: brief/client-app.md#большие-файлы-чатов */
    public function testABigFileOfAPersonIsBroughtFromItsMessengerOntoTheDisk(): void {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shelf-' . bin2hex(random_bytes(6));
        $shelf = new \OpenCCK\App\Api\FileShelf($root, 1_000_000_000, new NullLogger(), static fn(): ?float => null);
        $this->bot->caps = new \Mercurius\Messenger\Capabilities(true, 4096, true, downloadLimitBytes: 2_000_000_000);
        $this->bot->downloads['BIG'] = 'FILM';
        $video = static fn(string $id, int $size): \Mercurius\Messenger\Attachment => new \Mercurius\Messenger\Attachment(\Mercurius\Messenger\AttachmentKind::Video, $id, 'film.mp4', 'video/mp4', $size);
        $this->feed->heard(new IncomingMessage('telegram', self::GROUP, '555', null, 'Гость', '', '5', null, false, new DateTimeImmutable(), 'u5', '7',
            attachments: [$video('BIG', 500_000_000), $video('GONE', 500_000_000), $video('SMALL', 1000)], isForum: true, threadIsConversation: true));
        $entry = $this->feedRows->page('telegram', self::GROUP, '7', null, null, null, 10)[0];
        $places = $this->places = new AppPlaces($this->feedRows, $this->bot, $this->ws, $this->members, $this->groups, $this->bot->download(...), new NullLogger(), shelf: $shelf);
        $place = AppPlaces::parse(self::PLACE);
        self::assertNotNull($place);
        try {
            self::assertSame([true, false, false], array_map(fn(int $no): bool => $places->bring($place, $entry->id . ':' . $no), [0, 1, 2]));
            self::assertSame(4, $shelf->find(\OpenCCK\App\Api\FileShelf::FEED, $entry->id . ':0')['size'] ?? null);
        } finally {
            $shelf->forgetChat(\OpenCCK\App\Api\FileShelf::FEED);
            @rmdir($root . '/parts');
            @rmdir($root);
        }
    }

    /** spec: brief/client-app.md#видео-в-чате */
    public function testABigVideoOfTheBotIsTakenFromTheMessengerAndOneNobodyHasIsOnlyNamed(): void {
        $big = str_repeat('x', \OpenCCK\App\Peer\PlaceFeed::FILE_MAX + 1);
        $this->bot->downloads['BAAC'] = $big;
        $this->feed->sentFile(self::GROUP, '7', '4', 'film.mp4', $big, 'video', null, 'BAAC');
        $this->feed->sentFile(self::GROUP, '7', '5', 'old.mp4', $big, 'video', null);
        $items = self::items($this->result($this->rita, 'chat.history', ['chat' => self::PLACE]));
        self::assertCount(2, $items);

        $file = self::fileOf($items[0]);
        $this->result($this->rita, 'files.get', ['chat' => self::PLACE, 'file' => $file]);
        self::assertSame(strlen($big), strlen($this->files->get(self::PLACE, $file)['bytes'] ?? ''));
        self::assertSame([['name' => 'old.mp4', 'mime' => 'video/mp4', 'size' => strlen($big), 'file' => null]], $items[1]['files'] ?? null);
    }

    public function testAFileOfThePlaceIsGivenByTicketFromTheCopyOrTheMessenger(): void {
        $this->feed->sentFile(self::GROUP, '7', '4', 'a.png', "\x89PNG", 'photo', null);
        $this->bot->downloads['AgAC'] = 'JPEG';
        $this->feed->heard(new IncomingMessage('telegram', self::GROUP, '555', null, 'Гость', 'фото', '5', null, false, new DateTimeImmutable(), 'u5', '7',
            attachments: [new \Mercurius\Messenger\Attachment(\Mercurius\Messenger\AttachmentKind::Photo, 'AgAC', 'p.jpg', 'image/jpeg', 4)], isForum: true, threadIsConversation: true));
        $this->feed->heard(new IncomingMessage('telegram', self::GROUP, '555', null, 'Гость', 'нет', '6', null, false, new DateTimeImmutable(), 'u6', '7',
            attachments: [new \Mercurius\Messenger\Attachment(\Mercurius\Messenger\AttachmentKind::Photo, 'gone', 'q.jpg', 'image/jpeg', 4)], isForum: true, threadIsConversation: true));
        $items = self::items($this->result($this->rita, 'chat.history', ['chat' => self::PLACE]));
        self::assertCount(3, $items);
        [$bot, $person, $lost] = [self::fileOf($items[0]), self::fileOf($items[1]), self::fileOf($items[2])];

        foreach ([[$bot, "\x89PNG"], [$person, 'JPEG']] as [$file, $bytes]) {
            $url = self::str($this->result($this->rita, 'files.get', ['chat' => self::PLACE, 'file' => $file])['url'] ?? null);
            $ticket = $this->tickets->take(substr($url, strlen(AppProtocol::FILES_PATH)), AppFileTickets::DOWNLOAD);
            self::assertSame([self::PLACE, $file], [$ticket['chat'] ?? null, $ticket['file'] ?? null]);
            self::assertSame($bytes, $this->files->get(self::PLACE, $file)['bytes'] ?? null);
        }
        self::assertSame(-32004, $this->refusal($this->rita, 'files.get', ['chat' => self::PLACE, 'file' => $lost]), 'gone');
        self::assertSame(-32004, $this->refusal($this->oleg, 'files.get', ['chat' => self::PLACE, 'file' => $bot]));
        self::assertSame(-32004, $this->refusal($this->rita, 'files.get', ['chat' => self::PLACE, 'file' => '999:0']));
    }

    public function testTheAuthorNameIsOneShortLineWithoutMarkup(): void {
        $long = $this->person('81', str_repeat('я', 100));
        self::assertSame(str_repeat('я', AppPlaces::NAME_MAX), AppPlaces::authorName($long));
        self::assertSame('#' . $this->oleg->id, AppPlaces::authorName(new Member($this->oleg->id, \OpenCCK\Domain\Entity\MemberType::Human, Role::user(), "\u{200B}\n*_`", MemberStatus::Active)));
    }
}
