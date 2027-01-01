<?php

declare(strict_types=1);

namespace OpenCCK\App\Memory;

use Mercurius\Memory\Domain\Fact;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\TranscriptRepository;

use function Mercurius\I18n\t;

/**
 * Takes the texts of a forgotten fact out of the stored conversations: the lines of recall, the arguments of calls and
 * the summaries of compactions, in every wording the fact ever had.
 *
 * spec: brief/memory.md#запись-сведения-о-людях-и-забывание
 */
final class FactForgetting {
    /** a shorter text stands in summaries that have nothing to do with the fact: only its line with the number goes */
    public const BARE_LEAST = 12;

    public function __construct(
        private readonly TranscriptRepository $transcript,
        private readonly ConversationRepository $conversations,
        private readonly ForgottenTexts $forgotten,
    ) {}

    /** @param list<string> $wordings */
    public function clean(Fact $fact, array $wordings): void {
        $gone = t('memory.forgotten');
        $line = static fn(string $text): string => sprintf('[#%d] %s', $fact->id, $text);
        foreach ($wordings as $text) {
            $pairs = [[$line($text), $line($gone)], ...(mb_strlen($text) >= self::BARE_LEAST ? [[$text, $gone]] : [])];
            // first here: a summary saved from now on is clean, one saved before is in the store for the lines below
            foreach ($pairs as [$from, $to]) {
                $this->forgotten->remember($from, $to);
            }
            foreach ($pairs as [$from, $to]) {
                $this->conversations->redactSummaries($from, $to);
            }
            $this->transcript->redact($line($text), $line($gone));
            $this->transcript->redactCalls($text, $gone);
        }
    }
}
