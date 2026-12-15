<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Media;

use Amp\Cancellation;

/** The frames of one websocket to a model of speech: text both ways, sound as binary frames where the model takes it so. */
interface SpeechSocket {
    public function send(string $text): void;

    public function sendBinary(string $bytes): void;

    /** The next text frame; null — the socket closed. */
    public function receive(?Cancellation $cancellation = null): ?string;

    public function close(): void;
}
