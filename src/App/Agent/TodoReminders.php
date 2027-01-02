<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use Mercurius\Todo\Reminder;
use Mercurius\Todo\TodoStore;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\Todo\TodoListTool;
use Psr\Log\LoggerInterface;
use Throwable;

use function Mercurius\I18n\t;

/**
 * Recalls the list of a run nobody touches, in one phrase at the end of the last result of a round: nothing sent before
 * changes, and the phrase is no message of a person. The count lives with the fiber of the run: a decision card or a
 * restart begins it anew, which costs one more phrase at most.
 *
 * spec: brief/agent-loop.md#напоминание-о-списке-дел
 * ref: references/kimi-code/packages/agent-core-v2/src/features/todo/todoListReminder.ts@a6ac07d:L134-L148 — the text allows to do
 *      nothing and asks not to tell the person; there a message of the user's role with the whole list
 */
final class TodoReminders {
    public function __construct(
        private readonly TodoStore $lists,
        private readonly LoggerInterface $logger,
    ) {}

    public function note(RunState $state): ?string {
        if ($state->policy->tools !== null && !in_array(TodoListTool::NAME, $state->policy->tools, true)) {
            return null;
        }
        try {
            $list = $this->lists->load(TodoListTool::place($state->run->conversationId));
        } catch (Throwable $e) {
            $this->logger->warning('The list of a run was not read', ['run' => $state->run->id, 'error' => $e::class]);
            return null;
        }
        // the turn of this round is counted in the store only: the rounds are counted here
        $state->todoTurn++;
        $state->todo ??= Reminder::start($list, $state->todoTurn - 1);
        [$state->todo, $now] = $state->todo->next($list, $state->todoTurn);
        if (!$now) {
            return null;
        }
        $count = $list->summary();
        $current = $list->current()?->content;
        $this->logger->info('The list of a run was recalled', ['run' => $state->run->id, 'round' => $state->todoTurn]);
        return sprintf(t('agent.todo.reminder'), Reminder::AFTER, $count['completed'], $count['total'])
            . ($current === null ? '' : ' ' . sprintf(t('agent.todo.current'), str_replace(['[', ']'], ['(', ')'], mb_substr(trim(preg_replace('~\s+~u', ' ', SecretMasker::mask($current)) ?? ''), 0, 120))))
            . ' ' . t('agent.todo.what_to_do');
    }
}
