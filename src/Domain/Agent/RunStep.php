<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * A finished step of a run kept for the history of a chat of the client app.
 *
 * spec: brief/client-app.md#подробности-шага
 */
final class RunStep {
    /**
     * @param array<string, mixed> $info what the line of the step says (Mercurius\Messenger\StepInfo)
     * @param array<string, mixed>|null $detail what is kept behind it; null — nothing, or it was let go by its age
     */
    public function __construct(
        public readonly int $id,
        public readonly int $runId,
        public readonly string $chatId,
        public readonly bool $failed,
        public readonly array $info,
        /** whose folder or machine the detail is about: `member:<n>`, `project:<n>`, `owners` */
        public readonly ?string $scope,
        public readonly ?array $detail,
        /** the id of the call in its run; a thought has one of its own */
        public readonly string $callId = '',
        /** its place among the messages of the chat; null — no feed shows it */
        public readonly ?int $pos = null,
    ) {}

    /** What was said, not done: a thought between the actions, the report of a subagent after them. */
    public function isWords(): bool {
        return in_array($this->info['kind'] ?? null, [\Mercurius\Messenger\StepInfo::THOUGHT, \Mercurius\Messenger\StepInfo::REPORT], true);
    }
}
