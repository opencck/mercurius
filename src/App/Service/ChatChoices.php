<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Closure;
use DomainException;
use OpenCCK\App\Agent\Model\ChatModels;
use OpenCCK\App\Agent\Model\ReasoningEfforts;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Permission;
use OpenCCK\Domain\Repository\ChatEffortRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function Mercurius\I18n\t;

/**
 * What is chosen for a chat instead of the automatic choice: its model and its thinking effort. /model and /effort of
 * any messenger, the chat_model tool and the client app go through here; who has the permission models chooses.
 *
 * spec: brief/models.md#команды-model-и-effort
 * spec: brief/models.md#усилие-чата
 * spec: brief/models.md#модель-чата-по-категориям
 * ref: references/hermes-agent/hermes_cli/commands.py@e96221fa:L191-L226 (COMMAND_REGISTRY: model, reasoning) — hermes
 *      has /model [model] and /reasoning [level] of a session; here both are of the chat, "auto" gives the choice
 *      back, and the model comes only out of the lists
 */
final class ChatChoices {
    public const AUTO = 'auto';

    /** @param Closure(): string $mainModel the model a chat without a choice is led by */
    public function __construct(
        private readonly ChatModels $models,
        private readonly ChatEffortRepository $efforts,
        private readonly Closure $mainModel,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /** spec: brief/members.md#свои-роли — the permission models; the permission owner gives it too */
    public static function may(Member $member): bool {
        return $member->role->may(Permission::Models);
    }

    /** The model chosen for the chat; null — by the roles. */
    public function model(string $messenger, string $chatId, string $threadId = ''): ?string {
        return $this->models->choice($messenger, $chatId, $threadId);
    }

    /** The effort chosen for the chat; null — by the roles. */
    public function effort(string $messenger, string $chatId, string $threadId = ''): ?string {
        return ReasoningEfforts::level($this->efforts->find($messenger, $chatId, $threadId));
    }

    /**
     * @param ?string $model a model of the lists, a part of its name that fits one model, or null / "auto"
     * @return ?string the choice now
     * @throws DomainException no permission, no such model, or the name fits several
     */
    public function chooseModel(Member $by, string $messenger, string $chatId, string $threadId, ?string $model): ?string {
        self::allowed($by);
        $model = trim((string) $model);
        if ($model === '' || strtolower($model) === self::AUTO) {
            return $this->models->choose($by, $messenger, $chatId, $threadId, null);
        }
        return $this->models->choose($by, $messenger, $chatId, $threadId, $this->named($model));
    }

    /**
     * The model of a category other than text for the chat.
     *
     * @param ?string $model a model of the category's list, a part of its name that fits one, or null / "auto"
     * @return ?string the choice now
     * @throws DomainException no permission, no such category or model, or the name fits several
     */
    public function chooseIn(Member $by, string $category, string $messenger, string $chatId, string $threadId, ?string $model): ?string {
        self::allowed($by);
        $model = trim((string) $model);
        if ($model === '' || strtolower($model) === self::AUTO) {
            return $this->models->chooseIn($by, $category, $messenger, $chatId, $threadId, null);
        }
        return $this->models->chooseIn($by, $category, $messenger, $chatId, $threadId, self::fitting($model, $this->models->listOf($category)));
    }

    /**
     * @param ?string $effort a level, or null / "auto"
     * @return ?string the choice now
     * @throws DomainException no permission, or not a level
     */
    public function chooseEffort(Member $by, string $messenger, string $chatId, string $threadId, ?string $effort): ?string {
        self::allowed($by);
        $effort = strtolower(trim((string) $effort));
        if ($effort === '' || $effort === self::AUTO) {
            if ($this->efforts->delete($messenger, $chatId, $threadId)) {
                $this->logger->notice('The effort of a chat is left to the roles', ['messenger' => $messenger, 'member' => $by->id]);
                $this->models->told($messenger, $chatId, $threadId);
            }
            return null;
        }
        $level = ReasoningEfforts::level($effort) ?? throw new DomainException(sprintf(t('chat_choice.effort.bad'), implode(', ', ReasoningEfforts::LEVELS)));
        $this->efforts->set($messenger, $chatId, $threadId, $level, $by->id);
        $this->logger->notice('An effort is chosen for a chat', ['messenger' => $messenger, 'member' => $by->id, 'effort' => $level]);
        $this->models->told($messenger, $chatId, $threadId);
        return $level;
    }

    /** /model: without an argument — the model now and what can be chosen; a name — choose; auto — by the roles again. */
    public function modelCommand(Member $sender, string $messenger, string $chatId, string $threadId, string $argument): string {
        if (!self::may($sender)) {
            return t('chat_choice.no_right');
        }
        $argument = trim($argument);
        if ($argument === '') {
            return $this->modelNow($messenger, $chatId, $threadId) . "\n\n" . $this->offered() . $this->categoriesNow($messenger, $chatId, $threadId) . "\n\n" . t('chat_choice.model.hint');
        }
        $words = preg_split('/\s+/', $argument, 2) ?: [$argument];
        $category = strtolower($words[0]);
        if (in_array($category, ChatModels::OTHER, true)) {
            try {
                $chosen = $this->chooseIn($sender, $category, $messenger, $chatId, $threadId, $words[1] ?? '');
            } catch (DomainException $e) {
                return $e->getMessage();
            }
            return $chosen === null ? sprintf(t('chat_choice.category.auto_saved'), $category) : sprintf(t('chat_choice.category.saved'), $category, $chosen);
        }
        try {
            $chosen = $this->chooseModel($sender, $messenger, $chatId, $threadId, $category === ChatModels::TEXT ? ($words[1] ?? '') : $argument);
        } catch (DomainException $e) {
            return $e->getMessage();
        }
        return $chosen === null ? t('chat_choice.model.auto_saved') : sprintf(t('chat_choice.model.saved'), $chosen);
    }

    /**
     * /effort of the chat: without an argument — the effort of the chat now; a level — choose; auto — by the roles
     * again. Null — the argument is of the effort of a role in the context ("main high"), another command.
     */
    public function effortCommand(Member $sender, string $messenger, string $chatId, string $threadId, string $argument): ?string {
        $split = preg_split('/\s+/', strtolower(trim($argument)), -1, PREG_SPLIT_NO_EMPTY);
        $words = $split === false ? [] : $split;
        if (count($words) > 1 || in_array($words[0] ?? '', ReasoningEfforts::ROLES, true)) {
            return null;
        }
        if (!self::may($sender)) {
            return t('chat_choice.no_right');
        }
        if ($words === []) {
            return $this->effortNow($messenger, $chatId, $threadId) . ' ' . t('chat_choice.effort.hint');
        }
        try {
            $chosen = $this->chooseEffort($sender, $messenger, $chatId, $threadId, $words[0]);
        } catch (DomainException $e) {
            return $e->getMessage();
        }
        return $chosen === null ? t('chat_choice.effort.auto_saved') : sprintf(t('chat_choice.effort.saved'), $chosen);
    }

    /** The model and the effort of the chat now, and what can be chosen: what the tool and self_info tell. */
    public function show(string $messenger, string $chatId, string $threadId): string {
        return $this->modelNow($messenger, $chatId, $threadId) . "\n" . $this->effortNow($messenger, $chatId, $threadId) . "\n\n" . $this->offered()
            . $this->categoriesNow($messenger, $chatId, $threadId);
    }

    /** The other categories that have a model: the choice of the chat in each and what can be chosen; '' — none. */
    private function categoriesNow(string $messenger, string $chatId, string $threadId): string {
        $lines = [];
        foreach ($this->models->categories() as $category) {
            $chosen = $this->models->choiceIn($category, $messenger, $chatId, $threadId);
            $lines[] = sprintf(t('chat_choice.category.line'), $category, $chosen ?? self::AUTO, implode(', ', $this->models->listOf($category)));
        }
        return $lines === [] ? '' : "\n\n" . sprintf(t('chat_choice.category.list'), implode("\n", $lines));
    }

    private function modelNow(string $messenger, string $chatId, string $threadId): string {
        $chosen = $this->model($messenger, $chatId, $threadId);
        return $chosen === null ? sprintf(t('chat_choice.model.auto'), ($this->mainModel)()) : sprintf(t('chat_choice.model.chosen'), $chosen);
    }

    private function effortNow(string $messenger, string $chatId, string $threadId): string {
        $chosen = $this->effort($messenger, $chatId, $threadId);
        return $chosen === null ? t('chat_choice.effort.auto') : sprintf(t('chat_choice.effort.chosen'), $chosen);
    }

    private function offered(): string {
        $lines = [];
        foreach ($this->models->available() as $item) {
            $lines[] = '- ' . $item['model'] . ' (' . implode(', ', $item['roles']) . ')';
        }
        return sprintf(t('chat_choice.model.list'), $lines === [] ? '—' : implode("\n", $lines));
    }

    /** The model of the lists a name means: the name itself, or the only one the text is a part of. */
    private function named(string $name): string {
        return self::fitting($name, array_column($this->models->available(), 'model'));
    }

    /**
     * The model of a list a name means: the name itself, or the only one the text is a part of.
     *
     * @param list<string> $all
     */
    private static function fitting(string $name, array $all): string {
        if (in_array($name, $all, true)) {
            return $name;
        }
        $fits = array_values(array_filter($all, static fn(string $model): bool => stripos($model, $name) !== false));
        if (count($fits) > 1) {
            throw new DomainException(sprintf(t('chat_choice.model.ambiguous'), $name, implode(', ', $fits)));
        }
        return $fits[0] ?? throw new DomainException(t('model.chat.not_available'));
    }

    private static function allowed(Member $by): void {
        if (!self::may($by)) {
            throw new DomainException(t('chat_choice.no_right'));
        }
    }
}
