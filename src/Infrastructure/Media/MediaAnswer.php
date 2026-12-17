<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Media;

/** What a media model said (null — it did not), why not, which model it was, and the time of its words if asked. */
final class MediaAnswer {
    /**
     * @param list<array{word: string, start: float, end: float}> $words the words of speech with their time; empty — the
     *        model gave none
     */
    public function __construct(
        public readonly ?string $text,
        public readonly ?string $error,
        public readonly string $model,
        public readonly array $words = [],
    ) {}
}
