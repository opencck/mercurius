<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use DateTimeImmutable;
use Mercurius\Messenger\ChatType;
use Mercurius\Messenger\ChatMove;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\RepliedMessage;
use OpenCCK\App\Service\MessageCopy;
use PHPUnit\Framework\TestCase;

/**
 * A copy of a message with another text keeps everything the channel told about it.
 *
 * spec: brief/channels.md#входящее-сообщение-без-сырых-полей
 */
final class MessageCopyTest extends TestCase {
    public function testCopyKeepsEveryNormalizedField(): void {
        $message = new IncomingMessage(
            'telegram', '-100', '7', 'u7', 'User', 'было', '55', '50', false, new DateTimeImmutable('@1000'), '1', '12', true,
            ['k' => 'v'], fromBot: true, chatKind: ChatType::Messenger, chatTitle: 'Дом', isForum: true, threadIsConversation: true,
            topicName: 'Тема', topicOpened: 'Новая', forwarded: true, quote: 'кусок', replied: new RepliedMessage('50', '9', 'Анна', 'текст'),
            moved: new ChatMove('-1', '-100'), contentSummary: 'photo', threadStarterId: '555', moreFiles: true,
        );

        $copy = MessageCopy::withText($message, 'стало');

        self::assertSame('стало', $copy->text);
        $expected = get_object_vars($message);
        $actual = get_object_vars($copy);
        unset($expected['text'], $actual['text']);
        self::assertEquals($expected, $actual);
    }

    /** spec: brief/client-app.md#живой-разговор — another voice reaches the agent as someone else's text */
    public function testCopyMayBeMarkedAsSomeoneElsesText(): void {
        $message = new IncomingMessage('ws', 'ws:p1', 'p1', null, 'User', 'было', '55', null, true, new DateTimeImmutable(), '1');

        self::assertTrue(MessageCopy::withText($message, 'в рамке', forwarded: true)->forwarded);
        self::assertFalse(MessageCopy::withText($message, 'стало')->forwarded, 'the same as the message by default');
    }

    public function testCopyMayBeMadeShared(): void {
        $message = new IncomingMessage('telegram', '7', '7', null, 'User', 'было', '55', null, true, new DateTimeImmutable(), '1');

        $copy = MessageCopy::withText($message, 'стало', false);

        self::assertFalse($copy->isPrivateChat);
        self::assertSame(ChatType::Private, $copy->chatKind, 'the kind told by the channel stays');
    }
}
