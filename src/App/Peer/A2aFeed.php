<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer;

/**
 * Where the private conversation of an agent of the network lies in the feed of places: one chat per agent, a thread
 * per conversation (contextId) of its tasks.
 *
 * spec: brief/network.md#личка-агента-как-место
 */
final class A2aFeed {
    public const MESSENGER = 'a2a';

    public static function chatOf(int $agentId): string {
        return 'a2a-' . $agentId;
    }
}
