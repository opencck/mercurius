<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Sandbox;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\Future;
use Amp\NullCancellation;
use Amp\TimeoutCancellation;
use Closure;
use OpenCCK\App\Agent\RunQueue;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use OpenCCK\App\Agent\Tool\OutputCut;
use OpenCCK\App\Agent\Tool\ResultStore;
use OpenCCK\App\Agent\Tool\Sandbox\DaemonTool;
use OpenCCK\App\Agent\Tool\Sandbox\RunCommandTool;
use OpenCCK\App\Agent\Tool\Sandbox\SandboxTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\Domain\Agent\BackgroundCommand;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Agent\StoredToolCall;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\BackgroundCommandRepository;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\RunRepository;
use OpenCCK\Domain\Repository\TranscriptRepository;
use Psr\Log\LoggerInterface;
use Throwable;

use function Amp\async;
use function Amp\delay;
use function Mercurius\I18n\t;

/**
 * The commands that go on after their call: how many there may be, what became of each, and how its end reaches the agent —
 * a note to the run of its author under way, or a new run of theirs. The turn has no more rights than the run that began
 * the command: its mark of outside data and everyone who narrowed it go along.
 *
 * spec: brief/agent-loop.md#фоновые-команды
 * ref: references/hermes-agent/tools/process_registry.py@e96221fa:L1578-L1599 (_publish_finished) — the end comes with the
 *      code, the tail of the output and its owner; there it is a queue in memory and one user, here a row of the database,
 *      with the rights of the run that began it
 * ref: references/hermes-agent/tools/process_registry_checkpoint.py@e96221fa:L21, L85 (_write_checkpoint,
 *      recover_from_checkpoint) — what ran is found again after a restart; here the executor is a container of its own and
 *      knows its processes by key
 */
final class BackgroundCommands {
    public const PER_CONTEXT = 4;
    public const TOTAL = 16;
    /** turns in a row begun by the ends of commands without a word of a person */
    public const CHAIN_MAX = 3;
    public const LIFE_DEFAULT = 3600;
    public const LIFE_MAX = 28_800;
    public const FRAME = 'background command';
    public const DAYS = 14;
    /** characters of the output in a message about a command */
    private const TAIL = 2000;
    private const WAIT = 20;
    private const REVIEW = 30;
    /** seconds an unknown ended command is kept: the call it belongs to may be writing its row */
    private const ORPHAN = 120;

    private ?RunQueue $queue = null;
    private bool $stopping = false;
    private DeferredCancellation $halt;
    /** @var DeferredFuture<null> completed when a command goes to the background */
    private DeferredFuture $added;
    /** @var array<int, Future<BackgroundCommand>> */
    private array $settling = [];
    /** @var array<int, true> commands a call waits for now: it gets their end, not a turn */
    private array $awaited = [];
    /** @var array<int, true> */
    private array $delivering = [];
    /** @var array<string, int> */
    private array $orphans = [];

    /** @param (Closure(string, Member): bool)|null $allowed whether a member may still work in a context; null — always */
    public function __construct(
        private readonly KeepsCommands $sandbox,
        private readonly BackgroundCommandRepository $commands,
        private readonly RunRepository $runs,
        private readonly TranscriptRepository $transcript,
        private readonly ConversationRepository $conversations,
        private readonly MemberRepository $members,
        private readonly LoggerInterface $logger,
        private readonly ?ResultStore $results = null,
        private readonly ?Closure $allowed = null,
    ) {
        $this->halt = new DeferredCancellation();
        $this->added = new DeferredFuture();
    }

    private ?\OpenCCK\App\Machine\MachineKeptCommands $machines = null;

    /** spec: brief/connections.md#фоновая-команда-на-машине */
    public function useMachines(\OpenCCK\App\Machine\MachineKeptCommands $machines): void {
        $this->machines = $machines;
    }

    /** @throws SandboxFailure */
    private function stateOf(BackgroundCommand $command, int $wait, int $bytes, \Amp\Cancellation $cancellation): CommandState {
        if ($command->machineId !== null) {
            return $this->machines?->state($command, $wait, $bytes, $cancellation) ?? new CommandState(CommandState::UNKNOWN, 0);
        }
        return $this->sandbox->commandState($command->holder, self::limits(), $command->key, $wait, $bytes, false, $cancellation);
    }

