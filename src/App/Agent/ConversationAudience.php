<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use OpenCCK\Domain\Agent\HistoryScope;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\ConversationRepository;
use Mercurius\Memory\App\Audience;

/**
 * Who hears a conversation, for memory: the kind of chat comes from its messages and is kept here; a conversation
 * whose kind is not known (after a restart, before its next message) counts as a group, the narrowest audience.
 *
 * spec: brief/members.md#контекст-по-месту-и-аудитории
 */
final class ConversationAudience {
    /** @var array<int, bool> conversation => private chat */
    private array $private = [];

    /**
     * @param (\Closure(): list<int>)|null $formerAgentOwners members who owned the agent before: their conversations stay theirs
     * @param (\Closure(Member, string, string, string): ?int)|null $project the active project of a chat (channel, chat,
     *        topic) the member may see; null — no projects
     */
    public function __construct(
        private readonly ConversationRepository $conversations,
        private readonly ?\Closure $formerAgentOwners = null,
        private readonly ?\Closure $project = null,
    ) {}

    public function remember(int $conversationId, bool $privateChat): void {
        if (($this->private[$conversationId] ?? null) !== $privateChat) {
            // spec: brief/members.md#контекст-по-месту-и-аудитории — kept, so a run after a restart knows the kind too
            $this->conversations->setPrivateChat($conversationId, $privateChat);
        }
        $this->private[$conversationId] = $privateChat;
    }

    public function isPrivate(int $conversationId): bool {
        return $this->private[$conversationId] ??= $this->conversations->privateChat($conversationId) ?? false;
    }

    /** @return list<string> memory scopes this conversation may read; [] when the conversation is gone */
    public function scopes(Member $member, int $conversationId): array {
        $meta = $this->conversations->meta($conversationId);
        if ($meta === null) {
            return [];
        }
        // spec: brief/memory.md#проекты-и-отношение-участника-к-проекту — the facts of the chat's active project
        $project = $this->project === null ? null : ($this->project)($member, $meta->messenger, $meta->chatId, $meta->threadId);
        return Audience::scopes($member->isAgentOwner(), $member->id, $meta->messenger, $meta->chatId, $this->isPrivate($conversationId), $project);
    }

    /**
     * Past conversations this one may search: the owner in a private chat — all of them, anyone else and any group —
     * this chat's only. Null when the conversation is gone.
     */
    public function history(Member $member, int $conversationId): ?HistoryScope {
        $meta = $this->conversations->meta($conversationId);
        if ($meta === null) {
            return null;
        }
        if ($member->isAgentOwner() && $this->isPrivate($conversationId)) {
            return HistoryScope::all($this->formerAgentOwners === null ? [] : ($this->formerAgentOwners)());
        }
        // spec: brief/scheduler.md#журнал-запусков-заданий — a run of a job of a project sees the runs of every job of
        //       that project, so a job finds what another one did; a personal job sees its own runs
        if ($this->jobsOf !== null && $meta->messenger === 'job' && preg_match('/^job-(\d+)-\d+$/', $meta->chatId, $m) === 1) {
            $prefixes = array_map(static fn(int $job): string => 'job-' . $job . '-', ($this->jobsOf)((int) $m[1]));
            return HistoryScope::chat($meta->messenger, $meta->chatId, $prefixes === [] ? ['job-' . $m[1] . '-'] : $prefixes);
        }
        return HistoryScope::chat($meta->messenger, $meta->chatId);
    }

    /** @var (\Closure(int): list<int>)|null the jobs of the project of a job, the job among them; [] — no project */
    private ?\Closure $jobsOf = null;

    /** @param \Closure(int): list<int> $jobsOf the jobs of the project of a job, the job among them */
    public function useJobs(\Closure $jobsOf): void {
        $this->jobsOf = $jobsOf;
    }
}
