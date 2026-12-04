<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Closure;
use Mercurius\Messenger\ChatKind;

/**
 * Whether a place is read by several people, asked of the channel of the chat: a job, a mailing or a post of the agent
 * goes to a place without an incoming message, and only the adapter of a messenger knows how its ids look.
 *
 * Static, like `t()`: the kind is asked from many places, some of them static (`ConversationPlaces::isPrivate`).
 * Without a channel, or when the channel cannot tell, a place is private: a place is shared only by the channel's word.
 *
 * spec: brief/channels.md#место-и-вид-чата — the core does not infer the kind from the look of an id
 */
final class PlaceKind {
    /** @var (Closure(string): ?ChatKind)|null */
    private static ?Closure $kindOf = null;

    /**
     * What tells kinds: `kindOf` of the routing channel of the instance (`ChatKinds`), a rule of ids in the tests.
     *
     * @param (Closure(string): ?ChatKind)|null $kindOf
     */
    public static function use(?Closure $kindOf): void {
        self::$kindOf = $kindOf;
    }

    public static function kindOf(string $chatId): ChatKind {
        return (self::$kindOf === null ? null : (self::$kindOf)($chatId)) ?? ChatKind::Private;
    }

    /** A group, a channel, or a branch of a chat (a forum topic, a thread): others read it. */
    public static function shared(string $chatId, string $threadId = ''): bool {
        return $threadId !== '' || self::kindOf($chatId) !== ChatKind::Private;
    }
}
