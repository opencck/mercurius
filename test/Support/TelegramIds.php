<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Closure;
use Mercurius\Messenger\ChatKind;

/** The kinds of chats in the tests: they use the ids of Telegram, where a negative one is a group. */
final class TelegramIds {
    /** @return Closure(string): ChatKind */
    public static function kinds(): Closure {
        return static fn(string $chatId): ChatKind => str_starts_with($chatId, '-') ? ChatKind::Group : ChatKind::Private;
    }
}
