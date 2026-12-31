<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Delegation;

use Closure;
use Mercurius\Messenger\StepInfo;
use OpenCCK\App\Agent\RunObserver;
use OpenCCK\App\Agent\Step\RunningSteps;
use OpenCCK\App\Agent\Step\StepKey;
use OpenCCK\App\Agent\Step\StepOutcome;
use OpenCCK\App\Service\PlaceKind;
use OpenCCK\Domain\Agent\RunStep;
use OpenCCK\Domain\Repository\RunStepRepository;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * What subagents do, for who watches: the steps of their runs, kept under the chat of the orchestrator and out of its
 * feed, and the parts of the call that gave the work away — each with its run and its state, told to the chat at every
 * change. Nothing here stops the work: what was not kept or told is logged.
 *
 * spec: brief/client-app.md#ход-субагента
 * ref: references/hermes-agent/tools/delegate_tool_progress.py@e96221fa:L461-L480 (_build_child_progress_callback) — the progress of
 *      a child is relayed to the display of its parent; here it is kept apart, and the chat gets only the state of a part
 */
final class SubagentSteps {
    private const GOAL_MAX = 300;

    /** @var array<string, array{chat: string, parts: array<int, array{run: ?int, goal: string, state: string}>}> by the key of the step */
    private array $calls = [];

    /**
     * @param Closure(int): ?string $chatOf the address the steps of a conversation are kept under; null — nobody watches it
     * @param Closure(string, array<string, mixed>): void $tell sends an event to a chat
     */
    public function __construct(
        private readonly RunStepRepository $kept,
        private readonly RunningSteps $running,
        private readonly Closure $chatOf,
        private readonly Closure $tell,
        private readonly LoggerInterface $logger,
    ) {}

    /** @var (Closure(int): void)|null */
    private ?Closure $watch = null;

    /**
     * Told of every change of the parts: the panels of subagents show them too.
     *
     * spec: brief/client-app.md#события-панелей
     * @param Closure(int): void $changed gets the run that gave the work
     */
    public function watch(Closure $changed): void {
        $this->watch = $changed;
    }

    /** Who watches a run of a subagent; null — nobody does. */
    public function observer(int $run, int $conversation): ?RunObserver {
        $chat = $this->chat($conversation);
        if ($chat === null) {
            return null;
        }
        $this->running->opened($run, $chat);
        return new SubagentObserver($this->kept, $this->running, $chat, $this->logger);
    }

    /** The run of a subagent works no more, however it ended. */
    public function ended(int $run): void {
        $this->running->over($run);
    }

    /**
     * Parts are about to run; those that ended before a restart are kept as they were.
     *
     * @param array<int, string> $goals position (from 1) => what the part is about
     */
    public function begin(int $run, string $callId, int $conversation, array $goals): void {
        $chat = $this->chat($conversation);
        if ($chat === null || $callId === '' || $goals === []) {
            return;
        }
        $parts = $this->known($run, $callId);
        foreach ($goals as $position => $goal) {
            $parts[$position] = ['run' => $parts[$position]['run'] ?? null, 'goal' => StepOutcome::line($goal, self::GOAL_MAX), 'state' => 'waiting'];
        }
        ksort($parts);
        $this->calls[StepKey::of($run, $callId)] = ['chat' => $chat, 'parts' => $parts];
        $this->changed($run, $callId);
    }

    /** @param int|null $of the run of the part; null — as it was */
    public function part(int $run, string $callId, int $position, string $state, ?int $of = null): void {
        $key = StepKey::of($run, $callId);
        $part = $this->calls[$key]['parts'][$position] ?? null;
        if ($part === null) {
            return;
        }
        if ($of !== null) {
            // before it is told: the part is opened as soon as it is seen
            $this->running->opened($of, $this->calls[$key]['chat']);
        }
        $this->calls[$key]['parts'][$position] = ['run' => $of ?? $part['run'], 'goal' => $part['goal'], 'state' => $state];
        $this->changed($run, $callId);
    }

    /** Nobody runs the parts any more: what had not ended is stopped. */
    public function over(int $run, string $callId, int $conversation): void {
        $key = StepKey::of($run, $callId);
        if (!isset($this->calls[$key])) {
            $chat = $this->chat($conversation);
            $parts = $chat === null ? [] : $this->known($run, $callId);
            if ($chat === null || $parts === []) {
                return;
            }
            $this->calls[$key] = ['chat' => $chat, 'parts' => $parts];
        }
        $open = false;
        foreach ($this->calls[$key]['parts'] as $position => $part) {
            if (in_array($part['state'], ['waiting', 'running'], true)) {
                $this->calls[$key]['parts'][$position] = ['run' => $part['run'], 'goal' => $part['goal'], 'state' => 'stopped'];
                $open = true;
            }
        }
        if ($open) {
            $this->changed($run, $callId);
        }
        $parts = $this->now($key) ?? [];
        unset($this->calls[$key]);
        try {
            // the message over the call was deleted while the parts ran: what they wrote since goes too
            if (!$this->running->has($run, $callId) && !$this->kept->setParts($run, $callId, $parts)) {
                $this->kept->forgetParts($run, $callId);
            }
        } catch (Throwable $e) {
            $this->logger->warning('The steps of a deleted delegation were not dropped', ['run' => $run, 'error' => $e::class]);
        }
    }

    /** The running call has the parts at once, its kept step when there is one, the chat last: a page read after the event has them. */
    private function changed(int $run, string $callId): void {
        $key = StepKey::of($run, $callId);
        $call = $this->calls[$key] ?? null;
        if ($call === null) {
            return;
        }
        $parts = array_values($call['parts']);
        $this->running->setParts($run, $callId, $parts);
        try {
            $this->kept->setParts($run, $callId, $parts);
            // parts run side by side: what another one changed meanwhile is told by it, and its write may have come first
            $now = $this->now($key) ?? $parts;
            if ($now !== $parts) {
                $this->kept->setParts($run, $callId, $now);
            }
            ($this->tell)($call['chat'], ['type' => 'step.parts', 'step' => $key, 'parts' => PlaceKind::shared($call['chat']) ? StepInfo::partsForEveryone($now) : $now]);
            if ($this->watch !== null) {
                ($this->watch)($run);
            }
        } catch (Throwable $e) {
            $this->logger->warning('The parts of a delegation were not told', ['run' => $run, 'error' => $e::class]);
        }
    }

    /** @return list<array{run: ?int, goal: string, state: string}>|null */
    private function now(string $key): ?array {
        return isset($this->calls[$key]) ? array_values($this->calls[$key]['parts']) : null;
    }

    private function chat(int $conversation): ?string {
        try {
            return ($this->chatOf)($conversation);
        } catch (Throwable $e) {
            $this->logger->warning('The chat of a subagent is not known', ['conversation' => $conversation, 'error' => $e::class]);
            return null;
        }
    }

    /** @return array<int, array{run: ?int, goal: string, state: string}> by position, as the step of the call keeps them */
    private function known(int $run, string $callId): array {
        try {
            $steps = array_filter($this->kept->ofRun($run), static fn(RunStep $s): bool => $s->callId === $callId);
        } catch (Throwable $e) {
            $this->logger->warning('The parts of a delegation were not read', ['run' => $run, 'error' => $e::class]);
            return [];
        }
        $out = [];
        foreach ($steps as $step) {
            /** @var list<array{run: ?int, goal: string, state: string}> $parts */
            $parts = is_array($step->info['parts'] ?? null) ? $step->info['parts'] : [];
            foreach ($parts as $i => $part) {
                $out[$i + 1] = $part;
            }
        }
        return $out;
    }
}
