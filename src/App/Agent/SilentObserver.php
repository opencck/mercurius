<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\StopReason;

/** A run nobody watches in the chat: a subagent reports to its orchestrator, not to the owner. */
final class SilentObserver implements RunObserver {
    public function toolStarted(Run $run, string $name, string $argsPreview, string $callId = '', ?\Mercurius\Messenger\StepInfo $info = null): void {}

    public function toolFinished(Run $run, string $callId, \OpenCCK\App\Agent\Step\StepOutcome $outcome): void {}

    public function textDelta(Run $run, string $text): void {}

    public function retracted(Run $run): void {}

    public function commentary(Run $run, string $text): void {}

    public function busy(Run $run, string $text): void {}

    public function waiting(Run $run, string $text): void {}

    public function finished(Run $run, string $finalText, ?StopReason $reason): void {}
}
