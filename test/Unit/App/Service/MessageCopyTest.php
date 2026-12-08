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
            moved: new ChatMove('-1', '-100'), contentSummary: 'photo', threadStarterId: '555',
        );

        $copy = MessageCopy::withText($message, 'стало');

        self::assertSame('стало', $copy->text);
        $expected = get_object_vars($message);
        $actual = get_object_vars($copy);
        unset($expected['text'], $actual['text']);
        self::assertEquals($expected, $actual);
    }

    public function testCopyMayBeMadeShared(): void {
        $message = new IncomingMessage('telegram', '7', '7', null, 'User', 'было', '55', null, true, new DateTimeImmutable(), '1');

        $copy = MessageCopy::withText($message, 'стало', false);

        self::assertFalse($copy->isPrivateChat);
        self::assertSame(ChatType::Private, $copy->chatKind, 'the kind told by the channel stays');
    }
}