    /** @throws SandboxFailure */
    private function halt(BackgroundCommand $command): void {
        if ($command->machineId !== null) {
            $this->machines?->stop($command, new NullCancellation());
            return;
        }
        $this->sandbox->commandStop($command->holder, self::limits(), $command->key, new NullCancellation());
    }

    /** @throws SandboxFailure */
    private function forget(BackgroundCommand $command): void {
        if ($command->machineId !== null) {
            $this->machines?->forget($command, new NullCancellation());
            return;
        }
        $this->sandbox->commandForget($command->holder, self::limits(), $command->key, new NullCancellation());
    }

    public function useQueue(RunQueue $queue): void {
        $this->queue = $queue;
    }

    /** The key of a call for the executor: made of the run and the call, never of what the model wrote. */
    public static function key(int $runId, string $callId): string {
        return 'c' . $runId . '-' . substr(hash('sha256', $callId), 0, 16);
    }

    private static function hash(int $holder, string $command, string $cwd): string {
        return hash('sha256', $holder . "\0" . $cwd . "\0" . trim($command));
    }

    /** The same command of this conversation that already runs in the background. */
    public function same(int $conversationId, int $holder, string $command, string $cwd): ?BackgroundCommand {
        $hash = self::hash($holder, $command, $cwd);
        foreach ($this->commands->running() as $running) {
            if ($running->conversationId === $conversationId && $running->commandHash === $hash) {
                return $running;
            }
        }
        return null;
    }

    /** Why no more commands of this run go to the background; null — they may. */
    public function refusal(ToolContext $context): ?string {
        if ($this->commands->depthOf($context->runId) >= self::CHAIN_MAX) {
            return sprintf(t('tool.background_command.chain'), self::CHAIN_MAX);
        }
        $running = $this->commands->running();
        $where = DaemonTool::contextOf($context);
        $here = count(array_filter($running, static fn(BackgroundCommand $c): bool => $c->context === $where));
        return $here >= self::PER_CONTEXT || count($running) >= self::TOTAL ? sprintf(t('tool.background_command.too_many'), self::PER_CONTEXT, self::TOTAL) : null;
    }

    /** Seconds a background command may live: what was asked, within the time of a run of its member. */
    public static function life(?int $asked, ToolContext $context): int {
        return max(1, min($asked ?? self::LIFE_DEFAULT, self::LIFE_MAX, $context->policy->run->runTimeout ?? self::LIFE_DEFAULT));
    }

    /**
     * @param positive-int $seconds
     * @param array<string, string> $env
     * @throws SandboxFailure
     */
    public function exec(ToolContext $context, int $holder, SandboxLimits $limits, string $command, string $cwd, int $seconds, array $env, bool $detach, int $life): CommandOutcome {
        return $this->sandbox->execKept($holder, $limits, $context->callId, self::key($context->runId, $context->callId), $command, $cwd, $seconds, $env, $detach, $life, $context->cancellation);
    }

    /** A command of this call went to the background. */
    public function adopt(ToolContext $context, int $holder, string $command, string $cwd, int $life, int $durationMs, ?int $machineId = null): BackgroundCommand {
        $run = $this->runs->find($context->runId);
        $made = $this->commands->add(
            DaemonTool::contextOf($context),
            $holder,
            $context->member->id,
            $context->conversationId,
            $context->runId,
            $context->callId,
            $machineId === null ? self::key($context->runId, $context->callId) : \OpenCCK\App\Machine\MachineKeptCommands::key($context->runId, $context->callId),
            self::hash($holder, $command, $cwd),
            $run !== null && $this->queue !== null && !$this->queue->chatless($run),
            $this->commands->depthOf($context->runId),
            $life,
            intdiv($durationMs, 1000),
            $machineId,
        );
        $this->logger->info('A command goes on in the background', ['command' => $made->id, 'run' => $context->runId, 'life' => $life]);
        $told = $this->added;
        $this->added = new DeferredFuture();
        $told->complete();
        $this->follow($made);
        if ($this->changed !== null) {
            ($this->changed)($made->context);
        }
        return $made;
    }

