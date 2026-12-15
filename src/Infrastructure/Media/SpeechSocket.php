<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Media;

use Amp\Cancellation;

/** The text frames of one websocket to a model of speech. */
interface SpeechSocket {
    public function send(string $text): void;

    /** The next text frame; null — the socket closed. */
    public function receive(?Cancellation $cancellation = null): ?string;

    public function close(): void;
}
