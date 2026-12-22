<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use Closure;
use OpenCCK\Domain\Agent\Run;

/**
 * The tokens of a turn while it goes on, for the status line of the client app. The run itself knows them only after
 * a call of the model ends, and the spend of its subagents only after all of them finished — so a long turn would show
 * one number for minutes. Counted here: the calls of the run and of its subagents as they are recorded, and the words
 * the model is writing now, estimated.
 *
 * spec: brief/client-app.md#токены-хода
 */
final class TurnTokens {
    /** bytes of a token of text, about: four letters of English, two of Russian */
    private const BYTES = 4;

    /** @var array<int, int> run => bytes written in the call that goes on */
    private array $writing = [];

    /** @param Closure(int): int $recorded the budget tokens of the recorded calls of a run and of the runs below it */
    public function __construct(private readonly Closure $recorded) {}

    public function wrote(int $run, string $text): void {
        $this->writing[$run] = ($this->writing[$run] ?? 0) + strlen($text);
    }

    /** The call ended: what it took is recorded now. */
    public function called(int $run): void {
        unset($this->writing[$run]);
    }

    public function of(Run $run): int {
        return max($run->tokensUsed, ($this->recorded)($run->id)) + intdiv($this->writing[$run->id] ?? 0, self::BYTES);
    }
}
