<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * What a conversation was last told of a changing thing of a member, and in which message.
 *
 * spec: brief/agent-loop.md#объявления-изменений
 */
final class ChangeNotice {
    public const MACHINES = 'machines';
    public const SKILLS = 'skills';

    /** @param array<string, string> $told name or number => print; no text of a conversation and no path */
    public function __construct(
        public readonly string $kind,
        public readonly array $told,
        public readonly int $messageId,
    ) {}
}
