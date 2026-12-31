<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer;

use Mercurius\Peer\A2aLinks;
use Mercurius\Peer\Mcp\EventBuffer;

/**
 * Who else hears the notifications of an agent key besides its live connections: the sessions of the entrance /mcp,
 * each with its buffer of events that the client reads with the tool events.
 *
 * spec: brief/network.md#как-устроен-вход-mcp
 * ref: mcp/a2a/src/Connection.php@4745e72:L30-L31 — the same notifications the bridge keeps for its client
 */
final class KeyListeners {
    /** the notifications a client of MCP reads with the tool events */
    public const KEPT = ['ProjectEvent', 'PlaceEvent', 'TaskStatusUpdate', 'ModelsChanged', PeerWatch::METHOD];

    /** @var array<string, array{fingerprint: string, buffer: EventBuffer}> */
    private array $listeners = [];

    /** A buffer that hears the notifications of the key; the number to forget it by. */
    public function listen(string $fingerprint, EventBuffer $buffer): string {
        $id = bin2hex(random_bytes(8));
        $this->listeners[$id] = ['fingerprint' => $fingerprint, 'buffer' => $buffer];
        return $id;
    }

    public function forget(string $id): void {
        unset($this->listeners[$id]);
    }

    /**
     * A notification of the key into each buffer that listens to it.
     *
     * @param array<array-key, mixed> $params
     * @return bool whether anybody heard it
     */
    public function notify(string $fingerprint, string $method, array $params): bool {
        $heard = false;
        foreach ($this->listeners as $listener) {
            if ($listener['fingerprint'] === $fingerprint) {
                $heard = true;
                if (in_array($method, self::KEPT, true)) {
                    $listener['buffer']->push($method, $params);
                }
            }
        }
        return $heard;
    }

    /**
     * A notification of the key to its live connection and to its sessions of /mcp.
     *
     * @param array<string, mixed> $params
     * @return bool whether it went anywhere
     */
    public function deliver(A2aLinks $links, string $fingerprint, string $method, array $params): bool {
        $socket = $links->to($fingerprint);
        $socket?->notify($method, $params);
        return $this->notify($fingerprint, $method, $params) || $socket !== null;
    }
}
