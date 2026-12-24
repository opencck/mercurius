<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer;

use DateTimeImmutable;
use Mercurius\Messenger\Attachment;
use Mercurius\Messenger\AttachmentKind;
use Mercurius\Messenger\IncomingMessage;
use OpenCCK\App\Peer\PlaceFeed;
use OpenCCK\Domain\Peer\PlaceFeedEntry;
use OpenCCK\Infrastructure\Repository\InMemoryPlaceFeedRepository;
use PHPUnit\Framework\TestCase;

/** spec: brief/network.md#чтение-мест-агентами */
final class PlaceFeedTest extends TestCase {
    private InMemoryPlaceFeedRepository $repository;
    private PlaceFeed $feed;

    protected function setUp(): void {
        $this->repository = new InMemoryPlaceFeedRepository();
        $this->feed = new PlaceFeed(
            $this->repository,
            static fn(string $messenger, string $chatId): bool => $chatId === '-100' || $chatId === '42',
            static fn(string $chatId): string => 'telegram',
            static fn(): DateTimeImmutable => new DateTimeImmutable('2026-12-04T10:00:00Z'),
        );
    }

    /** @param list<Attachment> $attachments */
    private static function said(string $text, string $chat = '-100', array $attachments = [], string $id = '5'): IncomingMessage {
        return new IncomingMessage('telegram', $chat, '7', 'anya', 'Аня', $text, $id, '3', $chat === '42', new DateTimeImmutable('2026-12-04T09:00:00Z'), 'u' . $id, '12', false, ['is_topic_message' => true], $attachments, threadIsConversation: true);
    }

    /** @return list<PlaceFeedEntry> */
    private function entries(): array {
        return array_values($this->repository->entries);
    }

    public function testAMessageOfAPersonIsKeptWithItsTopicReplyAndFilesByTheirIds(): void {
        $photo = new Attachment(AttachmentKind::Photo, 'AgACphoto', 'photo-5.jpg', 'image/jpeg', 1200, null, 1280, 720);

        $this->feed->heard(self::said('смотри кадр', attachments: [$photo]));

        $entry = $this->entries()[0];
        self::assertSame(['telegram', '-100', '12', '5', PlaceFeedEntry::PERSON, 'Аня', 'смотри кадр', '3', '7'], [$entry->messenger, $entry->chatId, $entry->threadId, $entry->messageId, $entry->author, $entry->name, $entry->text, $entry->replyTo, $entry->userId]);
        self::assertSame([['kind' => 'photo', 'name' => 'photo-5.jpg', 'mime' => 'image/jpeg', 'size' => 1200, 'fileId' => 'AgACphoto', 'duration' => null, 'width' => 1280, 'height' => 720, 'kept' => false]], $entry->files);
        self::assertNull($this->repository->kept($entry->id, 0), 'the file of a person is not copied: it is taken from the messenger when asked');
    }

    public function testACommandOrAChatThatIsNoPlaceIsNotKept(): void {
        $this->feed->heard(self::said('/secret db hunter2'));
        $this->feed->heard(self::said('привет', chat: '555'));
        $this->feed->sent('555', null, '9', 'ответ', null);

        self::assertSame([], $this->entries());
    }

    public function testASecretIsMaskedAndADeletedMessageLeavesTheFeed(): void {
        $this->feed->heard(self::said('ключ sk-ant-api03-' . str_repeat('a', 90), chat: '42'));
        self::assertStringNotContainsString(str_repeat('a', 90), $this->entries()[0]->text);

        $this->feed->deleted('42', '5');
        self::assertSame([], $this->entries());
    }

    /** spec: brief/channels.md#правка-и-удаление-своих-сообщений */
    public function testACardStaysFixedAfterItsButtonsAreGone(): void {
        $this->feed->sent('-100', '12', '9', 'Разрешить?', null, true);
        $this->feed->edited('-100', '9', 'Разрешено');
        $this->feed->sent('-100', '12', '10', 'текст', null);
        $this->feed->edited('-100', '10', 'Выбери', true);

        self::assertSame([true, true], array_map(static fn(PlaceFeedEntry $e): bool => $e->fixed, $this->entries()));
        $this->feed->sent('-100', '12', '11', 'длинный', null, false, ['12', '13']);
        self::assertSame(['12', '13'], $this->entries()[2]->parts);
    }