    /** After a start: what ended meanwhile is told, and the watch goes on. */
    public function start(): void {
        foreach ($this->commands->undelivered() as $command) {
            $this->deliver($command, '');
        }
        foreach ($this->commands->running() as $command) {
            $this->follow($command);
        }
        async($this->watch(...))->ignore();
    }

    /** Waits for the end of a command of a machine: nobody tells of it, as the executor of the sandbox does. */
    private function follow(BackgroundCommand $command): void {
        if ($command->machineId === null) {
            return;
        }
        async(function () use ($command): void {
            $cancellation = $this->halt->getCancellation();
            while (!$this->stopping) {
                delay(1, false, $cancellation);
                try {
                    if (($this->commands->find($command->id)->state ?? '') !== BackgroundCommand::RUNNING) {
                        return;
                    }
                    if ($this->stateOf($command, self::WAIT, 1, $cancellation)->state !== CommandState::RUNNING) {
                        $this->settle($command);
                    }
                } catch (SandboxFailure) {
                    delay(self::REVIEW, false, $cancellation);
                }
            }
        })->ignore();
    }

    public function shutdown(): void {
        $this->stopping = true;
        $this->halt->cancel();
    }

    private function watch(): void {
        $cancellation = $this->halt->getCancellation();
        $reviewed = 0;
        while (!$this->stopping) {
            try {
                if ($this->commands->running() === []) {
                    $this->commands->prune(self::DAYS);
                    $this->added->getFuture()->await($cancellation);
                }
                foreach ($this->sandbox->commandsEnded(self::WAIT, $cancellation) as $ended) {
                    $this->ended($ended['holder'], $ended['key']);
                }
                if (time() - $reviewed >= self::REVIEW) {
                    $this->review();
                    $reviewed = time();
                }
            } catch (Throwable $e) {
                if ($cancellation->isRequested()) {
                    return;
                }
                $this->logger->warning('Background commands were not looked at', ['error' => $e::class]);
                try {
                    delay(5, cancellation: $cancellation);
                } catch (CancelledException) {
                    return;
                }
            }
        }
    }

    private function ended(int $holder, string $key): void {
        $command = $this->commands->byKey($key);
        if ($command !== null) {
            if ($command->state === BackgroundCommand::RUNNING) {
                $this->settle($command);
            } else {
                $this->sandbox->commandForget($holder, self::limits(), $key, new NullCancellation());
            }
            return;
        }
        // its call may be writing the row, or a restart is finding it: nobody for a while — nobody at all
        $this->orphans[$key] ??= time();
        if (time() - $this->orphans[$key] > self::ORPHAN) {
            unset($this->orphans[$key]);
            $this->sandbox->commandForget($holder, self::limits(), $key, new NullCancellation());
            return;
        }
        delay(1);
    }

    /** Commands whose member may not work there any more, whose run without a conversation is over, or which are lost. */
    public function review(): void {
        foreach ($this->commands->running() as $command) {
            try {
                $run = $command->runId === null ? null : $this->runs->find($command->runId);
                if (!$this->mayWork($command) || (!$command->wakes && ($run === null || $run->stopReason !== null))) {
                    try {
                        $this->halt($command);
                    } catch (SandboxFailure $e) {
                        // a machine off the line: closed when its life is over, the sandbox is asked again
                        if ($command->machineId === null) {
                            throw $e;
                        }
                    }
                    $this->settle($command);
                    continue;
                }
                if ($this->stateOf($command, 0, 1, new NullCancellation())->state !== CommandState::RUNNING) {
                    $this->settle($command);
                }
            } catch (SandboxFailure) {
                // the sandbox or the machine does not answer: looked at again with the next pass
            }
        }
    }

    private function mayWork(BackgroundCommand $command): bool {
        $member = $this->members->find($command->memberId);
        return $member !== null && $member->status === \OpenCCK\Domain\Entity\MemberStatus::Active
            && ($this->allowed === null || ($this->allowed)($command->context, $member));
    }

