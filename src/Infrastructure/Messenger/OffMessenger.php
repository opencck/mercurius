<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Messenger;

use Mercurius\Messenger\Capabilities;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\MediaKind;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\ParseMode;
use Mercurius\Messenger\SendErrorKind;
use Mercurius\Messenger\SendResult;

/**
 * A messenger that is switched off (Telegram without a bot token): what is sent there fails as "forbidden", nothing
 * goes out and nothing throws. The routing channel keeps one default channel; with Telegram off it is this one, and
 * the agent reaches people in the desktop client.
 *
 * spec: brief/connections.md#вход-клиента-без-мессенджеров
 */
final class OffMessenger implements Messenger {
    public function __construct(private readonly string $name) {}

    public function name(): string {
        return $this->name;
    }

    private function off(): SendResult {
        return SendResult::failed(SendErrorKind::Forbidden, $this->name . ' is switched off on this instance');
    }

    public function send(OutgoingMessage $message): SendResult {
        return $this->off();
    }

    public function edit(string $chatId, string $messageId, string $text, ParseMode $parseMode = ParseMode::Plain, array $buttons = []): SendResult {
        return $this->off();
    }

    public function answerCallback(string $callbackId, ?string $text = null, bool $alert = false): void {}

    public function delete(string $chatId, string $messageId): bool {
        return false;
    }

    public function leave(string $chatId): bool {
        return false;
    }

    public function sendFile(string $chatId, string $fileName, string $content, ?string $caption = null, ?string $threadId = null, ParseMode $captionMode = ParseMode::Plain): SendResult {
        return $this->off();
    }

    public function sendMedia(string $chatId, MediaKind $kind, string $fileName, string $content, ?string $caption = null, ?string $threadId = null, ParseMode $captionMode = ParseMode::Plain): SendResult {
        return $this->off();
    }

    public function download(string $fileId, int $maxBytes): ?string {
        return null;
    }

    public function typing(string $chatId): void {}

    public function capabilities(): Capabilities {
        return new Capabilities(canEdit: false, maxMessageLength: 4096, supportsButtons: false, canDelete: false);
    }
}