    public function testTheBotIsKeptWithItsLastEditAndACopyOfItsFile(): void {
        $this->feed->sent('-100', '12', '9', 'Выполняю…', '5');
        $this->feed->edited('-100', '9', 'Выполняю search …');
        $this->feed->edited('-100', '9', 'Готово: кадр ниже');
        $this->feed->sentFile('-100', '12', '10', 'frame-2.png', "\x89PNG", 'photo', 'кадр 2');

        $entries = $this->entries();
        self::assertCount(2, $entries, 'edits change one entry');
        self::assertSame([PlaceFeedEntry::BOT, 'Готово: кадр ниже', '12', '5'], [$entries[0]->author, $entries[0]->text, $entries[0]->threadId, $entries[0]->replyTo]);
        self::assertSame('кадр 2', $entries[1]->text);
        self::assertSame(['kind' => 'photo', 'name' => 'frame-2.png', 'mime' => 'image/png', 'size' => 4, 'fileId' => '', 'duration' => null, 'width' => null, 'height' => null, 'kept' => true], $entries[1]->files[0]);
        self::assertSame("\x89PNG", $this->repository->kept($entries[1]->id, 0));
    }

    public function testAFileOfTheBotOverTheLimitIsNamedButNotCopied(): void {
        $this->feed->sentFile('-100', null, '10', 'big.mp4', str_repeat('x', PlaceFeed::FILE_MAX + 1), 'video', null);

        $entry = $this->entries()[0];
        self::assertFalse($entry->files[0]['kept']);
        self::assertNull($this->repository->kept($entry->id, 0));
    }

    /** A file the bot sent from the disk over the limit of the feed is named with its size, never read. */
    public function testABigFileFromTheDiskIsNamedWithItsSize(): void {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'feed-' . bin2hex(random_bytes(4));
        $handle = fopen($path, 'wb');
        self::assertNotFalse($handle);
        ftruncate($handle, PlaceFeed::FILE_MAX + 1);
        fclose($handle);
        try {
            $this->feed->sentFileAt('-100', '12', '10', 'film.mp4', $path, 'video', 'фильм');
        } finally {
            unlink($path);
        }

        $entry = $this->entries()[0];
        self::assertSame(PlaceFeed::FILE_MAX + 1, $entry->files[0]['size']);
        self::assertFalse($entry->files[0]['kept']);
        self::assertNull($this->repository->kept($entry->id, 0));
    }

    /**
     * What is not copied is taken from the messenger later, by the id it gave the file when it was sent.
     *
     * spec: brief/client-app.md#видео-в-чате
     */
    public function testABigFileKeepsTheIdTheMessengerGaveIt(): void {
        $big = str_repeat('x', PlaceFeed::FILE_MAX + 1);
        $this->feed->sentFile('-100', null, '10', 'film.mp4', $big, 'video', null, 'BAACfilm');
        $this->feed->sentFile('-100', null, '11', 'small.mp4', 'x', 'video', null, 'BAACsmall');

        $entries = $this->entries();
        self::assertSame([['BAACfilm', false], ['BAACsmall', true]], array_map(static fn(PlaceFeedEntry $e): array => [$e->files[0]['fileId'], $e->files[0]['kept']], $entries));
    }

    public function testALongTextIsCut(): void {
        $this->feed->sent('-100', null, '9', str_repeat('я', PlaceFeedEntry::TEXT_MAX + 50), null);

        self::assertSame(PlaceFeedEntry::TEXT_MAX, mb_strlen($this->entries()[0]->text));
    }

