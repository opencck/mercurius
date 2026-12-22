<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Model;

use Closure;
use InvalidArgumentException;
use OpenCCK\App\Service\ChatChoices;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Entity\Member;

/**
 * The models a member can choose for the suggestion of the next message: the list the owner of the agent made for it,
 * and while it is empty the text models — for who may choose a model of a chat.
 *
 * spec: brief/models.md#модели-подсказки
 */
final class SuggestModels {
    /** @param Closure(ModelRef): bool $usable whether the provider of a model is there now */
    public function __construct(
        private readonly ModelLists $lists,
        private readonly ChatModels $texts,
        private readonly Closure $usable,
    ) {}

    /** @return list<string> */
    public function of(Member $member): array {
        $names = $this->lists->other(ModelLists::SUGGEST);
        if ($names === []) {
            return ChatChoices::may($member) ? array_column($this->texts->available(), 'model') : [];
        }
        $found = [];
        foreach ($names as $name) {
            try {
                $ref = ModelRef::parse($name);
            } catch (InvalidArgumentException) {
                continue;
            }
            if (($this->usable)($ref)) {
                $found[(string) $ref] = true;
            }
        }
        return array_keys($found);
    }

    /** The chosen model if the member can still have it; null — the model of the chat. */
    public function chosen(Member $member, ?string $model): ?string {
        return $model !== null && in_array($model, $this->of($member), true) ? $model : null;
    }
}
