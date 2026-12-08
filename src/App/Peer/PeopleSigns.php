<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer;

use Closure;

/**
 * How agents of the network tell people apart in the feed of places and in events: a steady sign of a person's number
 * in the messenger (the number itself is not given), agent-<number> for an agent of the network, and a mark of an owner.
 *
 * spec: brief/network.md#кто-пишет-в-ленте
 */
final class PeopleSigns {
    /**
     * @param string $key steady across starts, so a person keeps one sign
     * @param (Closure(string, string): bool)|null $isAgentOwner whether the user of the channel is an owner of this Mercurius
     */
    public function __construct(
        private readonly string $key,
        private readonly ?Closure $isAgentOwner = null,
    ) {}

    /** The sign of a user of a channel: u-<8 hex>; an agent of the network (agent-<n>) keeps its own. */
    public function of(string $messenger, string $userId): string {
        return str_starts_with($userId, 'agent-') ? $userId : 'u-' . substr(hash_hmac('sha256', 'who:' . $messenger . "\0" . $userId, $this->key), 0, 8);
    }

    public function agentOwner(string $messenger, string $userId): bool {
        return !str_starts_with($userId, 'agent-') && $this->isAgentOwner !== null && ($this->isAgentOwner)($messenger, $userId);
    }
}
