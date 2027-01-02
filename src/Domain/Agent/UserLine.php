<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * A message of the user's role as it is kept: the text the model got, what people said in it and what it is.
 *
 * spec: brief/agent-loop.md#слова-человека
 */
final class UserLine {
    public function __construct(
        public readonly string $content,
        /** '' — nobody's words; null — not told */
        public readonly ?string $words = null,
        /** a kind of MessageView; null — not told */
        public readonly ?string $kind = null,
    ) {}
}
