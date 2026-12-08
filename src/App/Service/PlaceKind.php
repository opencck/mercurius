<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Closure;
use Mercurius\Messenger\ChatType;

/**
 * Whether a place is read by several people, asked of the channel of the chat: a job, a mailing or a post of the agent
 * goes to a place without an incoming message, and only the adapter of a messenger knows how its ids look.
 *
 * Static, like `t()`: the kind is asked from many places, some of them static (`ConversationContexts::isPrivate`).
 * Without a channel, or when the channel cannot tell, a place is private: a place is shared only by the channel's word.
 *
 * spec: brief/channels.md#место-и-вид-чата — the core does not infer the kind from the look of an id
 */
final class PlaceKind {
    /** @var (Closure(string): ?ChatType)|null */
    private static ?Closure $kindOf = null;

    /**
     * What tells kinds: `kindOf` of the routing channel of the instance (`ChatTypes`), a rule of ids in the tests.
     *
     * @param (Closure(string): ?ChatType)|null $kindOf
     */
    public static function use(?Closure $kindOf): void {
        self::$kindOf = $kindOf;
    }

    public static function kindOf(string $chatId): ChatType {
        return (self::$kindOf === null ? null : (self::$kindOf)($chatId)) ?? ChatType::Private;
    }

    /** @var (Closure(string): bool)|null */
    private static ?Closure $topics = null;

    /**
     * What tells whether the branches of a chat are places of their own (forum topics of Telegram) or answers inside it
     * (threads of Slack): the capabilities of the channel of the chat.
     *
     * @param (Closure(string): bool)|null $topics
     */
    public static function useTopics(?Closure $topics): void {
        self::$topics = $topics;
    }

    /**
     * The branch a place is bound by: a forum topic is a place of its own, a thread of a channel without topics is the
     * channel itself. Without a word of the channel every branch is a place, as before.
     *
     * spec: brief/channels.md#slack-каналы-и-треды — a project is bound to a channel of Slack as a whole
     */
    public static function placeThread(string $chatId, string $threadId): string {
        return $threadId === '' || self::$topics === null || (self::$topics)($chatId) ? $threadId : '';
    }

    /**
     * A group, a channel, or a branch of a chat (a forum topic, a thread): others read it. A thread of a chat the channel
     * calls private stays private (the threads of a private chat of Slack); a branch of a chat the channel cannot tell
     * about is shared, to be safe.
     *
     * spec: brief/channels.md#slack-личка-и-вкладка-агента
     */
    public static function shared(string $chatId, string $threadId = ''): bool {
        $said = self::$kindOf === null ? null : (self::$kindOf)($chatId);
        if ($threadId !== '') {
            return $said !== ChatType::Private;
        }
        return ($said ?? ChatType::Private) !== ChatType::Private;
    }
}
