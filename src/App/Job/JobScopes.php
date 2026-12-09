<?php

declare(strict_types=1);

namespace OpenCCK\App\Job;

use OpenCCK\App\Agent\RunScopes;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\ProjectRepository;

/**
 * The scopes of a run by its conversation: the job it is a run of, the project its chat works on.
 *
 * spec: brief/scheduler.md#разрешения-задания
 */
final class JobScopes implements RunScopes {
    public function __construct(
        private readonly ConversationRepository $conversations,
        private readonly ?ProjectRepository $projects = null,
    ) {}

    public function of(Run $run): array {
        $meta = $this->conversations->meta($run->conversationId);
        if ($meta === null) {
            return [];
        }
        $scopes = [];
        $job = self::job($meta->messenger, $meta->chatId);
        if ($job !== null) {
            $scopes[] = 'job:' . $job;
        }
        $project = $this->projects?->active($meta->messenger, $meta->chatId, $meta->threadId);
        if ($project !== null) {
            $scopes[] = 'project:' . $project->id;
        }
        return $scopes;
    }

    public function unattended(Run $run): ?string {
        $meta = $this->conversations->meta($run->conversationId);
        $job = $meta === null ? null : self::job($meta->messenger, $meta->chatId);
        return $job === null ? null : 'job:' . $job;
    }

    private static function job(string $messenger, string $chat): ?int {
        return $messenger === Scheduler::MESSENGER && preg_match('~^job-(\d+)-\d+$~', $chat, $m) === 1 ? (int) $m[1] : null;
    }
}
