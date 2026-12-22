<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use DateTimeImmutable;
use Mercurius\Messenger\Attachment;
use Mercurius\Messenger\AttachmentKind;
use Mercurius\Messenger\IncomingMessage;
use OpenCCK\App\Api\AppHistory;
use OpenCCK\Test\Support\InMemoryAppMessageRepository;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/client-app.md#устройство-протокола — the history of chats of the messenger ws: the text whole,
 *       buttons and files, pages from the newest
 */
final class AppHistoryTest extends TestCase {
    private InMemoryAppMessageRepository $messages;
    private AppHistory $history;

    protected function setUp(): void {
        parent::setUp();
        $this->messages = new InMemoryAppMessageRepository();
        $this->history = new AppHistory($this->messages, 'Mercurius');
    }

    /** @param list<Attachment> $attachments */
    private static function heard(string $chat, string $id, string $text, array $attachments = []): IncomingMessage {
        return new IncomingMessage('ws', $chat, 'p7', null, 'Vera', $text, $id, null, false, new DateTimeImmutable(), 'ws:' . $id, attachments: $attachments);
    }

    public function testPageNewestFirstThenOlder(): void {
        for ($i = 1; $i <= 150; $i++) {
            $this->history->sent('ws:c1', ['type' => 'message', 'id' => 'm' . $i, 'text' => 'text ' . $i, 'buttons' => [], 'reply_to' => null, 'seq' => $i]);
        }
        $this->history->sent('ws:c2', ['type' => 'message', 'id' => 'm1', 'text' => 'another chat', 'buttons' => []]);

        $first = $this->history->page('ws:c1', null, 100);
        self::assertCount(100, $first['items']);
        self::assertSame('text 51', $first['items'][0]['text'], 'a page reads oldest first');
        self::assertSame('text 150', $first['items'][99]['text']);
        self::assertNotNull($first['next']);

        $second = $this->history->page('ws:c1', $first['next'], 100);
        self::assertCount(50, $second['items']);
        self::assertSame('text 1', $second['items'][0]['text']);
        self::assertSame('text 50', $second['items'][49]['text']);
        self::assertNull($second['next'], 'nothing older');
    }

    public function testANewerPageFollowsARowOldestFirstAndSaysWhenItReachesTheEnd(): void {
        for ($i = 1; $i <= 150; $i++) {
            $this->history->sent('ws:c1', ['type' => 'message', 'id' => 'm' . $i, 'text' => 'text ' . $i, 'buttons' => [], 'reply_to' => null, 'seq' => $i]);
        }
        $this->history->sent('ws:c2', ['type' => 'message', 'id' => 'm1', 'text' => 'another chat', 'buttons' => []]);
        $oldest = $this->history->page('ws:c1', $this->history->page('ws:c1', null, 100)['next'], 100);
        // every item names the row the cursors are made of
        $row = $oldest['items'][9]['row'];

        $newer = $this->history->page('ws:c1', null, 100, $row);
        self::assertSame('text 11', $newer['items'][0]['text'], 'the first message after the row');
        self::assertSame('text 110', $newer['items'][99]['text']);
        $prev = $newer['prev'] ?? null;
        self::assertSame($newer['items'][99]['row'], $prev, 'more is newer: the cursor is the last row of the page');
        self::assertSame($newer['items'][0]['row'], $newer['next']);

        $last = $this->history->page('ws:c1', null, 100, $prev);
        self::assertSame(['text 111', 'text 150'], [$last['items'][0]['text'], $last['items'][39]['text']]);
        self::assertTrue(array_key_exists('prev', $last) && $last['prev'] === null, 'the page reaches the end');
        self::assertSame(['items' => [], 'next' => null, 'prev' => null], $this->history->page('ws:c1', null, 100, $last['items'][39]['row']));
    }

    public function testAPageEndsWithAMessageAndSaysWhetherNewerOnesFollow(): void {
        for ($i = 1; $i <= 30; $i++) {
            $this->history->sent('ws:c1', ['type' => 'message', 'id' => 'm' . $i, 'text' => 'text ' . $i, 'buttons' => []]);
        }
        $this->history->sent('ws:c2', ['type' => 'message', 'id' => 'other', 'text' => 'another chat', 'buttons' => []]);

        $page = $this->history->pageAt('ws:c1', 'm20', 5);
        self::assertSame(['text 16', 'text 20'], [$page['items'][0]['text'], $page['items'][4]['text']]);
        self::assertSame($page['items'][0]['row'], $page['next']);
        self::assertSame($page['items'][4]['row'], $page['prev'], 'newer messages follow: the cursor is the row of the message');

        $last = $this->history->pageAt('ws:c1', 'm30', 100);
        self::assertCount(30, $last['items']);
        self::assertSame([null, null], [$last['next'], $last['prev']]);
        self::assertSame(['items' => [], 'next' => null, 'prev' => null], $this->history->pageAt('ws:c1', 'other', 5), 'a message of another chat is not found');
        self::assertSame(['items' => [], 'next' => null, 'prev' => null], $this->history->pageAt('ws:c1', 'gone', 5));
    }

