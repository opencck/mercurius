<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Job;

use DateTimeImmutable;

/**
 * A scheduled job: what to do, when, for whom and where to report. A job by event runs on a signed webhook; the vault
 * secret that signs it is named in $hookSecret.
 *
 * spec: brief/scheduler.md#как-сделано-задания-и-доставка-итогов
 */
final class Job {
    public const ACTIVE = 'active';
    public const PAUSED = 'paused';
    public const DONE = 'done';

    public function __construct(
        public readonly int $id,
        public readonly int $memberId,
        public readonly string $messenger,
        public readonly string $chatId,
        public readonly string $title,
        public readonly string $prompt,
        public readonly string $schedule,
        public readonly ?DateTimeImmutable $nextRunAt,
        public readonly int $runs,
        public readonly ?string $lastResult,
        public readonly string $status,
        public readonly ?string $hookSecret = null,
        /** the address the job watches: the model is called only when what it gives changed */
        public readonly ?string $watchUrl = null,
        /** the fingerprint of what the address gave last time */
        public readonly ?string $watchHash = null,
        /** the outside data the run that set the job up had read; its runs carry that mark */
        public readonly ?string $origin = null,
        /** the owner trusts the source of the job: its runs are not marked and saved grants apply */
        public readonly bool $trusted = false,
        /** the forum topic the job was set in; '' — the chat itself */
        public readonly string $threadId = '',
        /** which webhook events wake the job and how long a burst is merged (App\Job\HookFilter); '' — every event */
        public readonly string $hookFilter = '',
        /** the model role its runs use: '' — the main model, 'cheap' — for simple checks */
        public readonly string $modelRole = '',
        /** the project the job belongs to: it runs in the name of the project's owner; null — a job of its member */
        public readonly ?int $projectId = null,
        /** where the report goes: '' — the project's topic, else where it was set; 'private' — its setter; 'chat' — $deliverChat */
        public readonly string $deliver = '',
        public readonly string $deliverChat = '',
        public readonly string $deliverThread = '',
        /**
         * The command run in the sandbox of the job's context before a run: an empty output skips the run without the
         * model, an output goes into the run as data. '' — no check.
         *
         * spec: brief/scheduler.md#проверка-перед-запуском-и-лимит-задания
         */
        public readonly string $check = '',
        /** tokens a run of this job may spend, below the ceiling of every job; 0 — that ceiling */
        public readonly int $tokenBudget = 0,
        /** spec: brief/scheduler.md#задание-по-сообщению — who writes and which words start a job by a message */
        public readonly string $messageFilter = '',
        /** the output of the check is the report itself: no model; spec: brief/scheduler.md#задание-без-модели */
        public readonly bool $noModel = false,
        /** a run only when the output of the check differs from the last one; spec: brief/scheduler.md#сторож-изменений */
        public readonly bool $onChange = false,
        /** the fingerprint of the last output of the check */
        public readonly ?string $checkHash = null,
        /**
         * The tools its runs are offered, within the policy of the moment; null — all of the policy, [] — none.
         *
         * spec: brief/scheduler.md#инструменты-задания
         *
         * @var list<string>|null
         */
        public readonly ?array $tools = null,
        /** @var list<string> skills whose text comes with the first message of a run */
        public readonly array $skills = [],
    ) {}

    public const DELIVER_DEFAULT = '';
    public const DELIVER_PRIVATE = 'private';
    public const DELIVER_CHAT = 'chat';

    public function byEvent(): bool {
        return $this->schedule === Schedule::EVENT;
    }

    /** spec: brief/scheduler.md#задание-по-сообщению — the job runs on a message in its place, not by the clock */
    public function byMessage(): bool {
        return $this->schedule === Schedule::MESSAGE;
    }
}