    /** spec: brief/network.md#личка-агента-как-место */
    public function testTheTaskOfAnAgentAndTheAnswerGoToItsPrivateConversation(): void {
        $this->feed->asked(9, 'claude', 'ctx-1', 'task-1', 'сделай кадр', [['name' => 'ref.png', 'bytes' => 'PNG', 'mediaType' => 'image/png']]);
        $this->feed->answerFile(9, 'ctx-1', 'task-1', 'frame.jpg', 'JPEG');
        $this->feed->answered(9, 'ctx-1', 'task-1', 'Готово, ключ sk-ant-api03-' . str_repeat('b', 90));

        $entries = $this->entries();
        self::assertSame([['a2a', 'a2a-9', 'ctx-1', 'task-1:in', 'person', 'claude', 'сделай кадр'], ['a2a', 'a2a-9', 'ctx-1', 'task-1:file:0', 'bot', '', '']],
            array_map(static fn(PlaceFeedEntry $e): array => [$e->messenger, $e->chatId, $e->threadId, $e->messageId, $e->author, $e->name, $e->text], array_slice($entries, 0, 2)));
        self::assertSame("PNG", $this->repository->kept($entries[0]->id, 0));
        self::assertSame('agent-9', $entries[0]->userId);
        self::assertSame("JPEG", $this->repository->kept($entries[1]->id, 0));
        self::assertSame(['task-1:out', 'task-1:in'], [$entries[2]->messageId, $entries[2]->replyTo]);
        self::assertStringNotContainsString(str_repeat('b', 90), $entries[2]->text);
    }

    /**
     * spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении — a message of the client app is kept once, as the bot's
     * message with the author line; the copy the agent gets from the member is not kept again
     */
    public function testAMessageOfTheClientAppIsKeptOnlyAsTheBotSentIt(): void {
        $this->feed->sent('-100', '12', '9', "👤 Аня:

привет", null);
        $this->feed->heard(new IncomingMessage('telegram', '-100', 'ws:p3', null, 'Аня', 'привет', '9', null, false, new DateTimeImmutable(), 'x', '12', threadIsConversation: true));

        $entries = $this->entries();
        self::assertCount(1, $entries);
        self::assertSame([PlaceFeedEntry::BOT, "👤 Аня:

привет"], [$entries[0]->author, $entries[0]->text]);
    }

    /** spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении — every new entry, edit and deletion is told to the listener */
    public function testTheListenerHearsNewEntriesEditsAndDeletions(): void {
        $heard = [];
        $this->feed->useListener(static function (string $type, PlaceFeedEntry $entry) use (&$heard): void {
            $heard[] = [$type, $entry->messageId, $entry->threadId, $entry->text];
        });

        $this->feed->heard(self::said('привет'));
        $this->feed->sent('-100', '12', '9', 'Выполняю…', null);
        $this->feed->edited('-100', '9', 'Готово');
        $this->feed->sentFile('-100', '12', '10', 'a.png', "PNG", 'photo', null);
        $this->feed->deleted('-100', '9');
        $this->feed->deleted('-100', 'unknown');
        $this->feed->sent('555', null, '11', 'не место', null);

        self::assertSame([
            ['message', '5', '12', 'привет'],
            ['message', '9', '12', 'Выполняю…'],
            ['edit', '9', '12', 'Готово'],
            ['message', '10', '12', ''],
            ['delete', '9', '12', 'Готово'],
        ], $heard);
    }

    /** spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении — the feed of a Slack channel has the bot's messages too */
    public function testABotSendIntoASlackChannelLandsInItsFeed(): void {
        \OpenCCK\App\Service\HomeMessenger::usePrefixes(['ws' => 'ws:', 'slack' => 'slack:']);
        try {
            $feed = new PlaceFeed($this->repository, static fn(string $messenger, string $chatId): bool => $messenger === 'slack' && $chatId === 'slack:C1',
                PlaceFeed::messengerOfChat(...), static fn(): DateTimeImmutable => new DateTimeImmutable());
            $feed->sent('slack:C1', '1712.5', '1712.6', "👤 Аня:\n\nпривет", null);
        } finally {
            \OpenCCK\App\Service\HomeMessenger::usePrefixes([]);
        }

        self::assertSame([['slack', 'slack:C1', PlaceFeedEntry::BOT]], array_map(static fn(PlaceFeedEntry $e): array => [$e->messenger, $e->chatId, $e->author], $this->entries()));
    }

    public function testAListenerThatFailsDoesNotStopTheFeed(): void {
        $this->feed->useListener(static function (): void {
            throw new \RuntimeException('down');
        });

        $this->feed->sent('-100', null, '9', 'ответ', null);

        self::assertCount(1, $this->entries());
    }
}
