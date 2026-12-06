<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\MemberRepository;

/**
 * Who the owners are now and where to reach them. The account from the configuration is only the first one: any person
 * whose role has the permission owner is an owner, so cards, notices and the check of who pressed a button ask here at
 * that moment.
 *
 * spec: brief/participants.md#свои-роли — owners are the people whose role has the permission owner
 */
final class OwnerDirectory {
    /** @var list<int>|null */
    private ?array $former = null;
    /** the home channel: where the owners are written to */
    private string $home;
    /** the configured account of the owner in the home channel, as a chat */
    private ?string $homeInitial = null;
    /** @var list<string> the messengers that are on; empty — not known, every channel counts */
    private array $connected = [];
    /** @var (\Closure(string, int): bool)|null whether an owner is reachable in a channel right now; null — always */
    private ?\Closure $reach = null;

    public function __construct(
        private readonly MemberRepository $principals,
        /** the channel of the configured account: the home until another is set */
        private readonly string $channel,
        /** the owner's account from the configuration: the first owner, and the address until the owner is known */
        private readonly string $initialId,
    ) {
        $this->home = $channel;
    }

    /**
     * spec: brief/channels.md#домашний-канал — the owners are written to in the home channel
     *
     * @param string|null $configured the configured account of the owner there; null — none
     * @param list<string> $connected the messengers that are on: an account in one that is off (Telegram without a
     *        token) is not where the owner is reached (spec: brief/connections.md#вход-клиента-без-мессенджеров)
     */
    public function useHome(string $home, ?string $configured, array $connected = []): void {
        $this->home = $home;
        $this->connected = $connected;
        $this->homeInitial = HomeChannel::chatOf($home, $configured);
    }

    /**
     * spec: brief/connections.md#клиент-для-рабочего-стола — a client shows only what comes while it is open: a card for
     *       an owner whose client is closed goes to the messenger they have, not into a chat nobody reads
     *
     * @param \Closure(string, int): bool $reach whether the owner is reachable in that channel right now
     */
    public function useReach(\Closure $reach): void {
        $this->reach = $reach;
    }

    /**
     * The private chat of an owner: in the messenger they wrote from last, else at home, else in the messenger of the
     * configured account, else any they have. A messenger they are not reachable in right now (a closed client) is
     * passed over while another is there.
     *
     * spec: brief/channels.md#домашний-канал — the main messenger of a person is the one they wrote from last
     */
    private function chatOfOwner(Member $owner): ?string {
        $mine = $this->principals->identities($owner->id);
        $order = [...array_diff($this->principals->lastSeen($owner->id), ['a2a', 'mcp']), $this->home, $this->channel];
        $reach = $this->reach;
        if ($reach !== null) {
            foreach ($order as $channel) {
                if (isset($mine[$channel]) && $this->on($channel) && $reach($channel, $owner->id)) {
                    return HomeChannel::chatOf($channel, $mine[$channel]);
                }
            }
        }
        foreach ($order as $channel) {
            if (isset($mine[$channel]) && $this->on($channel)) {
                return HomeChannel::chatOf($channel, $mine[$channel]);
            }
        }
        foreach ($mine as $channel => $id) {
            if ($this->on($channel) && ($chat = HomeChannel::chatOf($channel, $id)) !== null && !in_array($channel, ['a2a', 'mcp'], true)) {
                return $chat;
            }
        }
        return null;
    }

    private function on(string $channel): bool {
        return $this->connected === [] || in_array($channel, $this->connected, true);
    }

    /** The configured address until an owner has one. */
    private function initial(): ?string {
        return $this->homeInitial ?? ($this->initialId === '' ? null : HomeChannel::chatOf($this->channel, $this->initialId));
    }

    /** spec: brief/participants.md#свои-роли — read anew each time: a role may make or unmake an owner at any moment */
    public function principal(): ?Member {
        return $this->principals->owner();
    }

    /** @return list<Member> the owners now, by id */
    public function owners(): array {
        return $this->principals->owners();
    }

    /**
     * The private chats of the owners in the channel, by the owners' order; before any owner wrote — the account from
     * the configuration.
     *
     * @return list<string>
     */
    public function chatIds(): array {
        $chats = [];
        foreach ($this->owners() as $owner) {
            $chat = $this->chatOfOwner($owner);
            if ($chat !== null && !in_array($chat, $chats, true)) {
                $chats[] = $chat;
            }
        }
        $initial = $this->initial();
        return $chats === [] && $initial !== null ? [$initial] : $chats;
    }

    /**
     * Whether an account is an owner's: any account linked with an owner, or `p<id>` of the WebSocket API.
     *
     * spec: brief/participants.md#связь-учётных-записей — an owner presses a button from any of their messengers
     */
    public function isOwnerAccount(string $userId): bool {
        return $this->nameOf($userId) !== null || in_array($userId, $this->chatIds(), true);
    }

    /** A service built with a fixed account (tests, a single owner) or with the directory. */
    public static function isOwner(self|string $owner, string $userId): bool {
        return is_string($owner) ? $userId === $owner : $owner->isOwnerAccount($userId);
    }

    /** The first owner's account in the channel: their private chat. */
    public function chatId(): string {
        $owner = $this->principal();
        return ($owner === null ? null : $this->chatOfOwner($owner)) ?? $this->initial() ?? '';
    }

    /**
     * Participants who owned the agent before and do not now: their personal stays theirs.
     *
     * @return list<int>
     */
    public function formerOwners(): array {
        return $this->former ??= array_keys($this->principals->formerOwners());
    }

    public function isFormerOwner(?int $principalId): bool {
        return $principalId !== null && in_array($principalId, $this->formerOwners(), true);
    }

    /** After ownership passed on: the next question reads the owner anew. */
    public function forget(): void {
        $this->former = null;
    }

    /**
     * Where a card or a notice for the owner goes: with the directory — every owner (the chat of the owners of
     * OwnersChannel); a service built with a fixed chat (tests) — that chat.
     *
     * spec: brief/participants.md#свои-роли — cards and notices go to every owner
     */
    public static function chat(self|string $owner): string {
        return is_string($owner) ? $owner : OwnersChannel::OWNERS;
    }

    /** The first owner's own chat: for what belongs to one person (a conversation, an identity), not for a notice. */
    public static function first(self|string $owner): string {
        return is_string($owner) ? $owner : $owner->chatId();
    }

    /** How the owner of an account is called: their name, else their number; null — not an owner. */
    public function nameOf(string $userId): ?string {
        foreach ($this->owners() as $owner) {
            if ($userId === 'p' . $owner->id || in_array($userId, $this->principals->identities($owner->id), true)) {
                return $owner->displayName ?? ('#' . $owner->id);
            }
        }
        return null;
    }
}
