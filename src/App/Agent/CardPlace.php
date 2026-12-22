<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use Closure;
use OpenCCK\App\Service\AgentOwnersBroadcast;

use function Mercurius\I18n\t;

/**
 * Where a confirmation card goes when the one who decides sits in the chat of the run, and how that place is told.
 * A card stays next to the turn only in a chat of the client app that its person reads alone and has open now;
 * anywhere else it goes where cards went before.
 *
 * spec: brief/agent-loop.md#место-карточки
 * В референсах нет: у hermes одна беседа — одно место, карточка идёт туда же, откуда пришла просьба
 * (references/hermes-agent/gateway/platforms/base.py@e96221fa:L2744-L2763, send_exec_approval).
 */
final class CardPlace {
    /**
     * @param Closure(string, string, int): bool $alone whether the member reads that chat of that messenger alone
     * @param Closure(int): bool $online whether a client of the member is connected now
     * @param Closure(string): string $messengerOf the messenger of a chat id
     */
    public function __construct(
        private readonly Closure $alone,
        private readonly Closure $online,
        private readonly Closure $messengerOf,
        /** the messenger of the client app */
        private readonly string $app = 'ws',
    ) {}

    /** The chat of the run, when a card for this member may be shown there; null — the card goes elsewhere. */
    public function here(string $messenger, string $chatId, string $threadId, int $memberId): ?string {
        if ($messenger !== $this->app || $threadId !== '' || !($this->alone)($messenger, $chatId, $memberId) || !($this->online)($memberId)) {
            return null;
        }
        return $chatId;
    }

    /** Whether the member reads that chat alone: a press of a card there is theirs to make. */
    public function alone(string $messenger, string $chatId, int $memberId): bool {
        return ($this->alone)($messenger, $chatId, $memberId);
    }

    /** The place of a card in words, for the person who waits and for the model. */
    public function words(string $cardChat, string $runChat): string {
        if ($cardChat === $runChat) {
            return t('agent.card_place.here');
        }
        if ($cardChat === AgentOwnersBroadcast::AGENT_OWNERS) {
            return t('agent.card_place.owners');
        }
        $messenger = ($this->messengerOf)($cardChat);
        return $messenger === $this->app ? t('agent.card_place.app') : sprintf(t('agent.card_place.private'), ucfirst($messenger));
    }
}