    public function testEditAndDeleteChangeHistory(): void {
        $this->history->sent('ws:c1', ['type' => 'message', 'id' => 'm1', 'text' => 'draft', 'buttons' => [[['text' => 'Yes', 'data' => 'y']]]]);
        $this->history->sent('ws:c1', ['type' => 'message', 'id' => 'm2', 'text' => 'gone', 'buttons' => []]);

        $this->history->sent('ws:c1', ['type' => 'edit', 'id' => 'm1', 'text' => 'final', 'buttons' => []]);
        $this->history->sent('ws:c1', ['type' => 'delete', 'id' => 'm2']);
        $this->history->sent('ws:c1', ['type' => 'edit', 'id' => 'm9', 'text' => 'unknown message', 'buttons' => []]);

        $items = $this->history->page('ws:c1', null, 100)['items'];
        self::assertCount(1, $items);
        self::assertSame(['m1', 'final', [], 'bot', 'Mercurius'], [$items[0]['id'], $items[0]['text'], $items[0]['buttons'], $items[0]['author'], $items[0]['name']]);
        self::assertNotNull($items[0]['editedAt']);
    }

    public function testTextKeptWhole(): void {
        $long = str_repeat('я', 60000);
        $this->history->heard(self::heard('ws:c1', 'c1', $long));

        $items = $this->history->page('ws:c1', null, 10)['items'];
        self::assertSame($long, $items[0]['text']);
        self::assertSame(['person', 7, 'Vera'], [$items[0]['author'], $items[0]['member'], $items[0]['name']]);
    }

    public function testFilesKeepNameKindAndSizeNeverTheContent(): void {
        $this->history->heard(self::heard('ws:c1', 'c1', '', [new Attachment(AttachmentKind::Photo, 'ws:f1', 'cat.png', 'image/png', 1234)]));
        $this->history->sent('ws:c1', ['type' => 'file', 'id' => 'm2', 'kind' => 'document', 'name' => 'report.pdf', 'caption' => 'Отчёт', 'content_base64' => base64_encode('12345')]);

        $items = $this->history->page('ws:c1', null, 10)['items'];
        self::assertSame([['name' => 'cat.png', 'mime' => 'image/png', 'size' => 1234, 'file' => 'ws:f1', 'kind' => 'photo']], $items[0]['files']);
        self::assertSame([['name' => 'report.pdf', 'mime' => null, 'size' => 5, 'file' => 'm2', 'kind' => 'document']], $items[1]['files']);
        self::assertSame('Отчёт', $items[1]['text']);
        self::assertStringNotContainsString('MTIzNDU', json_encode($items, JSON_THROW_ON_ERROR));
    }

    /**
     * spec: brief/client-app.md#голос-в-клиентском-приложении — a voice keeps its kind and duration, what it said comes
     * later from the transcript event; a voice of the agent is a voice too
     */
    public function testAVoiceKeepsItsDurationAndLaterWhatItSaid(): void {
        $this->history->heard(self::heard('ws:c1', 'c1', '', [new Attachment(AttachmentKind::Voice, 'ws:u1', 'voice.webm', 'audio/webm', 4, 7)]));
        $this->history->sent('ws:c1', ['type' => 'file', 'id' => 'm2', 'kind' => 'voice', 'name' => 'speech.ogg', 'caption' => null, 'content_base64' => base64_encode('OggS')]);

        $files = $this->history->page('ws:c1', null, 10)['items'][0]['files'];
        self::assertSame(['voice', 7], [$files[0]['kind'], $files[0]['duration'] ?? null]);
        self::assertArrayHasKey('transcript', $files[0], 'not recognised yet');
        self::assertSame(['transcript' => null], array_intersect_key($files[0], ['transcript' => true]));

        $this->history->sent('ws:c1', ['type' => 'transcript', 'message' => 'c1', 'file' => 'ws:u1', 'text' => 'привет', 'seq' => 3]);

        $items = $this->history->page('ws:c1', null, 10)['items'];
        self::assertSame('привет', $items[0]['files'][0]['transcript'] ?? null);
        self::assertSame('voice', $items[1]['files'][0]['kind']);
        self::assertCount(2, $items, 'a transcript is not a message of its own');
    }

