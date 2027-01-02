<?php

declare(strict_types=1);

namespace OpenCCK\TextEdit;

/** A text after its edits. */
final class Applied {
    /**
     * @param list<array{line: int, count: int, how: string}> $spots per edit: the line of its first place, how many places and the way
     *        they were found; no place and `applied` — the edit was in the text already
     */
    public function __construct(
        public readonly string $text,
        public readonly array $spots,
        public readonly bool $changed,
    ) {}
}
