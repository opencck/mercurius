<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use OpenCCK\Domain\Messenger\AppMessage;
use OpenCCK\Domain\Repository\AppMessageRepository;

/**
 * Behaviour every store of the history of chats of the messenger ws must have: the in-memory fake locally, PostgreSQL
 * on the server.
 */
abstract class AppMessageRepositoryContract extends AsyncTestCase {
    protected AppMessageRepository $messages;

    private static function message(string $chat, string $id, string $text, string $author = AppMessage::BOT): AppMessage {
        return new AppMessage(
            0,
            $chat,
            $id,
            $author,
            $author === AppMessage::PERSON ? 7 : null,
            $author === AppMessage::PERSON ? 'Вера' : 'Mercurius',
            $text,
            null,
            [[['text' => 'Да', 'data' => 'y']]],
            [['name' => 'a.png', 'mime' => 'image/png', 'size' => 10, 'file' => 'ws:f1', 'kind' => 'photo']],
            new DateTimeImmutable('2026-12-10 10:00:00+00:00'),
        );
    }

    public function testAMessageIsKeptOncePerChatAndId(): void {
        $this->messages->add(self::message('ws:c1', 'm1', 'первое'));
        $this->messages->add(self::message('ws:c1', 'm1', 'повтор'));
        $this->messages->add(self::message('ws:c2', 'm1', 'другой чат'));

        $page = $this->messages->page('ws:c1', null, 10);
        self::assertCount(1, $page);
        $m = $page[0];
        self::assertGreaterThan(0, $m->id);
        self::assertSame(['ws:c1', 'm1', 'bot', 'Mercurius', 'первое', null], [$m->chatId, $m->messageId, $m->author, $m->name, $m->text, $m->replyTo]);
        self::assertSame([[['text' => 'Да', 'data' => 'y']]], $m->buttons);
        self::assertSame([['name' => 'a.png', 'mime' => 'image/png', 'size' => 10, 'file' => 'ws:f1', 'kind' => 'photo']], $m->files);
        self::assertSame('2026-12-10T10:00:00+00:00', $m->at->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM));
        self::assertNull($m->editedAt);
    }

    /** spec: brief/client-app.md#голос-в-клиентском-приложении — what a voice said outlives a restart, on its own file */
    public function testTheQuoteOfAReplyIsKeptAndAMessageIsFoundById(): void {
        $this->messages->add(self::message('ws:c1', 'm1', 'Первый шаг, второй шаг'));
        $this->messages->add(new AppMessage(0, 'ws:c1', 'c2', AppMessage::PERSON, 7, 'Вера', 'почему?', 'm1', [], [], new DateTimeImmutable('2026-12-15 10:00:00+00:00'), null, 'второй шаг'));

        $reply = $this->messages->message('ws:c1', 'c2');
        $replied = $this->messages->message('ws:c1', 'm1');
        self::assertNotNull($reply);
        self::assertNotNull($replied);
        self::assertSame('второй шаг', $reply->quote);
        self::assertSame('Первый шаг, второй шаг', $replied->text);
        self::assertNull($replied->quote);
        self::assertNull($this->messages->message('ws:c2', 'm1'), 'a message of another chat');
        self::assertSame('второй шаг', $this->messages->page('ws:c1', null, 5)[0]->quote);
    }

    public function testATranscriptIsKeptOnItsFile(): void {
        $files = [
            ['name' => 'voice.webm', 'mime' => 'audio/webm', 'size' => 4, 'file' => 'ws:u1', 'kind' => 'voice', 'duration' => 7, 'transcript' => null],
            ['name' => 'song.mp3', 'mime' => 'audio/mpeg', 'size' => 3, 'file' => 'ws:f2', 'kind' => 'audio'],
        ];
        $this->messages->add(new AppMessage(0, 'ws:c1', 'c1', AppMessage::PERSON, 7, 'Вера', '', null, [], $files, new DateTimeImmutable('2026-12-11 10:00:00+00:00')));

        $this->messages->transcribed('ws:c1', 'c1', 'ws:u1', 'привет');
        $this->messages->transcribed('ws:c1', 'c9', 'ws:u1', 'нет такого сообщения');
        $this->messages->transcribed('ws:c1', 'c1', 'ws:u9', 'нет такого файла');

        $kept = $this->messages->page('ws:c1', null, 10)[0]->files;
        self::assertCount(2, $kept);
        self::assertSame(['voice', 7, 'привет'], [$kept[0]['kind'], $kept[0]['duration'] ?? null, $kept[0]['transcript'] ?? null]);
        self::assertSame(['song.mp3', 'audio'], [$kept[1]['name'], $kept[1]['kind']]);
        self::assertArrayNotHasKey('transcript', $kept[1]);
    }

    public function testPagesGoFromTheNewestByTheRowBefore(): void {
        for ($i = 1; $i <= 5; $i++) {
            $this->messages->add(self::message('ws:c1', 'm' . $i, 't' . $i));
        }

        $first = $this->messages->page('ws:c1', null, 2);
        self::assertSame(['t5', 't4'], array_map(static fn(AppMessage $m): string => $m->text, $first));
        $next = $this->messages->page('ws:c1', $first[1]->id, 10);
        self::assertSame(['t3', 't2', 't1'], array_map(static fn(AppMessage $m): string => $m->text, $next));
    }

    public function testEditDeleteAndForget(): void {
        $this->messages->add(self::message('ws:c1', 'm1', 'черновик'));
        $this->messages->add(self::message('ws:c1', 'm2', 'лишнее'));
        $this->messages->add(self::message('ws:c2', 'm1', 'чужое'));

        $this->messages->edit('ws:c1', 'm1', 'итог', [], new DateTimeImmutable('2026-12-10 11:00:00+00:00'));
        $this->messages->edit('ws:c1', 'm9', 'нет такого', [], new DateTimeImmutable());
        $this->messages->delete('ws:c1', 'm2');

        $page = $this->messages->page('ws:c1', null, 10);
        self::assertCount(1, $page);
        self::assertSame(['итог', []], [$page[0]->text, $page[0]->buttons]);
        self::assertNotNull($page[0]->editedAt);

        $this->messages->forget('ws:c1');
        self::assertSame([], $this->messages->page('ws:c1', null, 10));
        self::assertCount(1, $this->messages->page('ws:c2', null, 10));
    }

    public function testUnreadCountsMessagesAfterTheMarkButNotOnesOwn(): void {
        $at = static fn(string $time): DateTimeImmutable => new DateTimeImmutable('2026-12-11 ' . $time . '+00:00');
        $add = function (string $chat, string $id, string $author, ?int $member, string $time) use ($at): void {
            $this->messages->add(new AppMessage(0, $chat, $id, $author, $member, 'x', 't', null, [], [], $at($time)));
        };
        $add('ws:c1', 'a', AppMessage::BOT, null, '10:00:00');
        $add('ws:c1', 'b', AppMessage::PERSON, 7, '10:05:00');
        $add('ws:c1', 'c', AppMessage::PERSON, 8, '10:06:00');
        $add('ws:c1', 'd', AppMessage::BOT, null, '10:07:00');
        $add('ws:c2', 'a', AppMessage::BOT, null, '10:00:00');
        $add('ws:c2', 'b', AppMessage::BOT, null, '10:01:00');
        $add('ws:c2', 'c', AppMessage::BOT, null, '10:02:00');

        self::assertSame(
            ['ws:c1' => 2, 'ws:c2' => 2, 'ws:c3' => 0],
            $this->messages->unread(7, ['ws:c1' => $at('10:01:00'), 'ws:c2' => null, 'ws:c3' => null], 2),
        );
        self::assertSame(['ws:c1' => 2, 'ws:c2' => 3], $this->messages->unread(7, ['ws:c1' => $at('10:01:00'), 'ws:c2' => null], 99));
        self::assertSame([], $this->messages->unread(7, [], 99));
    }
}
