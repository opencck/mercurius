<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Media;

use function Mercurius\I18n\t;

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
        /** the answer ended at its limit: the text is a part of it */
        public readonly bool $cut = false,
        public readonly int $outputTokens = 0,
    ) {}

    /** The words of the application about an answer that is not whole; null — it is. */
    public function notice(): ?string {
        return $this->cut ? sprintf(t('tool.media.cut_note'), $this->outputTokens) : null;
    }

    /** The text for a reader that gets nothing but it; null — there is none. */
    public function marked(): ?string {
        $notice = $this->notice();
        return $this->text === null || $notice === null ? $this->text : $notice . "\n" . $this->text;
    }
}
