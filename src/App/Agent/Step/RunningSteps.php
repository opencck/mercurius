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

    /** @var array<int, array<string, array{id: string, chat: string, info: StepInfo, feed: bool}>> run => call => step */
    private array $runs = [];
    /** @var array<int, int> run => steps that ended */
    private array $done = [];
    /** @var array<int, string> the run of a subagent => the address its steps are kept under: it is read before its first step ends */
    private array $chats = [];

    /**
     * @param string $chat the address the steps of the run are kept under
     * @param bool $inFeed the feed of the chat shows it; false — a step of a subagent, read by its run alone
     * @param int $before the steps that ended before this one: a run goes on after a restart, which this memory does not outlive
     */
    public function began(int $run, string $callId, StepInfo $info, string $chat, int $before = 0, bool $inFeed = true): void {
        $this->done[$run] = max($this->done[$run] ?? 0, $before);
        $steps = $this->runs[$run] ?? [];
        $steps[$callId] = ['id' => StepKey::of($run, $callId), 'chat' => $chat, 'info' => $info->since === null ? $info->startedAt(time()) : $info, 'feed' => $inFeed];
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
        unset($this->runs[$run], $this->done[$run], $this->chats[$run]);
    }

    /** A run nobody sees in a feed has begun. */
    public function opened(int $run, string $chat): void {
        $this->chats[$run] = $chat;
        if (count($this->chats) > self::RUNS) {
            unset($this->chats[array_key_first($this->chats)]);
        }
    }

    /** Whether a run nobody sees in a feed goes on: until its last step is kept, which is after the run has ended. */
    public function isOpened(int $run): bool {
        return isset($this->chats[$run]);
    }

    public function has(int $run, string $callId): bool {
        return isset($this->runs[$run][$callId]);
    }

    /** The address the steps of a run that goes on are kept under; null — not known. */
    public function chatOf(int $run): ?string {
        return $this->of($run)[0]['chat'] ?? $this->chats[$run] ?? null;
    }

    /** @param list<array{run: ?int, goal: string, state: string}> $parts what a running call gave to subagents */
    public function setParts(int $run, string $callId, array $parts): void {
        if (isset($this->runs[$run][$callId])) {
            $this->runs[$run][$callId]['info'] = $this->runs[$run][$callId]['info']->withParts($parts);
        }
    }

    /** @return list<array{run: ?int, goal: string, state: string}> */
    public function partsOf(int $run, string $callId): array {
        return isset($this->runs[$run][$callId]) ? $this->runs[$run][$callId]['info']->parts : [];
    }

    /** @return list<array{run: int, call: string, chat: string, parts: list<array{run: ?int, goal: string, state: string}>}> the calls that gave work to subagents and run now */
    public function given(): array {
        $out = [];
        foreach ($this->runs as $run => $steps) {
            foreach ($steps as $call => $step) {
                if ($step['info']->parts !== []) {
                    /** @psalm-suppress RedundantCastGivenDocblockType a key of digits alone is a number to PHP */
                    $out[] = ['run' => $run, 'call' => (string) $call, 'chat' => $step['chat'], 'parts' => $step['info']->parts];
                }
            }
        }
        return $out;
    }

    /** The steps of a run so far, those that go on too. */
    public function count(int $run): int {
        return ($this->done[$run] ?? 0) + count($this->runs[$run] ?? []);
    }

    /** @return list<array{id: string, run: int, info: StepInfo}> the steps that run in a chat, by the address they are kept under */
    public function inChat(string $chat): array {
        $out = [];
        foreach ($this->runs as $run => $steps) {
            foreach ($steps as $step) {
                if ($step['feed'] && $step['chat'] === $chat) {
                    $out[] = ['id' => $step['id'], 'run' => $run, 'info' => $step['info']];
                }
            }
        }
        return $out;
    }

    /** @return list<array{id: string, chat: string, info: StepInfo, feed: bool}> in the order they began */
    public function of(int $run): array {
        return array_values($this->runs[$run] ?? []);
    }
}
