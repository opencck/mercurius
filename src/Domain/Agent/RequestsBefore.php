<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * What the store knows of the earlier calls of a conversation.
 *
 * spec: brief/operations.md#наблюдение-запроса-и-причина-промаха-кеша
 */
final class RequestsBefore {
    /**
     * @param ObservedRequest|null $last the last usual request to the model asked about
     * @param bool $any whether the loop called a model in the conversation at all
     * @param bool $other whether another model was observed in it
     */
    public function __construct(
        public readonly ?ObservedRequest $last = null,
        public readonly bool $any = false,
        public readonly bool $other = false,
    ) {}
}
