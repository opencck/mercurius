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
 * spec: brief/members.md#свои-роли — owners are the people whose role has the permission owner
 */
final class AgentOwnerDirectory {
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
        private readonly MemberRepository $members,
        /** the channel of the configured account: the home until another is set */
        private readonly string $messenger,
        /** the owner's account from the configuration: the first owner, and the address until the owner is known */
        private readonly string $initialId,
    ) {
        $this->home = $messenger;
    }

    /**
     * spec: brief/channels.md#домашний-мессенджер — the owners are written to in the home channel
     *
     * @param string|null $configured the configured account of the owner there; null — none
     * @param list<string> $connected the messengers that are on: an account in one that is off (Telegram without a
     *        token) is not where the owner is reached (spec: brief/connections.md#вход-клиента-без-мессенджеров)
     */
    public function useHome(string $home, ?string $configured, array $connected = []): void {
        $this->home = $home;
        $this->connected = $connected;
        $this->homeInitial = HomeMessenger::chatOf($home, $configured);
    }

    /**
     * spec: brief/connections.md#вход-клиента-без-мессенджеров — a client shows only what comes while it is open: a card for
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
     * spec: brief/channels.md#домашний-мессенджер — the main messenger of a person is the one they wrote from last
     */
    private function chatOfAgentOwner(Member $agentOwner): ?string {
        $mine = $this->members->messengerAccounts($agentOwner->id);
        $order = [...array_diff($this->members->lastSeen($agentOwner->id), ['a2a', 'mcp']), $this->home, $this->messenger];
        $reach = $this->reach;
        if ($reach !== null) {
            foreach ($order as $messenger) {
                if (isset($mine[$messenger]) && $this->on($messenger) && $reach($messenger, $agentOwner->id)) {
                    return HomeMessenger::chatOf($messenger, $mine[$messenger]);
                }
            }
        }
        foreach ($order as $messenger) {
            if (isset($mine[$messenger]) && $this->on($messenger)) {
                return HomeMessenger::chatOf($messenger, $mine[$messenger]);
            }
        }
        foreach ($mine as $messenger => $id) {
            if ($this->on($messenger) && ($chat = HomeMessenger::chatOf($messenger, $id)) !== null && !in_array($messenger, ['a2a', 'mcp'], true)) {
                return $chat;
            }
        }
        return null;
    }

    private function on(string $messenger): bool {
        return $this->connected === [] || in_array($messenger, $this->connected, true);
    }

    /** The configured address until an owner has one. */
    private function initial(): ?string {
        return $this->homeInitial ?? ($this->initialId === '' ? null : HomeMessenger::chatOf($this->messenger, $this->initialId));
    }

    /** spec: brief/members.md#свои-роли — read anew each time: a role may make or unmake an owner at any moment */
    public function member(): ?Member {
        return $this->members->agentOwner();
    }

    /** @return list<Member> the owners now, by id */
    public function agentOwners(): array {
        return $this->members->agentOwners();
    }

    /**
     * The private chats of the owners in the channel, by the owners' order; before any owner wrote — the account from
     * the configuration.
     *
     * @return list<string>
     */
    public function chatIds(): array {
        $chats = [];
        foreach ($this->agentOwners() as $agentOwner) {
            $chat = $this->chatOfAgentOwner($agentOwner);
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
     * spec: brief/members.md#связь-аккаунтов — an owner presses a button from any of their messengers
     */
    public function isAgentOwnerAccount(string $userId): bool {
        return $this->nameOf($userId) !== null || in_array($userId, $this->chatIds(), true);
    }

    /** A service built with a fixed account (tests, a single owner) or with the directory. */
    public static function isAgentOwner(self|string $agentOwner, string $userId): bool {
        return is_string($agentOwner) ? $userId === $agentOwner : $agentOwner->isAgentOwnerAccount($userId);
    }

    /** The first owner's account in the channel: their private chat. */
    public function chatId(): string {
        $agentOwner = $this->member();
        return ($agentOwner === null ? null : $this->chatOfAgentOwner($agentOwner)) ?? $this->initial() ?? '';
    }

    /**
     * Members who owned the agent before and do not now: their personal stays theirs.
     *
     * @return list<int>
     */
    public function formerAgentOwners(): array {
        return $this->former ??= array_keys($this->members->formerAgentOwners());
    }

    public function isFormerAgentOwner(?int $memberId): bool {
        return $memberId !== null && in_array($memberId, $this->formerAgentOwners(), true);
    }

    /** After ownership passed on: the next question reads the owner anew. */
    public function forget(): void {
        $this->former = null;
    }

    /**
     * Where a card or a notice for the owner goes: with the directory — every owner (the chat of the owners of
     * AgentOwnersBroadcast); a service built with a fixed chat (tests) — that chat.
     *
     * spec: brief/members.md#свои-роли — cards and notices go to every owner
     */
    public static function chat(self|string $agentOwner): string {
        return is_string($agentOwner) ? $agentOwner : AgentOwnersBroadcast::AGENT_OWNERS;
    }

    /** The first owner's own chat: for what belongs to one person (a conversation, an identity), not for a notice. */
    public static function first(self|string $agentOwner): string {
        return is_string($agentOwner) ? $agentOwner : $agentOwner->chatId();
    }

    /** How the owner of an account is called: their name, else their number; null — not an owner. */
    public function nameOf(string $userId): ?string {
        foreach ($this->agentOwners() as $agentOwner) {
            // an agent's account is a name it was given, not an id of a messenger: it must not stand for a person's id
            if ($userId === 'p' . $agentOwner->id || !$agentOwner->isAgent() && in_array($userId, $this->members->messengerAccounts($agentOwner->id), true)) {
                return $agentOwner->displayName ?? ('#' . $agentOwner->id);
            }
        }
        return null;
    }
}
