<?php

declare(strict_types=1);

namespace OpenCCK\Test\Tools;

/**
 * One rule of the glossary check: a pattern of a word that is not written without a qualifier, and where it is looked for.
 *
 * spec: brief/glossary.md#правила-проверки
 */
final class GlossaryRule {
    /**
     * @param list<string> $scopes spec, ru, en, code
     * @param string $pattern a PCRE pattern without delimiters
     * @param ?string $except a pattern cut out of the line before the search
     */
    public function __construct(
        public readonly string $id,
        public readonly array $scopes,
        public readonly string $pattern,
        public readonly ?string $except,
    ) {}
}
