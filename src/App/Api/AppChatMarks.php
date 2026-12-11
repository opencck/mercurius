<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\AppChatMarkRepository;
use OpenCCK\Domain\Repository\AppMessageRepository;
use OpenCCK\Domain\Repository\PlaceFeedRepository;

/**
 * The marks of a member on chats of the client app — read up to a time, pinned — and what the list of chats shows of
 * them: `pinned`, `unread` (0…UNREAD_MAX, the last meaning "that many or more") and, for a place, the time of the
 * newest entry of its feed. The counts of the whole list take one query of the history and one of the feed, never one
 * a chat. A chat the list finds without a mark gets one, read up to now. Whether the member sees a chat is
 * AppProtocol's check before a mark is set.
 *
 * spec: brief/client-app.md#отметки-чатов
 * ref: references/hermes-agent/tui_gateway/contracts/canonical_sessions.py@e96221f:L208-L219 (CanonicalSessionListRow)
 *      — a row of the list of sessions carries `pinned` and the time of its last activity; here also the unread count,
 *      which a gateway of one person has no need of
 */
final class AppChatMarks {
    public const UNREAD_MAX = 99;

    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $clock;

    /** @param (Closure(): DateTimeImmutable)|null $clock */
    public function __construct(
        private readonly AppChatMarkRepository $marks,
        private readonly AppMessageRepository $messages,
        private readonly PlaceFeedRepository $feed,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable();
    }

    /**
     * The items of the list of chats with the marks of the member: `pinned` and `unread` on each, `lastMessageAt` of a
     * place from its feed.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public function decorate(Member $m, array $items): array {
        $marks = $this->marks->of($m->id);
        $now = ($this->clock)();
        $chats = [];
        $places = [];
        $unmarked = [];
        foreach ($items as $item) {
            $id = $item['id'] ?? null;
            if (!is_string($id)) {
                continue;
            }
            // a chat without a mark is read up to the first time the list shows it: a new server, a new chat or a mark
            // gone past the bound does not light up with a hundred old messages
            if (!isset($marks[$id])) {
                $unmarked[$id] = true;
            }
            $since = isset($marks[$id]) ? $marks[$id]['readAt'] : $now;
            $place = AppPlaces::parse($id);
            if ($place !== null) {
                $places[$id] = ['messenger' => $place->messenger, 'chatId' => $place->chatId, 'threadId' => AppPlaces::feedThread($place), 'since' => $since];
            } elseif (isset($marks[$id])) {
                $chats[$id] = $since;
            }
        }
        if ($unmarked !== []) {
            $this->marks->seed($m->id, array_map('strval', array_keys($unmarked)), $now);
        }
        $unread = $chats === [] ? [] : $this->messages->unread($m->id, $chats, self::UNREAD_MAX);
        $activity = $places === [] ? [] : $this->feed->activity($places, self::UNREAD_MAX);
        $out = [];
        foreach ($items as $item) {
            /** @var mixed $given */
            $given = $item['id'] ?? null;
            $id = is_string($given) ? $given : '';
            $item['pinned'] = $marks[$id]['pinned'] ?? false;
            if (isset($places[$id])) {
                $item['unread'] = isset($unmarked[$id]) ? 0 : ($activity[$id]['unread'] ?? 0);
                $item['lastMessageAt'] = ($activity[$id]['last'] ?? null)?->format(DateTimeInterface::ATOM);
            } else {
                $item['unread'] = $unread[$id] ?? 0;
            }
            $out[] = $item;
        }
        return $out;
    }

    /** The member read the chat up to now. */
    public function read(Member $m, string $chat): void {
        $this->marks->read($m->id, $chat, ($this->clock)());
    }

    /** False — the member has AppChatMarkRepository::PINNED_MAX pinned chats already. */
    public function pin(Member $m, string $chat, bool $pinned): bool {
        return $this->marks->pin($m->id, $chat, $pinned);
    }

    /** The chat is deleted: everyone's marks on it go. */
    public function deleted(string $chat): void {
        $this->marks->forgetChat($chat);
    }

    /** The member left a shared chat: their mark on it goes. */
    public function left(Member $m, string $chat): void {
        $this->marks->forget($m->id, $chat);
    }
}
