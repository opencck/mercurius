<?php

declare(strict_types=1);

namespace OpenCCK\App\Memory;

/**
 * Texts of facts forgotten a moment ago. A summary that a model was writing meanwhile was made from the old texts and
 * is saved after the stores were cleaned: it is cleaned here first. Kept in the memory of the process only and for a
 * short time, since a list of what was forgotten would itself be a copy of it.
 *
 * spec: brief/memory.md#запись-сведения-о-людях-и-забывание
 */
final class ForgottenTexts {
    /** longer than a summary may take with both of its models */
    private const SECONDS = 900;
    /** forgetting everything brings three entries for each wording of each fact */
    private const MAX = 2000;

    /** @var list<array{string, string, int}> text, what stands for it, until when */
    private array $texts = [];

    /** @param (\Closure(): int)|null $clock */
    public function __construct(private readonly ?\Closure $clock = null) {}

    public function remember(string $text, string $replacement): void {
        if ($text === '') {
            return;
        }
        $this->texts = array_slice([...$this->fresh(), [$text, $replacement, $this->now() + self::SECONDS]], -self::MAX);
    }

    public function apply(string $text): string {
        $this->texts = $this->fresh();
        foreach ($this->texts as [$forgotten, $replacement, $_]) {
            $text = str_replace($forgotten, $replacement, $text);
        }
        return $text;
    }

    /** @return list<array{string, string, int}> */
    private function fresh(): array {
        $now = $this->now();
        return array_values(array_filter($this->texts, static fn(array $t): bool => $t[2] > $now));
    }

    private function now(): int {
        return $this->clock === null ? time() : ($this->clock)();
    }
}
