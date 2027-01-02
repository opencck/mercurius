<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool;

use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\TimeoutCancellation;
use Closure;
use OpenCCK\App\Agent\Tool\Files\CheckpointTool;
use OpenCCK\App\Agent\Tool\Machines\ChangesMachine;
use OpenCCK\App\Agent\Tool\Sandbox\ChangesSandbox;
use OpenCCK\App\Agent\Tool\Sandbox\SandboxTool;
use OpenCCK\Domain\Agent\DangerClass;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function Mercurius\I18n\t;

/**
 * Runs one validated call. A tool error, an exception or a timeout is always a result for the model;
 * only cancellation of the run itself (/stop, shutdown) propagates.
 *
 * spec: brief/agent-loop.md#инструменты — an error is a result, not an exception
 * spec: brief/agent-loop.md#лимиты — timeout per tool call
 */
final class ToolExecutor {
    /**
     * @param positive-int $maxResultChars results longer than this go to a file in the sandbox, or are cut without one
     * @param positive-int $previewChars what stays in the context of a spilled result
     */
    public function __construct(
        private readonly int $maxResultChars = 50_000,
        private readonly LoggerInterface $logger = new NullLogger(),
        /** where long results are kept; null — they are cut */
        private readonly ?ResultStore $results = null,
        private readonly int $previewChars = 1500,
        /** snapshots of the working folder before the first change of a run; null — none */
        private readonly ?\OpenCCK\App\Agent\Sandbox\Checkpoints $checkpoints = null,
    ) {}

    /**
     * Output of a command above the first is shown by a window of the second size: two numbers, or a text a little above the
     * threshold would lose its middle for nothing.
     *
     * spec: brief/agent-loop.md#файлы-результатов
     */
    private const WINDOW_ABOVE = 24_000;
    private const WINDOW_KEEP = 16_000;

    /** @var (Closure(int): void)|null */
    private ?Closure $changed = null;
    /** @var (Closure(int): void)|null */
    private ?Closure $machineChanged = null;

    /**
     * Who is told a call that may have changed files of a folder ended, however it ended.
     *
     * spec: brief/client-app.md#протокол-обозревателя
     * ref: references/hermes-agent/apps/desktop/src/store/workspace-events.ts@e96221fa:L89-L123 (toolMayMutateFiles) — the
     *      end of a tool that may write makes the tree read again; отступление: told by the server, once a second at most
     *
     * @param Closure(int): void $changed the holder of the folder
     */
    public function onChanged(Closure $changed): void {
        $this->changed = $changed;
    }

    /**
     * The same for a call that may have changed files of a machine.
     *
     * @param Closure(int): void $changed the number of the machine
     */
    public function onMachineChanged(Closure $changed): void {
        $this->machineChanged = $changed;
    }

    /**
     * @param positive-int $timeoutSeconds
     * @param positive-int|null $maxChars the ceiling of this result in the context (by the window of the model); null — the default
     * @param int $waitSeconds what the call may wait for a place in the sandbox besides its own time: the tool is not told of it,
     *        so a command keeps the whole of its term
     */
    public function run(ValidatedCall $call, ToolContext $context, int $timeoutSeconds, ?int $maxChars = null, int $waitSeconds = 0): ToolResult {
        if ($call->error !== null || $call->tool === null || $call->args === null) {
            return ToolResult::error($call->error ?? t('tool.tool_executor.vyzov_ne_proshel_proverku'));
        }
        $tool = $call->tool;
        $name = $call->call->name;
        $changes = ($tool instanceof SandboxTool || $tool instanceof ChangesSandbox) && $tool->danger($call->args) !== DangerClass::Read;
        // spec: brief/scheduler.md#снимки-в-настоящем-репозитории — a snapshot before the first change a run makes in the working folder
        $limits = $context->policy?->sandbox;
        if ($this->checkpoints !== null && $limits !== null && $changes && !$tool instanceof CheckpointTool
            // the owners' area holds every member's folder: it has no snapshot, a restore would undo the members' work
            && !SandboxTool::worksInAgentOwnersArea($call->args) && SandboxTool::holderOf($context) !== SandboxTool::AGENT_OWNERS_AREA) {
            $this->checkpoints->ensure(SandboxTool::holderOf($context), $limits, $context->runId, $context->cancellation);
        }

        // the snapshot above has a bound of its own: the seconds of the call begin with the call
        $timeout = new TimeoutCancellation($timeoutSeconds + $waitSeconds);
        try {
            $result = $tool->execute($call->args, $context->withSeconds($timeoutSeconds, $maxChars ?? $this->maxResultChars)->withCancellation(new CompositeCancellation($context->cancellation, $timeout)));
        } catch (CancelledException $e) {
            if ($context->cancellation->isRequested()) {
                throw $e;
            }
            $this->logger->warning('Tool timed out', ['tool' => $name, 'timeout' => $timeoutSeconds]);
            $text = sprintf(t('tool.tool_executor.instrument_ne_ulozhilsya_v_s'), $name, $timeoutSeconds);
            // spec: brief/agent-loop.md#лимиты — a tool takes a longer timeout in its arguments than the run allows
            //      one call: the model is told the argument did not count, or it asks for the same again
            /** @var mixed $asked */
            $asked = $call->args['timeout'] ?? null;
            if (is_int($asked) && $asked > $timeoutSeconds) {
                $text .= sprintf(t('tool.tool_executor.timeout_above_limit'), $asked, $timeoutSeconds);
            }
            return ToolResult::error($text);
        } catch (Throwable $e) {
            // The message may carry secrets or internals: the model and the log get the class only.
            $this->logger->error('Tool failed', ['tool' => $name, 'error' => $e::class]);
            return ToolResult::error(sprintf(t('tool.tool_executor.instrument_zavershilsya_s_oshibkoy'), $name, (new \ReflectionClass($e))->getShortName()));
        } finally {
            if ($changes && $this->changed !== null) {
                ($this->changed)(SandboxTool::holderOf($context));
            }
            /** @var mixed $machine */
            $machine = $call->args['machine_id'] ?? null;
            if ($tool instanceof ChangesMachine && is_int($machine) && $this->machineChanged !== null && $tool->danger($call->args) !== DangerClass::Read) {
                ($this->machineChanged)($machine);
            }
        }

        // PostgreSQL text cannot hold NUL, and a fetched body may contain it.
        $plain = str_replace("\0", "\u{FFFD}", $result->content);
        $frame = $tool->untrusted() && !$result->own ? $name : null;
        $limit = $maxChars ?? $this->maxResultChars;
        $result = new ToolResult('', $result->isError, $result->step, outside: $result->outside, notice: $result->notice, frame: $frame, plain: $tool instanceof Unspillable ? null : $plain);
        if ($result->plain === null) {
            return $this->cut($result, $plain, $limit);
        }
        $window = $tool instanceof HeadAndTail && $limit >= self::WINDOW_KEEP;
        $kept = mb_strlen($plain) > ($window ? min($limit, self::WINDOW_ABOVE) : $limit) ? $this->results?->keep($plain, $frame, $result->outside, $context) : null;
        if ($kept === null) {
            return $this->cut($result, $plain, $limit);
        }
        $shown = $window ? OutputCut::of($kept->text, self::WINDOW_KEEP) : null;
        return $shown === null
            ? $this->preview($result, $kept)
            : self::dressed($result, $kept, $shown->joined(), sprintf(t('tool.tool_executor.window'), $shown->from, $shown->to, $kept->path, $shown->from));
    }

