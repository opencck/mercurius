<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * A message added to a run that is under way, until the model gets it.
 *
 * spec: brief/agent-loop.md#запуск-и-цикл
 */
final readonly class SteeringNote {
    public function __construct(
        public string $content,
        /** the message of the messenger it came as; null — not from a messenger (a word of the orchestrator) */
        public ?string $messageId = null,
    ) {}
}
