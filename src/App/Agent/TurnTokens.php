<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use Closure;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\RunStatus;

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
    /** turns whose last number is kept */
    private const KEEP = 100;

    /** @var array<int, int> run => bytes written in the call that goes on */
    private array $writing = [];
    /** @var array<int, int> run => the number last told */
    private array $told = [];
    /** @var array<int, int> run => the tokens the models wrote, as last told */
    private array $toldWritten = [];

    /**
     * @param Closure(int): int $recorded the budget tokens of the recorded calls of a run and of the runs below it
     * @param (Closure(int): int)|null $written the tokens the models wrote in those calls
     */
    public function __construct(private readonly Closure $recorded, private readonly ?Closure $written = null) {}

    public function wrote(int $run, string $text): void {
        $this->writing[$run] = ($this->writing[$run] ?? 0) + strlen($text);
    }

    /** The call ended: what it took is recorded now. */
    public function called(int $run): void {
        unset($this->writing[$run]);
    }

    /**
     * While the turn goes on, never less than was told before: a call that broke off is recorded with nothing, and the
     * number would go back. A finished turn has its exact number.
     */
    public function of(Run $run): int {
        $now = max($run->tokensUsed, ($this->recorded)($run->id)) + intdiv($this->writing[$run->id] ?? 0, self::BYTES);
        return self::grown($this->told, $run, $now);
    }

    /** The tokens the models wrote in the turn, by the same rules. */
    public function written(Run $run): int {
        $now = ($this->written === null ? 0 : ($this->written)($run->id)) + intdiv($this->writing[$run->id] ?? 0, self::BYTES);
        return self::grown($this->toldWritten, $run, $now);
    }

    /** @param array<int, int> $kept */
    private static function grown(array &$kept, Run $run, int $now): int {
        $told = $kept[$run->id] ?? 0;
        unset($kept[$run->id]);
        if ($run->status !== RunStatus::Running && $run->status !== RunStatus::WaitingApproval) {
            return $now;
        }
        $now = max($now, $told);
        $kept[$run->id] = $now;
        if (count($kept) > self::KEEP) {
            unset($kept[array_key_first($kept)]);
        }
        return $now;
    }
}
