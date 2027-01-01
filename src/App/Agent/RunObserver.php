<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\StopReason;

/**
 * The observer of a run: what the messenger shows while a run works — the current step, the streamed answer, the
 * final text.
 *
 * spec: brief/agent-loop.md#сообщения-в-мессенджере
 */
interface RunObserver {
    /**
     * @param string $callId the call, when its end will be told by toolFinished(); '' — it will not
     * @param \Mercurius\Messenger\StepInfo|null $info what the call is, for a messenger that shows more than a title
     */
    public function toolStarted(Run $run, string $name, string $argsPreview, string $callId = '', ?\Mercurius\Messenger\StepInfo $info = null): void;

    /** The call ended: how, and what is kept behind its line. spec: brief/client-app.md#подробности-шага */
    public function toolFinished(Run $run, string $callId, \OpenCCK\App\Agent\Step\StepOutcome $outcome): void;

    public function textDelta(Run $run, string $text): void;

    /**
     * The text written since the last step or answer is not the answer: the model is asked again, and what it writes next
     * starts from nothing.
     *
     * spec: brief/agent-loop.md#обрыв-ответа-по-пределу
     */
    public function retracted(Run $run): void;

    /**
     * Text the model wrote together with tool calls: it is said to the person, so it stays in the chat.
     *
     * ref: references/hermes-agent/gateway/run_turn_runner.py@e96221fa:L368-L398 (interim_assistant_cb) — commentary
     *      between tool calls is delivered as its own message, not overwritten by the next step
     */
    public function commentary(Run $run, string $text): void;

    /** The run is busy with something that takes time and is neither a tool nor an answer: a summary of the context. */
    public function busy(Run $run, string $text): void;

    /** The run paused for the owner's approval. */
    public function waiting(Run $run, string $text): void;

    /** Called once when the run ends (not on shutdown: the run goes on after restart). */
    public function finished(Run $run, string $finalText, ?StopReason $reason): void;
}
