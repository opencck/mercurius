<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use DomainException;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Agent\Model\ChatModels;
use OpenCCK\Domain\Entity\Member;

/**
 * The model of a chat for the client app: what can be chosen, what is chosen, and the choice itself. A chat of the app
 * is kept under its own id, a place of a messenger — under the place, so the conversations of either find the choice
 * by where they run. Whether the member reads the chat and may choose is AppProtocol's check.
 *
 * spec: brief/models.md#модель-чата
 * spec: brief/client-app.md#сведения-для-шапки-чата
 */
final class AppChatModel {
    public function __construct(private readonly ChatModels $models) {}

    /** @return array{string, string, string} the messenger, the chat and the thread the conversations of the chat run in */
    public static function place(string $chat): array {
        $place = AppPlaces::parse($chat);
        return $place === null ? [WebsocketMessenger::NAME, $chat, ''] : [$place->messenger, $place->chatId, $place->threadId];
    }

    /** The model chosen for the chat; null — by the roles. */
    public function choice(string $chat): ?string {
        return $this->models->choice(...self::place($chat));
    }

    /** @return array{items: list<array{model: string, roles: list<string>}>, choice: ?string} */
    public function list(string $chat): array {
        return ['items' => $this->models->available(), 'choice' => $this->choice($chat)];
    }

    /**
     * @return array{model: ?string}
     * @throws DomainException the model cannot be chosen
     */
    public function set(Member $by, string $chat, ?string $model): array {
        [$messenger, $chatId, $threadId] = self::place($chat);
        return ['model' => $this->models->choose($by, $messenger, $chatId, $threadId, $model)];
    }
}
