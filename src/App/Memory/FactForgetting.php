<?php

declare(strict_types=1);

namespace OpenCCK\App\Memory;

use Amp\TimeoutCancellation;
use Closure;
use Mercurius\Memory\Domain\ConsolidationJournal;
use Mercurius\Memory\Domain\ForgettingJob;
use Mercurius\Memory\Domain\MemoryStore;
use OpenCCK\App\Agent\ContextMemory;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\ExperienceRepository;
use OpenCCK\Domain\Repository\ForgetMarkRepository;
use OpenCCK\Domain\Repository\MemoryRuleRepository;
use OpenCCK\Domain\Repository\TraceRepository;
use OpenCCK\Domain\Repository\TranscriptRepository;

use function Mercurius\I18n\t;

/**
 * Takes the texts of a forgotten fact out of everything the application keeps, in every wording the fact ever had: the
 * lines of recall, the calls and their previews, the summaries, the traces, the experience, the nightly reports, the
 * always-in-context layer and the memory file of the place. The words of the conversation itself stay. Each step may be
 * repeated: the queue of forgetting runs it again until it goes through.
 *
 * When two facts became one, nobody asked to forget the text: only the lines with the number of the fact go.
 *
 * spec: brief/memory.md#забывание
 */
final class FactForgetting {
    /** a shorter text stands in places that have nothing to do with the fact: only its line with the number goes */
    public const BARE_LEAST = 12;
    private const FILE_SECONDS = 10;

    public function __construct(
        private readonly TranscriptRepository $transcript,
        private readonly ConversationRepository $conversations,
        private readonly ForgottenTexts $forgotten,
        private readonly TraceRepository $traces,
        private readonly ExperienceRepository $experience,
        private readonly ConsolidationJournal $journal,
        private readonly MemoryStore $store,
        private readonly ForgetMarkRepository $marks,
        private readonly MemoryRuleRepository $rules,
        private readonly ?ContextMemory $files = null,
    ) {}

    /** @return array<string, Closure(ForgettingJob): void> */
    public function steps(): array {
        return [
            // first: a collector that starts meanwhile reads nothing said before
            'mark' => $this->mark(...),
            'summaries' => $this->summaries(...),
            'transcripts' => $this->transcripts(...),
            'traces' => $this->traces(...),
            'experience' => $this->experience(...),
            'sleep_reports' => $this->reports(...),
            'core' => $this->core(...),
            'memory_file' => $this->file(...),
        ];
    }

    private function mark(ForgettingJob $job): void {
        if ($job->asked) {
            $this->marks->mark($job->scope);
        }
    }

    private function summaries(ForgettingJob $job): void {
        $pairs = [...self::numbered($job), ...self::bare($job)];
        // here before the store: a summary saved from now on is clean, one saved before is in the store for the lines below
        foreach ($pairs as [$from, $to]) {
            $this->forgotten->remember($from, $to);
        }
        foreach ($pairs as [$from, $to]) {
            $this->conversations->redactSummaries($from, $to);
        }
    }

    private function transcripts(ForgettingJob $job): void {
        foreach (self::numbered($job) as [$from, $to]) {
            $this->transcript->redact($from, $to);
            $this->transcript->redactPreviews($from, $to);
        }
        foreach (self::bare($job) as [$from, $to]) {
            $this->transcript->redactPreviews($from, $to);
        }
        if ($job->asked) {
            foreach ($job->wordings as $text) {
                $this->transcript->redactCalls($text, t('memory.forgotten'));
            }
        }
    }

    private function traces(ForgettingJob $job): void {
        foreach ([...self::numbered($job), ...self::bare($job)] as [$from, $to]) {
            $this->traces->redactPayloads($from, $to);
        }
    }

    private function experience(ForgettingJob $job): void {
        foreach (self::bare($job) as [$from, $to]) {
            $this->experience->redact($from, $to);
        }
    }

    private function reports(ForgettingJob $job): void {
        foreach (self::bare($job) as [$from, $to]) {
            $this->journal->redact($from, $to);
        }
    }

    private function core(ForgettingJob $job): void {
        foreach (self::bare($job) as [$from, $to]) {
            $this->store->redactCore($from, $to);
        }
    }

    /** The kept copies of the rules go first: the notice of a change would show the removed line, and offer it back. */
    private function file(ForgettingJob $job): void {
        $texts = array_column(self::bare($job), 0);
        foreach ($texts as $text) {
            $this->rules->forgetText($text);
        }
        $place = $texts === [] || $this->files === null ? null : $this->files->ofScope($job->scope);
        if ($this->files !== null && $place !== null) {
            $this->files->dropLines($place, $texts, new TimeoutCancellation(self::FILE_SECONDS));
        }
    }

    /**
     * The lines memory itself put into a conversation: as recall writes them and as memory_search and /memory do.
     *
     * @return list<array{string, string}> what to look for and what stands for it
     */
    private static function numbered(ForgettingJob $job): array {
        $pairs = [];
        foreach ($job->wordings as $text) {
            foreach (['[#%d] %s', '#%d %s'] as $line) {
                $pairs[] = [sprintf($line, $job->factId, $text), sprintf($line, $job->factId, t('memory.forgotten'))];
            }
        }
        return $pairs;
    }

    /**
     * The text alone, when it was asked to be forgotten and is long enough to be this fact's.
     *
     * @return list<array{string, string}>
     */
    private static function bare(ForgettingJob $job): array {
        $pairs = [];
        foreach ($job->asked ? $job->wordings : [] as $text) {
            if (mb_strlen($text) >= self::BARE_LEAST) {
                $pairs[] = [$text, t('memory.forgotten')];
            }
        }
        return $pairs;
    }
}
