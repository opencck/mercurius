<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\RepliedMessage;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\Domain\Messenger\AppMessage;
use OpenCCK\Domain\Repository\AppMessageRepository;
use OpenCCK\Domain\Repository\SentTextRepository;
use Psr\Log\LoggerInterface;

/**
 * The message an incoming one answers, when the channel names it without its text: a chat of the client app keeps its
 * history, and what the bot sent elsewhere is kept by its message. Looked for in the chat the answer came from only —
 * a number of another chat finds nothing. The text found is what was shown in that chat already; the header quotes it
 * as it quotes a reply the messenger gave.
 *
 * spec: brief/channels.md#ответ-на-сообщение-агента
 * ref: references/hermes-agent/plugins/platforms/telegram/adapter.py@e96221fa:L6362-L6393 (_reply_context) — the text
 *      the messenger gave first, then the index of what was sent, then a line in the log; our index is a table, so it
 *      outlives a restart, and the app is read from its own history
 */
final class RepliedLookup {
    /** threads whose root was told already, the oldest forgotten first */
    private const TOLD_MAX = 2000;

    /** @var array<string, true> */
    private array $told = [];

    public function __construct(
        private readonly SentTextRepository $sent,
        private readonly AppMessageRepository $app,
        /** the id the headers know the agent by */
        private readonly string $botId,
        private readonly LoggerInterface $logger,
    ) {}

    public function fill(IncomingMessage $message): IncomingMessage {
        $id = $message->replied === null ? $message->replyToMessageId : $message->replied->messageId;
        if ($id === null || $message->replied?->text !== null) {
            return $message;
        }
        // a message of a thread names its root: a forum topic is not a message answered, and the root of a thread the
        // bot started is told with the first message of the thread, not with each
        $root = $message->replied === null && $message->threadId === $id;
        if ($root && $message->messenger === 'telegram') {
            return $message;
        }
        $key = $message->messenger . "\0" . $message->chatId . "\0" . $id;
        if ($root && isset($this->told[$key])) {
            return $message;
        }
        try {
            $found = $message->messenger === WebsocketMessenger::NAME ? $this->ofApp($message->chatId, $id) : $this->ofBot($message, $id);
        } catch (\Throwable $e) {
            $this->logger->warning('The message a reply answers was not looked up', ['error' => $e::class]);
            return $message;
        }
        if ($found === null) {
            if (!$root) {
                $this->logger->notice('The text of the message a reply answers is not known', ['messenger' => $message->messenger]);
            }
            return $message;
        }
        if ($root) {
            if (count($this->told) >= self::TOLD_MAX) {
                array_shift($this->told);
            }
            $this->told[$key] = true;
        }
        return MessageCopy::withText($message, $message->text, replied: $found);
    }

    /** The text of a message of the agent by its number; null — not kept any more. */
    public function textOf(string $messenger, string $chatId, string $messageId): ?string {
        try {
            $text = $messenger === WebsocketMessenger::NAME ? $this->app->message($chatId, $messageId)?->text : $this->sent->find($messenger, $chatId, $messageId);
        } catch (\Throwable $e) {
            $this->logger->warning('A passed message was not looked up', ['error' => $e::class]);
            return null;
        }
        return $text === null || trim($text) === '' ? null : $text;
    }

    private function ofApp(string $chatId, string $id): ?RepliedMessage {
        $kept = $this->app->message($chatId, $id);
        if ($kept === null || trim($kept->text) === '') {
            return null;
        }
        return $kept->author === AppMessage::BOT
            ? new RepliedMessage($id, $this->botId, $kept->name, $kept->text)
            : new RepliedMessage($id, $kept->memberId === null ? null : 'p' . $kept->memberId, $kept->name, $kept->text);
    }

    private function ofBot(IncomingMessage $message, string $id): ?RepliedMessage {
        // what someone else wrote is not in the index: only a message of the bot is looked for
        if ($message->replied !== null && $message->replied->authorId !== null && $message->replied->authorId !== $this->botId) {
            return null;
        }
        $text = $this->sent->find($message->messenger, $message->chatId, $id);
        return $text === null ? null : new RepliedMessage($id, $this->botId, $message->replied?->authorName, $text);
    }
}
