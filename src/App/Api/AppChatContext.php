<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use DomainException;
use OpenCCK\App\Service\ConversationContext;
use OpenCCK\App\Service\ConversationContexts;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Messenger\AppChat;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Domain\Repository\AppChatRepository;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\ProjectRepository;

/**
 * The context of the conversation of a private chat of the client app, as a choice: what /context does by a command.
 * A chat others read (a shared chat, a place of a messenger) has no context of its own — it works in its project.
 *
 * spec: brief/client-app.md#контекст-беседы-в-клиентском-приложении
 *
 * @phpstan-type Item array{id: string, kind: string, project: ?int, title: string}
 */
final class AppChatContext {
    public function __construct(
        private readonly ConversationContexts $contexts,
        private readonly ConversationRepository $conversations,
        private readonly AppChatRepository $chats,
        private readonly ProjectRepository $projects,
    ) {}

    /** Whether the chat has a context of its conversation to switch: a private chat of the app. */
    public function switchable(string $chat): bool {
        return str_starts_with($chat, WebsocketMessenger::NAME . ':') && ConversationContexts::isPrivate($chat);
    }

    /**
     * The context the chat works in now, without opening a conversation; null — the chat has none to switch.
     *
     * @return ?Item
     */
    public function current(Member $m, string $chat): ?array {
        if (!$this->switchable($chat)) {
            return null;
        }
        $id = $this->conversations->openId(WebsocketMessenger::NAME, $chat);
        $meta = $id === null ? null : $this->conversations->meta($id);
        if ($meta !== null) {
            return self::item($this->contexts->current($meta, $m)[0]);
        }
        // no conversation yet: a private chat of a project opens in its project, every other in the member's own
        $project = $this->projectOf($m, $chat);
        return self::item($project === null ? ConversationContext::personal() : ConversationContext::project($project));
    }

    /**
     * @return array{items: list<Item>, current: string}
     * @throws DomainException the chat has no context to switch
     */
    public function list(Member $m, string $chat): array {
        $current = $this->current($m, $chat) ?? throw new DomainException('context: not a private chat');
        $items = [self::item(ConversationContext::personal())];
        if ($m->isAgentOwner()) {
            $items[] = self::item(ConversationContext::global());
        }
        foreach ($this->contexts->choices($m) as $project) {
            $items[] = self::item(ConversationContext::project($project));
        }
        return ['items' => $items, 'current' => $current['id']];
    }

    /**
     * @return array{context: string}
     * @throws DomainException not a context this member may take here
     */
    public function set(Member $m, string $chat, string $context): array {
        if (!$this->switchable($chat)) {
            throw new DomainException('context: not a private chat');
        }
        $target = match (true) {
            $context === ConversationContext::PERSONAL, $context === ConversationContext::GLOBAL => $context,
            preg_match('/^project:([1-9][0-9]{0,17})$/D', $context, $found) === 1 => $found[1],
            default => throw new DomainException('context: personal, global or project:<number>'),
        };
        [$done, $answer] = $this->contexts->switchTo($m, WebsocketMessenger::NAME, $chat, $target);
        if (!$done) {
            throw new DomainException($answer);
        }
        return ['context' => $context];
    }

    /** The project a private chat of a project opens its conversation in, while its creator still has it. */
    private function projectOf(Member $m, string $chat): ?Project {
        $id = AppChat::idOf($chat);
        $projectId = $id === null ? null : $this->chats->find($id)?->projectId;
        $project = $projectId === null ? null : $this->projects->find($projectId);
        return $project !== null && $project->levelOf($m, $this->projects->memberLevel($project->id, $m->id)) !== null ? $project : null;
    }

    /** @return Item */
    private static function item(ConversationContext $c): array {
        return [
            'id' => $c->context() ?? ConversationContext::PERSONAL,
            'kind' => $c->kind,
            'project' => $c->project?->id,
            'title' => $c->kind === ConversationContext::PROJECT ? ($c->project->name ?? '') : $c->title(),
        ];
    }
}
