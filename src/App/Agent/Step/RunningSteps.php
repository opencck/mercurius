<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Step;

use Mercurius\Messenger\StepInfo;

/**
 * The steps that run right now, for who watches a run that goes on: a finished step is kept in the base, one that has
 * begun and not ended is known only to the process that runs it. Lost with the process, as the step itself.
 *
 * spec: brief/client-app.md#подробности-шага
 */
final class RunningSteps {
    /** steps of one run at a time: calls of one turn run side by side */
    public const OF_RUN = 16;
    /** runs at a time; a run that never told its end gives way to a newer one */
    public const RUNS = 500;

    /** @var array<int, array<string, array{id: string, chat: string, info: StepInfo}>> run => call => step */
    private array $runs = [];
    /** @var array<int, int> run => steps that ended */
    private array $done = [];
    private int $last = 0;

    /**
     * @param string $chat the address the steps of the run are kept under
     * @param int $before the steps that ended before this one: a run goes on after a restart, which this memory does not outlive
     */
    public function began(int $run, string $callId, StepInfo $info, string $chat, int $before = 0): void {
        $this->done[$run] = max($this->done[$run] ?? 0, $before);
        $steps = $this->runs[$run] ?? [];
        $steps[$callId] = ['id' => 'r' . ++$this->last, 'chat' => $chat, 'info' => $info];
        $this->runs[$run] = array_slice($steps, -self::OF_RUN, null, true);
        if (count($this->runs) > self::RUNS) {
            unset($this->runs[array_key_first($this->runs)]);
        }
        if (count($this->done) > self::RUNS) {
            unset($this->done[array_key_first($this->done)]);
        }
    }

    public function ended(int $run, string $callId): void {
        $this->done[$run] = ($this->done[$run] ?? 0) + (isset($this->runs[$run][$callId]) ? 1 : 0);
        if (count($this->done) > self::RUNS) {
            unset($this->done[array_key_first($this->done)]);
        }
        unset($this->runs[$run][$callId]);
        if (($this->runs[$run] ?? []) === []) {
            unset($this->runs[$run]);
        }
    }

    public function over(int $run): void {
        unset($this->runs[$run], $this->done[$run]);
    }

    /** The steps of a run so far, those that go on too. */
    public function count(int $run): int {
        return ($this->done[$run] ?? 0) + count($this->runs[$run] ?? []);
    }

    /** @return list<array{id: string, chat: string, info: StepInfo}> in the order they began */
    public function of(int $run): array {
        return array_values($this->runs[$run] ?? []);
    }
}
