<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use OpenCCK\App\Agent\Model\ReasoningEfforts;
use OpenCCK\Domain\Agent\ConversationMeta;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\ReasoningEffortRepository;

use function Mercurius\I18n\t;

/**
 * /effort: the effort of thinking of each role in the context of the conversation, and where it comes from; the owner of
 * the agent overrides a role in this context ("/effort main high") or lifts it ("/effort main reset"). The same for the
 * conversation_context tool and for self_info.
 *
 * spec: brief/models.md#усилие-мышления
 */
final class EffortCommands {
    public function __construct(
        private readonly ReasoningEfforts $efforts,
        private readonly ReasoningEffortRepository $store,
        private readonly ConversationContexts $places,
    ) {}

    public function handle(Member $sender, ConversationMeta $meta, string $argument): string {
        $split = preg_split('/\s+/', strtolower(trim($argument)), -1, PREG_SPLIT_NO_EMPTY);
        $parts = $split === false ? [] : $split;
        if (!$sender->isAgentOwner()) {
            return t('effort.owner_only');
        }
        if ($parts === []) {
            return $this->summary($sender, $meta);
        }
        return $this->set($sender, $meta, $parts[0], $parts[1] ?? '');
    }

    /** Sets ("reset" lifts) the effort of a role in the context of the conversation; the answer is the new summary. */
    public function set(Member $sender, ConversationMeta $meta, string $role, string $effort): string {
        if (!$sender->isAgentOwner()) {
            return t('effort.owner_only');
        }
        if (!in_array($role, ReasoningEfforts::ROLES, true)) {
            return sprintf(t('effort.bad_role'), implode(', ', ReasoningEfforts::ROLES));
        }
        $level = ReasoningEfforts::level($effort);
        if ($level === null && $effort !== 'reset') {
            return sprintf(t('effort.bad_level'), implode(', ', ReasoningEfforts::LEVELS));
        }
        $scope = $this->places->effortScope($meta, $sender);
        if ($scope === null) {
            return t('effort.no_context');
        }
        $this->store->set($scope, $role, $level);
        return sprintf(t($level === null ? 'effort.lifted' : 'effort.saved'), $role) . "\n\n" . $this->summary($sender, $meta);
    }

    /** Each role: its effort now and where it comes from, in the context of the conversation. */
    public function summary(Member $sender, ConversationMeta $meta): string {
        $scope = $this->places->effortScope($meta, $sender);
        // a group names its project: the scope of its effort
        $lines = [sprintf(t('effort.head'), $this->places->of($sender, $meta->messenger, $meta->chatId, $meta->threadId)->title())];
        foreach (ReasoningEfforts::ROLES as $role) {
            $now = $this->efforts->explain($role, $scope);
            $lines[] = sprintf('%s: %s (%s)', $role, $now['effort'] ?? '—', t('effort.source.' . $now['source']));
        }
        $lines[] = t('effort.hint');
        return implode("\n", $lines);
    }
}
