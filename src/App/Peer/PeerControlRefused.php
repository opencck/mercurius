<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer;

use RuntimeException;

/** A call of a method of the app by a peer that is refused: the code of the JSON-RPC answer and why. */
final class PeerControlRefused extends RuntimeException {
    public function __construct(public readonly int $rpcCode, string $why) {
        parent::__construct($why);
    }
}
