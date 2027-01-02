<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Agent\Context\ContextBudget;
use OpenCCK\App\Service\ChatChoices;
use OpenCCK\App\Service\ConversationContexts;
use OpenCCK\Domain\Agent\EffortScope;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Messenger\AppChat;
use OpenCCK\Domain\Repository\AppChatRepository;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\ProjectRepository;

/**
 * What the header of a chat in the client app shows: the project of the chat, and to an owner of the agent the model
 * and the thinking effort of the main role in the scope of the conversation (as `/effort` tells them) and the spend
 * of the agent today. Others get null there: the model, the effort and the spend are the agent owner's to see. Whether
 * the member reads the chat is AppProtocol's check.
 *
 * spec: brief/client-app.md#сведения-для-шапки-чата
 * ref: references/hermes-agent/tui_gateway/contracts/canonical.py@e96221f:L156-L182 (SessionInventoryFields) — the
 *      status bar asks the gateway for the project, the model and the usage of a session; here by the rights of the member
 */
final class AppChatInfo {
    public const ROLE = 'main';

    /**
     * @param Closure(?EffortScope): ?string $effort the effort of the main role in a scope
     * @param Closure(): ?string $model the model of the main role
     * @param Closure(): ?float $spentToday USD the agent spent since midnight UTC; null — not known
     * @param (Closure(int): ?array{model: string, tokens: int, fixed: ?int})|null $lastPrompt the model and the prompt tokens of the
     *        last call of the agent's loop in a conversation; null — the context is not told
     * @param (Closure(int): array{?int, ?int})|null $limits the tokens and the percent a conversation goes by (ContextLimits)
     * @param (Closure(string): int)|null $windowOf the volume a conversation of a model may hold
     * @param (Closure(string): int)|null $fullWindowOf the real window of a model; null — the same
     */
    public function __construct(
        private readonly AppChatRepository $chats,
        private readonly ProjectRepository $projects,
        private readonly ConversationRepository $conversations,
        private readonly ConversationContexts $contexts,
        private readonly Closure $effort,
        private readonly Closure $model,
        private readonly Closure $spentToday,
        private readonly ?Closure $lastPrompt = null,
        private readonly ?Closure $limits = null,
        private readonly ?Closure $windowOf = null,
        /** the model chosen for a chat; null — the choice is not told (spec: brief/models.md#модель-чата) */
        private readonly ?AppChatModel $chatModel = null,
        /** the context of the conversation of a private chat; null — it is not told (spec: brief/client-app.md#контекст-беседы-в-клиентском-приложении) */
        private readonly ?AppChatContext $chatContext = null,
        /** @var (Closure(int): ?array{tokens: int, written: int, steps: int})|null the turn that goes on in a conversation: the tokens it took, those the models wrote, its steps; null — no turn */
        private readonly ?Closure $runTokens = null,
        private readonly ?Closure $fullWindowOf = null,
        /** @var (Closure(int): ?array{usd: float, unknown: int})|null what a conversation has spent; null — not known */
        private readonly ?Closure $spentIn = null,
    ) {}

    /**
     * `conversationContext` — where the conversation of a private chat works (null — the chat has no context of its own).
     *
     * @return array{project: ?int, model: ?string, effort: ?string, usage: ?array{day: float}, context: ?array{used: int, limit: int}, choice: ?array{model: ?string, effort: ?string}, spend?: ?array{usd: float, unknown: int}, conversationContext?: ?array{id: string, kind: string, project: ?int, title: string}, turn?: ?array{tokens: int, written: int, steps: int}}
     */
    public function of(Member $m, string $chat): array {
        return $this->told($m, $chat) + ($this->chatContext === null ? [] : ['conversationContext' => $this->chatContext->current($m, $chat)]) + $this->turn($m, $chat) + $this->spend($m, $chat);
    }

    /**
     * The project the turns of a chat work in; null — none. A private chat goes by its open conversation, as its turns
     * do: the context the member switched to, or the project chosen in the chat by the agent or by /project.
     *
     * spec: brief/client-app.md#файл-настроек
     */
    public function projectOf(Member $m, string $chat): ?int {
        if (AppPlaces::parse($chat) === null && ConversationContexts::isPrivate($chat)) {
            $id = $this->conversations->openId(WebsocketMessenger::NAME, $chat);
            $meta = $id === null ? null : $this->conversations->meta($id);
            if ($meta !== null) {
                return ($this->contexts->current($meta, $m)[0]->project ?? $this->projects->active(WebsocketMessenger::NAME, $chat))?->id;
            }
        }
        return $this->told($m, $chat)['project'];
    }

    /**
     * The turn that goes on: its tokens are the spend, so it is told to who sees the spend. In a place of a messenger —
     * the turn of the conversation of that place.
     *
     * spec: brief/client-app.md#токены-хода
     *
     * @return array{turn?: ?array{tokens: int, written: int, steps: int}}
     */
    private function turn(Member $m, string $chat): array {
        if ($this->runTokens === null || !$m->isAgentOwner()) {
            return [];
        }
        $conversation = $this->openIn($chat);
        return ['turn' => $conversation === null ? null : ($this->runTokens)($conversation)];
    }