    /**
     * Closes a command that no longer runs: its output goes to a file of results of its author, its end to the agent.
     * Done once, whoever comes first.
     *
     * @throws SandboxFailure
     */
    private function settle(BackgroundCommand $command): BackgroundCommand {
        /** @var Future<BackgroundCommand> $closing */
        $closing = $this->settling[$command->id] ??= async(function () use ($command): BackgroundCommand {
            try {
                $known = $this->commands->find($command->id) ?? $command;
                if ($known->state !== BackgroundCommand::RUNNING) {
                    return $known;
                }
                $state = $this->stateOf($command, 0, 0, new NullCancellation());
                if ($state->state === CommandState::RUNNING) {
                    return $known;
                }
                $lost = $state->state === CommandState::UNKNOWN;
                // a machine taken away or given to another ends its commands, and no turn comes of them
                $revoked = $lost && $command->machineId !== null && $this->machines?->holds($command) !== true;
                $output = SecretMasker::maskOutput($state->output());
                $path = $lost || $output === '' ? null : $this->kept($command, $output);
                $this->commands->end($command->id, match (true) {
                    $revoked => BackgroundCommand::STOPPED,
                    $lost => BackgroundCommand::LOST,
                    $state->reason === 'stopped' || $state->reason === 'cancelled' => BackgroundCommand::STOPPED,
                    default => BackgroundCommand::ENDED,
                }, $revoked ? 'revoked' : ($lost ? ($command->machineId === null ? 'lost' : 'lost_machine') : $state->reason), $lost ? null : $state->exitCode, $path);
                $this->forget($command);
                $closed = $this->commands->find($command->id) ?? $known;
                $this->logger->info('A background command ended', ['command' => $closed->id, 'state' => $closed->state, 'reason' => $closed->reason, 'code' => $closed->exitCode]);
                if ($this->changed !== null) {
                    ($this->changed)($closed->context);
                }
                $this->deliver($closed, $output);
                return $closed;
            } finally {
                unset($this->settling[$command->id]);
            }
        });
        return $closing->await();
    }

    /** The whole output in a file of its author, with the mark of the run that began the command. */
    private function kept(BackgroundCommand $command, string $output): ?string {
        $member = $this->members->find($command->memberId);
        $policy = $member === null ? null : $this->queue?->policyFor($command->conversationId, $member, $command->runId);
        if ($member === null || $policy === null || $this->results === null) {
            return null;
        }
        try {
            return $this->results->keep($output, self::FRAME, $this->outsideOf($command), new ToolContext($command->runId ?? 0, $command->conversationId, $member, new TimeoutCancellation(60), $policy, $command->callId))?->path;
        } catch (Throwable $e) {
            $this->logger->warning('The output of a background command was not kept', ['command' => $command->id, 'error' => $e::class]);
            return null;
        }
    }

    /** Where outside data came from into the run that began it; a run that is gone is not trusted. */
    public function outsideOf(BackgroundCommand $command): ?string {
        $run = $command->runId === null ? null : $this->runs->find($command->runId);
        return $run === null ? self::FRAME : $run->outside;
    }

    private function deliver(BackgroundCommand $command, string $output): void {
        if ($command->delivered || $this->stopping || isset($this->delivering[$command->id]) || isset($this->awaited[$command->id])) {
            return;
        }
        $member = $this->members->find($command->memberId);
        if (!$command->wakes || $command->state === BackgroundCommand::STOPPED || $member === null || $this->queue === null || !$this->mayWork($command) || !$this->conversations->isOpen($command->conversationId)) {
            $this->commands->delivered($command->id, null);
            return;
        }
        $this->delivering[$command->id] = true;
        $run = $command->runId === null ? null : $this->runs->find($command->runId);
        $this->queue->deliver(
            $member,
            $command->conversationId,
            sprintf(t('agent.background_command.done'), $this->line($command)) . $this->shown($command, $output) . "\n\n" . t('agent.background_command.go_on'),
            function (int $runId) use ($command): void {
                $this->commands->delivered($command->id, $runId);
                unset($this->delivering[$command->id]);
            },
            $this->outsideOf($command),
            array_values(array_filter($run->narrowedBy ?? [0], static fn(int $id): bool => $id !== $member->id)),
            function (int $runId) use ($command): void {
                $this->commands->delivered($command->id, null);
                unset($this->delivering[$command->id]);
            },
        );
    }

