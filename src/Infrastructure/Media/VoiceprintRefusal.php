<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Media;

/**
 * The voiceprint service refused the sound with a reason: no_speech, too_short, several_voices, unreadable_audio.
 *
 * spec: services/voiceprint/BRIEF.md#как-устроено
 */
final class VoiceprintRefusal extends \RuntimeException {
    public function __construct(public readonly string $reason) {
        parent::__construct('voiceprint refused the sound: ' . $reason);
    }
}