    /** The open conversation of a chat or a place of a messenger; null — none. */
    private function openIn(string $chat): ?int {
        $place = AppPlaces::parse($chat);
        return $place === null ? $this->conversations->openId(WebsocketMessenger::NAME, $chat) : $this->conversations->openId($place->messenger, $place->chatId, $place->threadId);
    }

    /**
     * What the open conversation of the chat has spent until now: to an owner of the agent only, as the spend of the day.
     *
     * spec: brief/client-app.md#расход-беседы
     *
     * @return array{spend?: ?array{usd: float, unknown: int}}
     */
    private function spend(Member $m, string $chat): array {
        if ($this->spentIn === null) {
            return [];
        }
        $conversation = $m->isAgentOwner() ? $this->openIn($chat) : null;
        $spent = $conversation === null ? null : ($this->spentIn)($conversation);
        return ['spend' => $spent === null ? null : ['usd' => round($spent['usd'], 4), 'unknown' => $spent['unknown']]];
    }

    /** @return array{project: ?int, model: ?string, effort: ?string, usage: ?array{day: float}, context: ?array{used: int, limit: int}, choice: ?array{model: ?string, effort: ?string}} */
    private function told(Member $m, string $chat): array {
        $place = AppPlaces::parse($chat);
        $shared = false;
        // a private chat: its open conversation, only looked up — reading the header opens no conversation
        $id = $place === null ? $this->conversations->openId(WebsocketMessenger::NAME, $chat) : null;
        $meta = $id === null ? null : $this->conversations->meta($id);
        if ($place !== null) {
            $project = $this->projects->boundTo($place->messenger, $place->chatId, $place->threadId)?->id;
            $shared = true;
        } elseif (($appChat = AppChat::idOf($chat)) !== null) {
            $found = $this->chats->find($appChat);
            $project = $found?->projectId;
            $shared = $found?->kind === AppChat::SHARED;
        } else {
            $project = $meta === null ? null : $this->contexts->current($meta, $m)[0]->project?->id;
        }
        // spec: brief/models.md#команды-model-и-effort — who chooses the model of a chat sees it and the effort, not the spend
        $chooser = $this->chatModel !== null && ChatChoices::may($m);
        if (!$m->isAgentOwner() && !$chooser) {
            return ['project' => $project, 'model' => null, 'effort' => null, 'usage' => null, 'context' => null, 'choice' => null];
        }
        // a place and a shared chat take the scope of their project; a private chat — the context of its conversation,
        // and without one yet the member's own
        if ($shared) {
            $scope = $project === null ? null : EffortScope::project($project);
        } else {
            $scope = $meta === null ? EffortScope::member($m->id) : $this->contexts->effortScope($meta, $m);
        }
        $agentOwner = $m->isAgentOwner();
        $spent = $agentOwner ? ($this->spentToday)() : null;
        // the model the owner chose for this chat leads it; without one — the model of the main role
        $chosen = $this->chatModel?->choice($chat);
        $model = $chosen ?? ($this->model)();
        // the effort chosen for the chat is the effort of its runs; without one — the effort of the main role
        $chosenEffort = $this->chatModel?->effort($chat);
        return [
            'project' => $project,
            // an unset model is no model
            'model' => $model === null || $model === '' ? null : $model,
            'effort' => $chosenEffort ?? ($this->effort)($scope),
            'usage' => $spent === null ? null : ['day' => round($spent, 4)],
            'context' => !$agentOwner ? null : $this->context($place === null ? $id : $this->conversations->openId($place->messenger, $place->chatId, $place->threadId)),
            'choice' => $this->chatModel === null ? null : ['model' => $chosen, 'effort' => $chosenEffort],
        ];
    }

    /**
     * How much of its context the open conversation of the chat took in its last call, and the tokens at which it is
     * compacted — the percent of the volume the conversation may hold, over the prompt and the tools, as the compactor
     * counts it. Null — no conversation, or no call recorded yet; only read, nothing is written.
     *
     * spec: brief/agent-loop.md#объём-беседы-и-порог-сжатия
     *
     * @return ?array{used: int, limit: int}
     */
    private function context(?int $conversationId): ?array {
        if ($conversationId === null || $this->lastPrompt === null || $this->limits === null || $this->windowOf === null) {
            return null;
        }
        $last = ($this->lastPrompt)($conversationId);
        if ($last === null) {
            return null;
        }
        [$tokens, $percent] = ($this->limits)($conversationId);
        $window = max(1, ($this->windowOf)($last['model']));
        $full = $this->fullWindowOf === null ? $window : max(1, ($this->fullWindowOf)($last['model']));
        return ['used' => $last['tokens'], 'limit' => ContextBudget::compactsAt($full, ContextBudget::window($window, $tokens), $percent, $last['fixed'] ?? 0)];
    }
}