    /** The end of the output as data, and where the whole is. */
    private function shown(BackgroundCommand $command, string $output): string {
        $tail = mb_strlen($output) > self::TAIL ? '… ' . mb_substr($output, -self::TAIL) : $output;
        return ($tail === '' ? '' : "\n" . UntrustedWrapper::wrap(self::FRAME, $tail)) . ($command->resultPath === null ? '' : "\n" . sprintf(t('tool.background_command.whole'), $command->resultPath));
    }

    /** One line about a command, in the words of the application. */
    public function line(BackgroundCommand $command, bool $withText = true): string {
        $state = match (true) {
            $command->state === BackgroundCommand::RUNNING => t('tool.background_command.state.running'),
            $command->state === BackgroundCommand::ENDED && $command->reason === 'exited' => sprintf(t('tool.background_command.state.exited'), $command->exitCode ?? 0)
                . (in_array($command->exitCode, [137, 152], true) ? ' ' . t('tool.background_command.state.killed') : ''),
            default => t('tool.background_command.state.' . $command->reason),
        };
        return sprintf(t('tool.background_command.line'), $command->id, $state, self::time($command->seconds()))
            . ($command->machineId === null || $this->machines === null ? '' : ' ' . sprintf(t('tool.background_command.on_machine'), $this->machines->nameOf($command->machineId))) . ($withText ? ' · ' . $this->label($command) : '');
    }

    /**
     * The commands running in a context, for the message a run begins with: a person who asks for a change while a render goes
     * is answered by an agent that knows of it, whatever a compaction took and whoever began it. '' — none run.
     *
     * spec: brief/agent-loop.md#фоновые-команды
     * ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L3916 — hermes only asks the model to keep running
     *      processes in its summary; here the application tells them, from the table
     */
    public function now(string $context, Member $member): string {
        return $this->told(array_filter($this->commands->running(), static fn(BackgroundCommand $c): bool => $c->context === $context), static fn(BackgroundCommand $c): bool => self::sees($c, $member));
    }

    /** The same of one conversation, for the summary a compaction leaves in it. */
    public function nowIn(int $conversationId): string {
        return $this->told(array_filter($this->commands->running(), static fn(BackgroundCommand $c): bool => $c->conversationId === $conversationId), static fn(): bool => true);
    }

    /** The text of a command and its output: the author, and the owners of the agent in their shared context. */
    public static function sees(BackgroundCommand $command, Member $member): bool {
        return $command->memberId === $member->id || ($command->context === \OpenCCK\Domain\Agent\WorkContext::GLOBAL && $member->isAgentOwner());
    }

    /**
     * @param array<array-key, BackgroundCommand> $running
     * @param \Closure(BackgroundCommand): bool $withText
     */
    private function told(array $running, \Closure $withText): string {
        $lines = array_map(fn(BackgroundCommand $c): string => $this->line($c, $withText($c)), array_values($running));
        return $lines === [] ? '' : t('agent.background_command.now') . "\n" . implode("\n", $lines) . "\n" . t('agent.background_command.now_rule');
    }

    /** @var (Closure(string): void)|null told the context where a command went to the background or ended */
    private ?Closure $changed = null;

    /** @param Closure(string): void $changed */
    public function onChange(Closure $changed): void {
        $this->changed = $changed;
    }

    /** @return list<BackgroundCommand> */
    public function runningIn(string $context): array {
        return array_values(array_filter($this->commands->running(), static fn(BackgroundCommand $c): bool => $c->context === $context));
    }

    /** The name of the machine it runs on; null — the sandbox. */
    public function machineOf(BackgroundCommand $command): ?string {
        return $command->machineId === null ? null : $this->machines?->nameOf($command->machineId) ?? '';
    }

