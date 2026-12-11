<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Media;

/**
 * What the agent gets about the files of a message: a block for the message text (empty — nothing came) and whether
 * it holds data from outside (then the run is marked outside: saved grants are not used in it).
 *
 * spec: brief/internet.md#приём
 */
final class IntakeResult {
    /**
     * @param array<string, string> $transcripts what the member's own voice said, masked, by the id of its file: a
     *        client app shows it under the voice (spec: brief/client-app.md#голос-в-клиентском-приложении)
     */
    public function __construct(
        public readonly string $text,
        public readonly bool $outside,
        public readonly array $transcripts = [],
    ) {}
}
