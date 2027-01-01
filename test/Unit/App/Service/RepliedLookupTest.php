<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use DateTimeImmutable;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\RepliedMessage;
use OpenCCK\App\Service\MessageMeta;
use OpenCCK\App\Service\RepliedLookup;
use OpenCCK\Domain\Messenger\AppMessage;
use OpenCCK\Test\Support\InMemoryAppMessageRepository;
use OpenCCK\Test\Support\InMemorySentTextRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The message a reply answers, when the messenger does not give its text: found among what the bot sent to that very
 * chat, or in the history of a chat of the client app.
 *
 * spec: brief/channels.md#ответ-на-сообщение-агента
 */
final class RepliedLookupTest extends TestCase {
    private const BOT = '999';

    private InMemorySentTextRepository $sent;
    private InMemoryAppMessageRepository $app;
    private RepliedLookup $lookup;

    protected function setUp(): void {
        $this->sent = new InMemorySentTextRepository();
        $this->app = new InMemoryAppMessageRepository();
        $this->lookup = new RepliedLookup($this->sent, $this->app, self::BOT, new NullLogger());
    }

    private static function message(string $messenger, string $chat, ?string $replyTo, ?RepliedMessage $replied = null, ?string $thread = null, bool $own = false): IncomingMessage {
        return new IncomingMessage($messenger, $chat, '7', null, 'Анна', 'ответь ему тоже', '55', $replyTo, true, new DateTimeImmutable(), bin2hex(random_bytes(4)), $thread, replied: $replied, threadIsConversation: $own);
    }

    public function testAReplyTelegramGaveWithoutTheTextGetsWhatTheBotSent(): void {
        $this->sent->put('telegram', '7', '50', "✉️ По просьбе Ивана:\n\nвстреча в пять");

        $filled = $this->lookup->fill(self::message('telegram', '7', '50', new RepliedMessage('50', self::BOT, 'Bot', null)));

        self::assertSame("оно отвечает на сообщение #50, которое написал ты (агент): «✉️ По просьбе Ивана:\n\nвстреча в пять»", MessageMeta::reply($filled, self::BOT));
    }

    public function testATextTheMessengerGaveIsLeftAsItIs(): void {
        $this->sent->put('telegram', '7', '50', 'другое');
        $given = self::message('telegram', '7', '50', new RepliedMessage('50', '5', 'Иван', 'как дела'));

        self::assertSame($given, $this->lookup->fill($given));
    }

    public function testAMessageOfAnotherChatIsNotFound(): void {
        $this->sent->put('telegram', '8', '50', 'чужой чат');

        $filled = $this->lookup->fill(self::message('telegram', '7', '50', new RepliedMessage('50', self::BOT, 'Bot', null)));

        self::assertNull($filled->replied?->text);
    }

    public function testAReplyInTheClientAppQuotesTheAgentAndAPerson(): void {
        $this->app->add(new AppMessage(0, 'ws:p7', 'm12', AppMessage::BOT, null, 'Mercurius', 'Иван просил передать: встреча в пять', null, [], [], new DateTimeImmutable()));
        $this->app->add(new AppMessage(0, 'ws:p7', 'c13', AppMessage::PERSON, 4, 'Иван', 'я опоздаю', null, [], [], new DateTimeImmutable()));

        $toAgent = $this->lookup->fill(self::message('ws', 'ws:p7', 'm12'));
        $toPerson = $this->lookup->fill(self::message('ws', 'ws:p7', 'c13'));

        self::assertSame('оно отвечает на сообщение #m12, которое написал ты (агент): «Иван просил передать: встреча в пять»', MessageMeta::reply($toAgent, self::BOT));
        self::assertSame('оно отвечает на сообщение #c13, которое написал Иван: «я опоздаю»', MessageMeta::reply($toPerson, self::BOT));
    }

    /** In Slack a reply is a message of a thread: its root is told once, not with every message of the thread. */
    public function testTheRootOfAThreadTheBotStartedIsToldOnce(): void {
        $this->sent->put('slack', 'slack:U7', '1700.1', 'Иван просил передать: встреча в пять');
        $first = $this->lookup->fill(self::message('slack', 'slack:U7', '1700.1', thread: '1700.1', own: true));
        $second = $this->lookup->fill(self::message('slack', 'slack:U7', '1700.1', thread: '1700.1', own: true));

        self::assertEquals(new RepliedMessage('1700.1', self::BOT, null, 'Иван просил передать: встреча в пять'), $first->replied);
        self::assertNull($second->replied);
    }

    public function testTheRootOfAForumTopicIsNotAReply(): void {
        $this->sent->put('telegram', '-100', '12', 'закреп темы');

        $filled = $this->lookup->fill(self::message('telegram', '-100', '12', thread: '12', own: true));

        self::assertNull($filled->replied);
    }

    public function testNoReplyNoLookup(): void {
        $plain = self::message('telegram', '7', null);

        self::assertSame($plain, $this->lookup->fill($plain));
    }
}
