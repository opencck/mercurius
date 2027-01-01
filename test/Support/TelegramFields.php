<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Mercurius\Messenger\Telegram\UpdateParser;

/**
 * The normalized fields of an incoming message, as the Telegram adapter makes them from a piece of a Telegram
 * message: the tests describe a reply, a topic or a forward the way Telegram sends it, and the application gets
 * what the adapter gives.
 */
final class TelegramFields {
    /**
     * @param array<array-key, mixed> $raw a part of a Telegram `Message` (reply_to_message, quote, chat, forward_…)
     * @return array{chatTitle: ?string, isForum: bool, threadIsConversation: bool, topicName: ?string, topicOpened: ?string, forwarded: bool, quote: ?string, replied: ?\Mercurius\Messenger\RepliedMessage, moved: ?\Mercurius\Messenger\ChatMove, contentSummary: ?string, threadStarterId: ?string, forwardedFrom: ?string, raw: array<array-key, mixed>}
     */
    public static function of(array $raw, string $chatId = '-100'): array {
        $message = (new UpdateParser())->parse(['update_id' => 1, 'message' => $raw + [
            'message_id' => 1,
            'date' => 0,
            'chat' => ['id' => (int) $chatId, 'type' => str_starts_with($chatId, '-') ? 'supergroup' : 'private'],
            'from' => ['id' => 1, 'is_bot' => false, 'first_name' => 'User'],
        ]]);
        if ($message === null) {
            throw new \LogicException('not a message Telegram would send');
        }
        return [
            'chatTitle' => $message->chatTitle,
            'isForum' => $message->isForum,
            'threadIsConversation' => $message->threadIsConversation,
            'topicName' => $message->topicName,
            'topicOpened' => $message->topicOpened,
            'forwarded' => $message->forwarded,
            'quote' => $message->quote,
            'replied' => $message->replied,
            'moved' => $message->moved,
            'contentSummary' => $message->contentSummary,
            'threadStarterId' => $message->threadStarterId,
            'forwardedFrom' => $message->forwardedFrom,
            'raw' => $raw,
        ];
    }
}