    /**
     * Makes a result small for the budget of the turn: its file and a preview, or a cut to the preview when there is no
     * sandbox. What is in a file already is not written again: the file holds the whole, the context has only a part.
     *
     * spec: brief/agent-loop.md#контекст-модели — the results of a turn fit 30% of the window
     * ref: references/hermes-agent/tools/tool_result_storage.py@e96221fa:L529-L532 (enforce_turn_budget) — a persisted result is
     *      not persisted again; there it is left as it is, here it still shrinks to its preview
     */
    public function shrink(ToolResult $result, ToolContext $context): ToolResult {
        if ($result->plain === null) {
            $length = mb_strlen($result->content);
            return $length <= $this->previewChars ? $result : $result->withContent(Guard\UntrustedWrapper::rewrap($result->content, mb_substr($result->content, 0, $this->previewChars))
                . sprintf(t('tool.tool_executor.obrezano_pokazano_iz_simvolov'), $this->previewChars, $length));
        }
        if (mb_strlen($result->plain) <= $this->previewChars) {
            return $result;
        }
        $kept = $result->path !== null ? new KeptResult($result->path, $result->plain) : $this->results?->keep($result->plain, $result->frame, $result->outside, $context);
        return $kept === null ? $this->cut($result, $result->plain, $this->previewChars) : $this->preview($result, $kept);
    }

    /**
     * The beginning of a kept result and the path of the whole.
     *
     * spec: brief/agent-loop.md#файлы-результатов
     * ref: references/hermes-agent/tools/tool_result_storage.py@e96221fa:L278-L300, L424 (generate_preview,
     *      maybe_persist_tool_result) — persist instead of cutting, a preview with the path
     */
    private function preview(ToolResult $result, KeptResult $kept): ToolResult {
        return self::dressed($result, $kept, mb_substr($kept->text, 0, $this->previewChars), sprintf(t('tool.tool_executor.kept'), mb_strlen($kept->text), $kept->path, ResultStore::DAYS));
    }

    private function cut(ToolResult $result, string $plain, int $limit): ToolResult {
        $length = mb_strlen($plain);
        return $length <= $limit
            ? self::dressed($result, null, $plain, '')
            : self::dressed($result, null, mb_substr($plain, 0, $limit), sprintf(t('tool.tool_executor.obrezano_pokazano_iz_simvolov'), $limit, $length));
    }

    /**
     * A text in the frame of its source, with the words of the application outside of it: first those of the tool, last where
     * the rest is.
     */
    private static function dressed(ToolResult $result, ?KeptResult $kept, string $shown, string $rest): ToolResult {
        $shown = Guard\UntrustedWrapper::rewrap($kept->text ?? $result->plain ?? $shown, $shown);
        $content = ($result->notice === null ? '' : $result->notice . "\n") . ($result->frame === null ? $shown : Guard\UntrustedWrapper::wrap($result->frame, $shown)) . $rest;
        return new ToolResult($content, $result->isError, $result->step, $result->own, $result->outside, $result->notice, $kept?->path, $result->frame, $result->plain === null ? null : $kept->text ?? $result->plain);
    }
}
