<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * One execution of the agent over a task: its model, limits, spend and status.
 *
 * spec: brief/agent-loop.md#запуск-и-цикл
 */
final class Run {
    public function __construct(
        public readonly int $id,
        public readonly int $conversationId,
        public readonly int $memberId,
        public readonly ?int $parentRunId,
        public readonly string $model,
        public readonly RunStatus $status,
        public readonly ?StopReason $stopReason,
        public readonly RunLimits $limits,
        public readonly int $turns = 0,
        public readonly int $tokensUsed = 0,
        public readonly int $tokensReserved = 0,
        public readonly int $activeMs = 0,
        public readonly int $promptAnchor = 0,
        public readonly bool $warned = false,
        /** where outside data came into the run from (tools, a group chat); null — none: saved grants apply only then */
        public readonly ?string $outside = null,
        /** the model the run switched to after its own failed; null — no switch yet */
        public readonly ?string $fallbackModel = null,
        /** @var list<string> the signatures the loop guard saw, oldest first */
        public readonly array $loopHistory = [],
        /** the role the run answers in (cheap, main, strong); null — main. spec: brief/models.md#усилие-мышления */
        public readonly ?string $role = null,
        /** the effort the orchestrator gave the part of a subagent; null — by the role */
        public readonly ?string $reasoningEffort = null,
        /** the context whose overrides of the effort apply ("owners", "project:12", "member:7"); null — none */
        public readonly ?string $effortScope = null,
        /** @var list<int> members who joined the run and narrowed its rights; 0 — someone who is no member */
        public readonly array $narrowedBy = [],
        /** messages of the run the prompt anchor covers; null — no anchor, or the run is older than this count */
        public readonly ?int $anchorMessages = null,
        /** @var positive-int|null the response limit a cut answer raised for the rest of the run; null — never raised */
        public readonly ?int $responseLimit = null,
        /**
         * What the run of a subagent was allowed; null — no subagent, a reviewer, or of before it was kept.
         *
         * spec: brief/orchestration.md#продолжение-части
         *
         * @var array{tools: list<string>, mode: string, memory: string}|null
         */
        public readonly ?array $partRights = null,
    ) {}
}
