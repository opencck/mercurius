<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Projects;

use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Job\Scheduler;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Repository\ConversationRepository;

use function Mercurius\I18n\t;

/**
 * A run of a job ends its own job: the goal is reached, the time is over. It names no job — the run's own is the only
 * one it can end — and the reason always reaches the place of the job's reports.
 *
 * spec: brief/scheduler.md#завершение-задания-из-запуска
 * ref: references/hermes-agent/cron/scheduler.py@e96221fa:L419-L441 (_resolve_cron_disabled_toolsets) — a cron run has no
 *      cronjob tool, so its jobs cannot end themselves; here the run gets this one step and none of the others
 */
final class JobFinishTool implements Tool {
    public const NAME = 'job_finish';
    public const REASON_MAX = 500;

    public function __construct(
        private readonly Scheduler $scheduler,
        private readonly ConversationRepository $conversations,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.job_finish.about'), [
            'type' => 'object',
            'properties' => [
                'reason' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::REASON_MAX, 'description' => t('tool.job_finish.reason')],
            ],
            'required' => ['reason'],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        // the job can be resumed, and a person is always told
        return DangerClass::Write;
    }

    public function untrusted(): bool {
        return false;
    }

    public function timeout(): int {
        return 10;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $meta = $this->conversations->meta($context->conversationId);
        $job = $meta === null ? null : Scheduler::jobOf($meta);
        if ($job === null) {
            return ToolResult::error(t('tool.job_finish.only_in_run'));
        }
        $reason = mb_substr(trim(Args::string($args, 'reason') ?? ''), 0, self::REASON_MAX);
        if ($reason === '') {
            return ToolResult::error(t('tool.job_finish.reason_needed'));
        }
        $this->scheduler->finishAfterRun($job, $reason);
        return ToolResult::ok(sprintf(t('tool.job_finish.accepted'), $job));
    }
}