    /**
     * The end of what a command has printed, secrets masked; of an ended one — nothing, its output is in a file.
     *
     * @throws SandboxFailure
     */
    public function outputOf(BackgroundCommand $command, int $bytes, Cancellation $cancellation): string {
        return $command->state === BackgroundCommand::RUNNING ? SecretMasker::maskOutput($this->stateOf($command, 0, $bytes, $cancellation)->output()) : '';
    }

    /** The beginning of the command in one line, secrets masked; '' — not kept. */
    public function textOf(BackgroundCommand $command): string {
        return trim($this->label($command), '`—');
    }

    /** The beginning of the command, from the arguments of its call; secrets masked. */
    private function label(BackgroundCommand $command): string {
        foreach ($command->runId === null ? [] : $this->transcript->calls($command->runId) as $call) {
            if ($call->callId === $command->callId) {
                $text = trim(preg_replace('~\s+~u', ' ', SecretMasker::mask(Args::string($call->args ?? [], 'command') ?? '')) ?? '');
                return '`' . str_replace('`', "'", mb_substr($text, 0, 120)) . (mb_strlen($text) > 120 ? '…' : '') . '`';
            }
        }
        return '—';
    }

    private static function time(int $seconds): string {
        return $seconds < 60 ? sprintf(t('tool.background_command.seconds_short'), $seconds) : sprintf(t('tool.background_command.minutes_short'), intdiv($seconds, 60), $seconds % 60);
    }

    /** @return list<BackgroundCommand> */
    public function in(string $context): array {
        return $this->commands->of($context, 20);
    }

    public function find(int $id): ?BackgroundCommand {
        return $this->commands->find($id);
    }

    /**
     * Waits for the end of a command within a call; a message of a person lets it go.
     *
     * ref: references/hermes-agent/tools/process_registry.py@e96221fa:L2052-L2120 (wait) — the time of waiting is over: not an
     *      error, the process runs; a message of the person lets the waiting go
     *
     * @throws SandboxFailure
     */
    public function await(BackgroundCommand $command, int $seconds, ToolContext $context): ToolResult {
        $until = microtime(true) + (float) $seconds;
        $this->awaited[$command->id] = true;
        try {
            while (true) {
                $left = (int) ceil($until - microtime(true));
                $state = $command->state === BackgroundCommand::RUNNING
                    ? $this->stateOf($command, max(0, min(self::WAIT, $left)), self::TAIL * 2, $context->cancellation)
                    : null;
                if ($state === null || $state->state !== CommandState::RUNNING) {
                    $closed = $this->settle($command);
                    $this->commands->delivered($closed->id, null);
                    return ToolResult::ok($this->line($closed) . ($state === null ? $this->shown($closed, '') : $this->shown($closed, SecretMasker::maskOutput($state->output()))));
                }
                $released = $this->transcript->waitingNotes($context->runId) !== [];
                if ($released || $left <= 0) {
                    return ToolResult::ok($this->line($command) . '. ' . t($released ? 'tool.background_command.released' : 'tool.background_command.wait_over') . $this->shown($command, SecretMasker::maskOutput($state->output())));
                }
            }
        } finally {
            unset($this->awaited[$command->id]);
            // it ended after the last look and nobody took it: its turn comes
            $now = $this->commands->find($command->id);
            if ($now !== null && $now->state !== BackgroundCommand::RUNNING) {
                $this->deliver($now, '');
            }
        }
    }

    /** @throws SandboxFailure */
    public function log(BackgroundCommand $command, int $bytes, Cancellation $cancellation): ToolResult {
        if ($command->state !== BackgroundCommand::RUNNING) {
            return ToolResult::ok($this->line($command) . $this->shown($command, ''));
        }
        $state = $this->stateOf($command, 0, $bytes, $cancellation);
        $output = SecretMasker::maskOutput($state->output());
        return ToolResult::ok($this->line($command) . "\n" . ($output === '' ? t('tool.background_command.silent') : UntrustedWrapper::wrap(self::FRAME, $output)));
    }

    /** @throws SandboxFailure */
    public function stop(BackgroundCommand $command): BackgroundCommand {
        $this->halt($command);
        return $this->settle($command);
    }

