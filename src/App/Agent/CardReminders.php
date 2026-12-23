<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use Closure;
use OpenCCK\App\Service\AgentOwnersBroadcast;
use OpenCCK\App\Service\HomeMessenger;
use OpenCCK\Domain\Agent\Approval;
use OpenCCK\Domain\Repository\AgentOwnerCardRepository;

/**
 * Where a card nobody answered in the client app is repeated: the private chats, in a messenger, of the very people
 * whose card is in the app. A card that already is in a messenger is not repeated.
 *
 * spec: brief/agent-loop.md#напоминание-о-карточке
 * В референсах нет: у hermes карточка живёт в одном месте, а напоминание — уведомление рабочего стола
 * (references/hermes-agent/apps/desktop/src/store/native-notifications.ts@e96221fa:L24-L48).
 */
final class CardReminders {
    /** what is not a place a person reads: the client app itself, the agent network, MCP */
    private const NOT_READ = ['ws', 'a2a', 'mcp'];

    /**
     * @param Closure(int): array<string, string> $accounts the accounts of a member, messenger => id
     * @param Closure(string): ?int $memberOf the member of an account of the client app
     * @param list<string> $connected the messengers that are on
     */
    public function __construct(
        private readonly Closure $accounts,
        private readonly Closure $memberOf,
        private readonly AgentOwnerCardRepository $copies,
        private readonly string $home,
        private readonly array $connected,
    ) {}

    /** @return list<string> the chats to write the reminder to */
    public function chats(Approval $approval): array {
        if ($approval->cardChatId === null || $approval->cardMessageId === null) {
            return [];
        }
        $chats = [];
        foreach ($this->people($approval, $approval->cardChatId, $approval->cardMessageId) as $member) {
            $chat = $this->outside($member);
            if ($chat !== null && !in_array($chat, $chats, true)) {
                $chats[] = $chat;
            }
        }
        return $chats;
    }

    /** @return list<int> who decides about the card and has it in the app only */
    private function people(Approval $approval, string $chat, string $message): array {
        if ($chat !== AgentOwnersBroadcast::AGENT_OWNERS) {
            // a card stays in a chat of the app only when the person of the run decides it
            return self::inTheApp($chat) ? [$approval->memberId] : [];
        }
        $people = [];
        foreach (ctype_digit($message) ? $this->copies->copies((int) $message) : [] as [$copy]) {
            $member = self::inTheApp($copy) ? ($this->memberOf)(substr($copy, strlen('ws:'))) : null;
            if ($member !== null) {
                $people[] = $member;
            }
        }
        return $people;
    }

    private static function inTheApp(string $chat): bool {
        return HomeMessenger::messengerOfChat($chat) === 'ws';
    }

    /** The private chat of a person in a messenger that is on: at home first. */
    private function outside(int $member): ?string {
        $accounts = ($this->accounts)($member);
        foreach (array_unique([$this->home, ...$this->connected]) as $messenger) {
            if (isset($accounts[$messenger]) && in_array($messenger, $this->connected, true) && !in_array($messenger, self::NOT_READ, true)) {
                return HomeMessenger::chatOf($messenger, $accounts[$messenger]);
            }
        }
        return null;
    }
}
