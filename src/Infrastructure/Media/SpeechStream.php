<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Media;

use Amp\Cancellation;

/**
 * Speech recognised while it is spoken: 16 kHz mono PCM (signed 16-bit, little-endian) goes in by pieces, the text
 * heard so far can be read at any time, and the end gives the whole text.
 *
 * spec: brief/client-app.md#потоковая-диктовка
 */
interface SpeechStream {
    /** the rate of the sound that goes in */
    public const RATE = 16000;

    /** More sound; nothing is sent once the stream ended. */
    public function push(string $pcm): void;

    /** The text heard so far; '' — nothing yet. */
    public function partial(): string;

    /**
     * Ends the sound and waits for the whole text.
     *
     * @throws SpeechStreamError the model did not give the text
     */
    public function finish(Cancellation $cancellation): string;

    /** Drops the stream without its text. */
    public function cancel(): void;
}