    /** /stop: the commands of a conversation end, and no turn comes of them; false — none run. */
    public function stopOf(int $conversationId): bool {
        $found = false;
        foreach ($this->commands->running() as $command) {
            if ($command->conversationId === $conversationId) {
                $found = true;
                async(fn(): BackgroundCommand => $this->stop($command))->catch(fn(Throwable $e) => $this->logger->warning('A background command was not stopped', ['command' => $command->id, 'error' => $e::class]))->ignore();
            }
        }
        return $found;
    }

    /** @return list<BackgroundCommand> the commands this run began that go on and will give the agent a turn */
    public function pendingOf(int $runId): array {
        return array_values(array_filter($this->commands->running(), static fn(BackgroundCommand $c): bool => $c->runId === $runId && $c->wakes));
    }

    /** Whether a command this run began will give the agent a turn. */
    public function turnComes(int $runId): bool {
        foreach ($this->commands->running() as $command) {
            if ($command->runId === $runId && $command->wakes) {
                return true;
            }
        }
        return false;
    }

    public function runs(int $conversationId): bool {
        foreach ($this->commands->running() as $command) {
            if ($command->conversationId === $conversationId) {
                return true;
            }
        }
        return false;
    }

    /**
     * What became of a command whose call was cut off by a restart of the application: its real outcome, by its key. Null —
     * it cannot be told.
     *
     * spec: brief/agent-loop.md#устойчивость
     */
    public function interrupted(Run $run, StoredToolCall $call, Member $member): ?ToolResult {
        $policy = $this->queue?->policyFor($run->conversationId, $member, $run->id);
        if ($call->name !== RunCommandTool::NAME || $call->args === null || $policy === null || isset($call->args['secrets'])) {
            return null;
        }
        $context = new ToolContext($run->id, $run->conversationId, $member, new TimeoutCancellation(60), $policy, $call->callId);
        $holder = SandboxTool::worksInAgentOwnersArea($call->args) ? SandboxTool::AGENT_OWNERS_AREA : SandboxTool::holderOf($context);
        try {
            $state = $this->sandbox->commandState($holder, self::limits(), self::key($run->id, $call->callId), 0, 0, true, $context->cancellation);
        } catch (Throwable) {
            return null;
        }
        if ($state->state === CommandState::RUNNING) {
            $command = $this->adopt($context, $holder, Args::string($call->args, 'command') ?? '', Args::string($call->args, 'cwd') ?? '.', self::life(Args::int($call->args, 'timeout'), $context), $state->durationMs);
            return ToolResult::ok(t('agent.background_command.restarted') . ' ' . $this->goesOn($command));
        }
        if ($state->state === CommandState::UNKNOWN) {
            return $call->startedAt !== null && $state->since > $call->startedAt ? ToolResult::error(t('agent.background_command.sandbox_restarted')) : null;
        }
        $text = SecretMasker::maskOutput(sprintf(t('tool.run_command.kod_vyhoda'), $state->exitCode) . ($state->output() === '' ? '' : "\n\n" . $state->output()));
        $path = null;
        $cut = OutputCut::of($text, 8000);
        if ($cut !== null) {
            $path = $this->results?->keep($text, null, $run->outside, $context)?->path;
            $text = $cut->joined() . ($path === null ? '' : "\n" . sprintf(t('tool.background_command.whole'), $path));
        }
        return new ToolResult(t('agent.background_command.restarted') . ' ' . t('agent.background_command.real') . "\n" . $text, $state->exitCode !== 0 || $state->reason !== 'exited', path: $path);
    }

    /** What the model is told of a command that went to the background. */
    public function goesOn(BackgroundCommand $command): string {
        return sprintf(t('tool.background_command.goes_on'), $command->id, self::time($command->seconds()), self::time($command->lifeSeconds)) . ' '
            . ($command->wakes ? t('tool.background_command.turn') : t('tool.background_command.no_turn'));
    }

    /** The executor asks limits with every call; a command known by its key has its own already. */
    private static function limits(): SandboxLimits {
        return new SandboxLimits(1, 1, 1, 0, 1);
    }
}
