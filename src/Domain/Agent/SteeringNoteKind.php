<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * Whose words a steering note is.
 *
 * spec: brief/agent-loop.md#запуск-и-цикл
 */
enum SteeringNoteKind: string {
    /** the words of a member */
    case Member = 'member';
    /** data from outside, or a note whose author is not known */
    case Outside = 'outside';
    /** a word of the agent itself (an orchestrator to its subagent) */
    case System = 'system';
}