    /** spec: brief/client-app.md#голос-в-клиентском-приложении — a file kept before files had kinds gets one by its type */
    public function testAFileKeptWithoutAKindGetsOneByItsType(): void {
        self::assertSame('audio', \OpenCCK\Domain\Messenger\AppMessage::file(['name' => 'a.ogg', 'mime' => 'audio/ogg', 'size' => 1, 'file' => 'ws:f1'])['kind'] ?? null);
        self::assertSame('document', \OpenCCK\Domain\Messenger\AppMessage::file(['name' => 'a', 'kind' => 'unknown'])['kind'] ?? null);
        self::assertNull(\OpenCCK\Domain\Messenger\AppMessage::file(['mime' => 'audio/ogg']));
    }

    public function testTheEndOfAStreamIsTheBotMessageAndTheRestOfTheStreamIsNot(): void {
        $this->history->sent('ws:c1', ['type' => 'stream.start', 'stream' => 'st1', 'text' => '']);
        $this->history->sent('ws:c1', ['type' => 'stream.delta', 'stream' => 'st1', 'text' => 'Отв']);
        $this->history->sent('ws:c1', ['type' => 'stream.step', 'stream' => 'st1', 'step' => 'c1', 'title' => 'search', 'state' => 'running']);
        $this->history->sent('ws:c1', ['type' => 'status', 'status' => 'working']);
        $this->history->sent('ws:c1', ['type' => 'stream.stop', 'stream' => 'st1', 'text' => 'Ответ', 'message' => 'm5']);
        // a stream that did not become a message: the answer comes as messages
        $this->history->sent('ws:c1', ['type' => 'stream.stop', 'stream' => 'st2', 'text' => '', 'message' => null]);

        $items = $this->history->page('ws:c1', null, 10)['items'];
        self::assertSame([['m5', 'Ответ', 'bot']], array_map(static fn(array $i): array => [$i['id'], $i['text'], $i['author']], $items));
    }

    public function testForgetDropsTheHistoryOfAChat(): void {
        $this->history->sent('ws:c1', ['type' => 'message', 'id' => 'm1', 'text' => 'x', 'buttons' => []]);
        $this->history->forget('ws:c1');

        self::assertSame(['items' => [], 'next' => null], $this->history->page('ws:c1', null, 10));
    }

    /** a page fits one text of the device protocol: long messages cut it short and `next` goes on from there */
    public function testAPageFitsOneTextOfTheDeviceProtocol(): void {
        $long = str_repeat('я', 60000);
        for ($i = 1; $i <= 30; $i++) {
            $this->history->heard(self::heard('ws:c1', 'c' . $i, $long . $i));
        }

        $first = $this->history->page('ws:c1', null, 100);
        $bytes = strlen((string) json_encode($first, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        self::assertLessThanOrEqual(AppHistory::PAGE_BYTES, $bytes);
        self::assertLessThan(30, count($first['items']));
        $newest = array_column($first['items'], 'text');
        self::assertSame($long . '30', array_pop($newest), 'the newest come first');
        self::assertNotNull($first['next']);

        $seen = count($first['items']);
        $next = $first['next'];
        while ($next !== null) {
            $page = $this->history->page('ws:c1', $next, 100);
            self::assertNotSame([], $page['items']);
            $seen += count($page['items']);
            $next = $page['next'];
        }
        self::assertSame(30, $seen, 'every message is reachable');
    }

    /** a message of a member is kept once — by heard(), with its member — even though the adapter publishes it too */
    public function testAPublishedMemberMessageIsNotKeptAgainAsTheBots(): void {
        $this->history->heard(self::heard('ws:c1', 'c1', 'вопрос'));
        $this->history->sent('ws:c1', ['type' => 'message', 'id' => 'c1', 'from' => 'p7', 'member' => 7, 'name' => 'Vera', 'text' => 'вопрос', 'reply_to' => null, 'files' => [], 'seq' => 1]);

        $items = $this->history->page('ws:c1', null, 10)['items'];
        self::assertCount(1, $items);
        self::assertSame('person', $items[0]['author']);
    }

    /** a failing store does not break delivery or the queue of a message: the error is logged */
    public function testAFailingStoreIsLoggedNotThrown(): void {
        $logger = new \OpenCCK\Test\Support\RecordingLogger();
        $broken = new class extends InMemoryAppMessageRepository {
            public function add(\OpenCCK\Domain\Messenger\AppMessage $message): void {
                throw new \RuntimeException('database is down');
            }
        };
        $history = new AppHistory($broken, 'Mercurius', null, $logger);

        $history->heard(self::heard('ws:c1', 'c1', 'вопрос'));
        $history->sent('ws:c1', ['type' => 'message', 'id' => 'm1', 'text' => 'ответ', 'buttons' => []]);

        self::assertCount(2, $logger->records);
    }
}
