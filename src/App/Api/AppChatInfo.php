<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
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
     */
    public function __construct(
        private readonly AppChatRepository $chats,
        private readonly ProjectRepository $projects,
        private readonly ConversationRepository $conversations,
        private readonly ConversationContexts $contexts,
        private readonly Closure $effort,
        private readonly Closure $model,
        private readonly Closure $spentToday,
    ) {}

    /** @return array{project: ?int, model: ?string, effort: ?string, usage: ?array{day: float}} */
    public function of(Member $m, string $chat): array {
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
        if (!$m->isAgentOwner()) {
            return ['project' => $project, 'model' => null, 'effort' => null, 'usage' => null];
        }
        // a place and a shared chat take the scope of their project; a private chat — the context of its conversation,
        // and without one yet the member's own
        if ($shared) {
            $scope = $project === null ? null : EffortScope::project($project);
        } else {
            $scope = $meta === null ? EffortScope::member($m->id) : $this->contexts->effortScope($meta, $m);
        }
        $spent = ($this->spentToday)();
        $model = ($this->model)();
        return [
            'project' => $project,
            // an unset model is no model
            'model' => $model === null || $model === '' ? null : $model,
            'effort' => ($this->effort)($scope),
            'usage' => $spent === null ? null : ['day' => round($spent, 4)],
        ];
    }
}
