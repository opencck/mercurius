<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Model;

use Closure;
use DomainException;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\ChatModelRepository;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\TranscriptRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function Mercurius\I18n\t;

/**
 * The model of a chat: an owner of the agent picks one of the models of the text lists for a chat, and its
 * conversations are led by it; without a choice the chat goes by the roles ("auto"). The choice belongs to the place
 * of the chat, so it outlives /new. A model that left the lists is no choice any more.
 *
 * spec: brief/models.md#модель-чата
 * ref: references/hermes-agent/gateway/slash_commands_model.py@e96221fa:L212-L300 (_record_model_switch) — hermes keeps
 *      the model a session was switched to beside the session and restores it after a restart; here the choice is of
 *      the chat, not of one conversation, and only a model of the lists can be chosen
 */
final class ChatModels {
    /**
     * @param Closure(): string $mainModel the model of the main role: where a chat goes back to on "auto"
     * @param (Closure(ModelRef): bool)|null $usable whether a listed model can lead a conversation now (its provider
     *        answers, it calls tools); null — every listed one can
     */
    public function __construct(
        private readonly ChatModelRepository $store,
        private readonly ModelLists $lists,
        private readonly ConversationRepository $conversations,
        private readonly Closure $mainModel,
        private readonly ?Closure $usable = null,
        private readonly ?TranscriptRepository $transcript = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * The models a chat can be given: those of the text lists, each once, with the roles it is listed for.
     *
     * @return list<array{model: string, roles: list<string>}>
     */
    public function available(): array {
        $found = [];
        foreach (array_keys(ModelLists::TEXT) as $role) {
            foreach ($this->lists->of($role) as $model) {
                if ($this->usable !== null && !($this->usable)($model)) {
                    continue;
                }
                $found[(string) $model][] = $role;
            }
        }
        $items = [];
        foreach ($found as $model => $roles) {
            $items[] = ['model' => $model, 'roles' => array_values(array_unique($roles))];
        }
        return $items;
    }

    /** The model chosen for the chat; null — the chat goes by the roles. A choice that left the lists is dropped. */
    public function choice(string $messenger, string $chatId, string $threadId = ''): ?string {
        $model = $this->store->find($messenger, $chatId, $threadId);
        if ($model === null) {
            return null;
        }
        if (!$this->listed($model)) {
            $this->store->delete($messenger, $chatId, $threadId);
            $this->logger->notice('The model of a chat left the lists; the chat goes by the roles again', ['messenger' => $messenger, 'model' => $model]);
            return null;
        }
        return $model;
    }

    /**
     * Gives the chat a model, or with null takes the choice away. A chosen model reaches the open conversation at its
     * next run (RunQueue); taking the choice away moves the open conversation back to the model of the main role here,
     * since nothing else would.
     *
     * @return ?string the choice now
     * @throws DomainException the model is not one of available()
     */
    public function choose(Member $by, string $messenger, string $chatId, string $threadId, ?string $model): ?string {
        if ($model === null) {
            $was = $this->store->find($messenger, $chatId, $threadId);
            if ($was !== null && $this->store->delete($messenger, $chatId, $threadId)) {
                $this->logger->notice('The model of a chat is left to the roles', ['messenger' => $messenger, 'member' => $by->id, 'was' => $was]);
                $this->backToRoles($messenger, $chatId, $threadId, $was);
            }
            return null;
        }
        if (!in_array($model, array_column($this->available(), 'model'), true)) {
            throw new DomainException(t('model.chat.not_available'));
        }
        $this->store->set($messenger, $chatId, $threadId, $model, $by->id);
        $this->logger->notice('A model is chosen for a chat', ['messenger' => $messenger, 'member' => $by->id, 'model' => $model]);
        return $model;
    }

    /** Whether the conversation is of a chat with a chosen model: a change of a role does not move it. */
    public function chosen(int $conversationId): bool {
        return self::chosenIn($this->store, $this->conversations)($conversationId);
    }

    /** @return Closure(int): bool the same question for who has only the stores */
    public static function chosenIn(ChatModelRepository $store, ConversationRepository $conversations): Closure {
        return static function (int $conversationId) use ($store, $conversations): bool {
            $meta = $conversations->meta($conversationId);
            return $meta !== null && $store->find($meta->messenger, $meta->chatId, $meta->threadId) !== null;
        };
    }

    private function listed(string $model): bool {
        foreach (array_keys(ModelLists::TEXT) as $role) {
            foreach ($this->lists->of($role) as $listed) {
                if ((string) $listed === $model) {
                    return true;
                }
            }
        }
        return false;
    }

    private function backToRoles(string $messenger, string $chatId, string $threadId, string $was): void {
        $id = $this->conversations->openId($messenger, $chatId, $threadId);
        $meta = $id === null ? null : $this->conversations->meta($id);
        $main = ($this->mainModel)();
        if ($id === null || $meta === null || $meta->model !== $was || $main === '' || $main === $was) {
            return;
        }
        try {
            $this->conversations->switchModel($id, $main);
            // spec: brief/agent-loop.md#смена-модели-беседы — the next model learns the answers above were another's
            $this->transcript?->appendUser($id, null, ModelChangeNote::text($was, $main, t('agent.model_change.chat_auto')));
        } catch (Throwable $e) {
            $this->logger->warning('A conversation did not go back to the model of the main role', ['conversation' => $id, 'error' => $e::class]);
        }
    }
}
