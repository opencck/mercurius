<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use DomainException;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Agent\Model\ChatModels;
use OpenCCK\App\Agent\Model\ReasoningEfforts;
use OpenCCK\App\Service\ChatChoices;
use OpenCCK\Domain\Entity\Member;

/**
 * The model and the thinking effort of a chat for the client app: what can be chosen, what is chosen, and the choice itself. A chat of the app
 * is kept under its own id, a place of a messenger — under the place, so the conversations of either find the choice
 * by where they run. Whether the member reads the chat and may choose is AppProtocol's check.
 *
 * spec: brief/models.md#модель-чата
 * spec: brief/client-app.md#сведения-для-шапки-чата
 */
final class AppChatModel {
    public const TEXT = ChatModels::TEXT;
    /** @param ?ChatChoices $choices the effort of a chat; null — only the model is chosen */
    public function __construct(private readonly ChatModels $models, private readonly ?ChatChoices $choices = null, private readonly ?\OpenCCK\App\Agent\Context\ChatCompactionPoints $compaction = null, private readonly ?\OpenCCK\App\Agent\Context\LevelPoints $levels = null) {}

    public function setsCompaction(): bool {
        return $this->compaction !== null;
    }

    /**
     * spec: brief/agent-loop.md#точка-сжатия-чата
     *
     * @throws DomainException not a value
     */
    public function setCompaction(Member $by, string $chat, ?string $value): void {
        $compaction = $this->compaction ?? throw new DomainException('compaction');
        [$messenger, $chatId, $threadId] = self::place($chat);
        $compaction->choose($by, $messenger, $chatId, $threadId, $value);
    }

    /**
     * The value of all private chats of the member, in place of the value of this one.
     *
     * spec: brief/agent-loop.md#уровни-точки-сжатия
     *
     * @throws DomainException not a value, or no right to one so high
     */
    public function setOwnCompaction(Member $by, string $chat, ?string $value): void {
        $levels = $this->levels ?? throw new DomainException('compaction');
        $levels->set($by, \OpenCCK\Domain\Repository\ContextLimitRepository::MEMBER, $by->id, $value ?? '');
        $this->setCompaction($by, $chat, null);
    }

    /** The effort chosen for the chat; null — by the roles. */
    public function effort(string $chat): ?string {
        return $this->choices?->effort(...self::place($chat));
    }

    /**
     * @return array{effort: ?string}
     * @throws DomainException not a level
     */
    public function setEffort(Member $by, string $chat, ?string $effort): array {
        $choices = $this->choices ?? throw new DomainException('effort');
        [$messenger, $chatId, $threadId] = self::place($chat);
        return ['effort' => $choices->chooseEffort($by, $messenger, $chatId, $threadId, $effort)];
    }

    /** @return array{string, string, string} the messenger, the chat and the thread the conversations of the chat run in */
    public static function place(string $chat): array {
        $place = AppPlaces::parse($chat);
        return $place === null ? [WebsocketMessenger::NAME, $chat, ''] : [$place->messenger, $place->chatId, $place->threadId];
    }

    /** The model chosen for the chat; null — by the roles. */
    public function choice(string $chat): ?string {
        return $this->models->choice(...self::place($chat));
    }

    /**
     * What can be chosen and what is chosen: the text models with their roles, the efforts, and each other category
     * that has a model now with its list and its choice.
     *
     * spec: brief/models.md#модель-чата-по-категориям
     *
     * @return array{items: list<array{model: string, roles: list<string>}>, choice: ?string, efforts: list<string>, effort: ?string, categories: list<array{category: string, items: list<string>, choice: ?string}>}
     */
    public function list(string $chat): array {
        $place = self::place($chat);
        $categories = [];
        foreach ($this->models->categories() as $category) {
            $categories[] = ['category' => $category, 'items' => $this->models->listOf($category), 'choice' => $this->models->choiceIn($category, ...$place)];
        }
        return [
            'items' => $this->models->available(), 'choice' => $this->choice($chat),
            'efforts' => $this->choices === null ? [] : ReasoningEfforts::LEVELS, 'effort' => $this->effort($chat),
            'categories' => $categories,
        ];
    }

    /**
     * @return array{model: ?string}
     * @throws DomainException the model cannot be chosen
     */
    public function set(Member $by, string $chat, ?string $model, string $category = self::TEXT): array {
        [$messenger, $chatId, $threadId] = self::place($chat);
        return ['model' => $category === self::TEXT
            ? $this->models->choose($by, $messenger, $chatId, $threadId, $model)
            : $this->models->chooseIn($by, $category, $messenger, $chatId, $threadId, $model)];
    }
}
