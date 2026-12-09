<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use Mercurius\Messenger\CallbackHandler;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\IncomingCallback;
use OpenCCK\App\Service\AgentOwnerDirectory;

use function Mercurius\I18n\t;

/**
 * Routes button presses by the prefix of their data ("ap:…" approvals, "pv:…" visitors, "pg:…" grants). Only the
 * owner may press: anyone else gets a notice and the card keeps waiting. Every press is answered.
 *
 * spec: brief/agent-loop.md#приостановленный-вызов-и-исход — only the owner presses; the press is always answered
 * ref: references/hermes-agent/plugins/platforms/telegram/adapter.py@e96221fa:L4302-L4336 (_handle_callback_query) —
 *      routing by callback data prefix, answering even unknown presses so the client stops spinning
 */
final class CallbackRouter implements CallbackHandler {
    /**
     * @param array<string, CallbackHandler> $handlers prefix => handler
     * @param list<string> $otherAgentOwnerIds the owner's ids in other channels (`p<id>` of the WebSocket API)
     */
    public function __construct(
        private readonly Messenger $messenger,
        /** the owner: their account, asked at each press — ownership may pass on */
        private readonly AgentOwnerDirectory|string $agentOwnerUserId,
        private readonly array $handlers,
        private readonly array $otherAgentOwnerIds = [],
        /** @var list<string> prefixes whose handlers take presses of members too and check the right themselves */
        private readonly array $openPrefixes = [],
    ) {}

    private function byAgentOwner(string $userId): bool {
        // spec: brief/participants.md#свои-роли — any owner presses, in Telegram or in the WebSocket API
        return AgentOwnerDirectory::isAgentOwner($this->agentOwnerUserId, $userId) || (is_string($this->agentOwnerUserId) && in_array($userId, $this->otherAgentOwnerIds, true));
    }

    public function handleCallback(IncomingCallback $callback): void {
        $open = in_array(explode(':', $callback->data, 2)[0], $this->openPrefixes, true);
        $prefix = explode(':', $callback->data, 2)[0];
        $handler = $this->handlers[$prefix] ?? null;
        if (!$open && !$this->byAgentOwner($callback->userId) && !($handler instanceof TakesOwnPresses && $handler->ownPress($callback))) {
            $this->messenger->answerCallback($callback->callbackId, t('agent.callback_router.eto_mozhet_tolko_vladelets'), true);
            return;
        }
        if ($handler === null) {
            $this->messenger->answerCallback($callback->callbackId);
            return;
        }
        // spec: brief/participants.md#свои-роли — every copy of an owner's card shows who decided
        $name = $this->agentOwnerUserId instanceof AgentOwnerDirectory ? $this->agentOwnerUserId->nameOf($callback->userId) : null;
        if ($this->messenger instanceof \OpenCCK\App\Service\AgentOwnersBroadcast && $name !== null) {
            $this->messenger->pressedBy($name, static fn() => $handler->handleCallback($callback));
            return;
        }
        $handler->handleCallback($callback);
    }
}
