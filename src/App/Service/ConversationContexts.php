<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use OpenCCK\Domain\Agent\ConversationMeta;
use OpenCCK\Domain\Agent\EffortScope;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\ProjectRepository;

use function Mercurius\I18n\t;

/**
 * The context of a private conversation: a member switches it by /context or in words, /new opens a conversation
 * without it. The right is checked when switching and again at each run: a context the member lost is taken off and
 * the run goes on in their own.
 *
 * spec: brief/members.md#контекст-беседы-в-личном-чате
 */
final class ConversationContexts {
    /** how many projects a choice lists */
    private const CHOICES = 50;

    /** @var list<\Closure(string, string): void> who is told a context switched: messenger and chat */
    private array $switched = [];

    public function __construct(
        private readonly ConversationRepository $conversations,
        private readonly ProjectRepository $projects,
    ) {}

    /**
     * Tells of each switch of a context — by the selector of the app or by /context — so every window and device that
     * shows the chat reads its header again.
     *
     * spec: brief/client-app.md#контекст-беседы-в-клиентском-приложении
     *
     * @param \Closure(string, string): void $fn
     */
    public function onSwitch(\Closure $fn): void {
        $this->switched[] = $fn;
    }

    /** Only a private chat has a context of its conversation: a group and a topic take the project of the chat. */
    public static function isPrivate(string $chatId, string $threadId = ''): bool {
        // spec: brief/channels.md#место-и-вид-чата — the channel of the chat tells whether others read it
        return !PlaceKind::shared($chatId, $threadId);
    }

    /**
     * Switches the open conversation of a private chat: personal, global or a project by name or number.
     *
     * @return array{bool, string} whether it switched, and the answer
     */
    public function switchTo(Member $sender, string $messenger, string $chatId, string $target): array {
        if (!self::isPrivate($chatId)) {
            return [false, t('place.private_only')];
        }
        $target = trim($target);
        $place = match (mb_strtolower($target)) {
            '' => null,
            'personal', 'личный', 'own', 'mine' => ConversationContext::personal(),
            'global', 'owners', 'общий', 'глобальный' => ConversationContext::global(),
            default => $this->projectNamed($sender, $target),
        };
        if ($place === null) {
            $names = array_map(static fn(Project $p): string => $p->name, $this->choices($sender));
            return [false, $target === '' ? t('place.usage') : sprintf(t('place.no_project'), $target, $names === [] ? '—' : implode(', ', $names))];
        }
        if ($place->kind === ConversationContext::GLOBAL && !$sender->isAgentOwner()) {
            return [false, t('place.owners_only')];
        }
        $id = $this->conversations->openConversation($sender->id, $messenger, $chatId);
        $this->conversations->setContext($id, $place->context());
        // the binding of a private chat by /project would outlive /new: the conversation's context takes its place
        $this->projects->activate($messenger, $chatId, null);
        foreach ($this->switched as $fn) {
            $fn($messenger, $chatId);
        }
        return [true, sprintf(t('place.switched'), $place->title())];
    }

    /**
     * The place of a conversation for a run of this member, and a notice when the context they chose is lost: it is
     * taken off, the run goes on in their own.
     *
     * @return array{ConversationContext, ?string}
     */
    public function current(ConversationMeta $meta, Member $sender): array {
        if (!self::isPrivate($meta->chatId, $meta->threadId) || $meta->context === null) {
            return [ConversationContext::personal(), null];
        }
        $place = $this->placeOf($meta->context, $sender);
        if ($place !== null) {
            return [$place, null];
        }
        $this->conversations->setContext($meta->id, null);
        return [ConversationContext::personal(), $meta->context === ConversationContext::GLOBAL ? t('place.lost_owners') : t('place.lost_project')];
    }

    /**
     * The context whose overrides of the thinking effort a run of this conversation takes: the project of a group, the
     * shared context of the owners, a project, or the member's own personal context; a group without a project — none.
     *
     * spec: brief/models.md#усилие-мышления
     *
     * @phpstan-impure reads the binding of the chat and the context of the conversation, which change
     */
    public function effortScope(ConversationMeta $meta, Member $sender): ?EffortScope {
        if (!self::isPrivate($meta->chatId, $meta->threadId)) {
            $project = $this->projects->active($meta->messenger, $meta->chatId, $meta->threadId);
            return $project === null ? null : EffortScope::project($project->id);
        }
        $place = $this->current($meta, $sender)[0];
        return match ($place->kind) {
            ConversationContext::GLOBAL => EffortScope::global(),
            ConversationContext::PROJECT => $place->project === null ? null : EffortScope::project($place->project->id),
            default => EffortScope::member($sender->id),
        };
    }

    /** The place of the open conversation of a chat, for /context, /ls and the tool. */
    public function of(Member $sender, string $messenger, string $chatId, string $threadId = ''): ConversationContext {
        if (!self::isPrivate($chatId, $threadId)) {
            $project = $this->projects->active($messenger, $chatId, $threadId);
            return $project === null ? ConversationContext::personal() : ConversationContext::project($project);
        }
        $meta = $this->conversations->meta($this->conversations->openConversation($sender->id, $messenger, $chatId));
        return $meta === null ? ConversationContext::personal() : $this->current($meta, $sender)[0];
    }

    /** @return list<Project> the projects this member may switch to */
    public function choices(Member $sender): array {
        return array_values(array_filter(
            $this->projects->all(self::CHOICES, Project::scopeOf($sender)),
            fn(Project $p): bool => $p->levelOf($sender, $this->projects->memberLevel($p->id, $sender->id)) !== null,
        ));
    }

    /** The place a kept context stands for, if the member still has it. */
    private function placeOf(string $context, Member $sender): ?ConversationContext {
        if ($context === ConversationContext::GLOBAL) {
            return $sender->isAgentOwner() ? ConversationContext::global() : null;
        }
        if (preg_match('/^project:(\d+)$/', $context, $m) !== 1) {
            return null;
        }
        $project = $this->projects->find((int) $m[1]);
        return $project !== null && $project->levelOf($sender, $this->projects->memberLevel($project->id, $sender->id)) !== null
            ? ConversationContext::project($project)
            : null;
    }

    private function projectNamed(Member $sender, string $target): ?ConversationContext {
        foreach ($this->choices($sender) as $project) {
            if ((ctype_digit($target) && $project->id === (int) $target) || mb_strtolower($project->name) === mb_strtolower($target)) {
                return ConversationContext::project($project);
            }
        }
        return null;
    }
}
