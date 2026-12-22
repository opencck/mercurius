<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use Mercurius\Messenger\StepInfo;
use OpenCCK\App\Agent\Step\RunDigest;
use OpenCCK\App\Agent\Step\StepOutcome;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\StopReason;

/**
 * A run for another agent: nobody watches it, but the one who gave the task may know how much was done — in numbers.
 *
 * spec: brief/channels.md#сводка-хода
 */
final class WorkObserver implements RunObserver {
    private readonly RunDigest $digest;

    public function __construct() {
        $this->digest = new RunDigest();
    }

    /** @return array{steps: int, failed: int, changed: int} */
    public function counts(): array {
        return $this->digest->counts();
    }

    public function toolStarted(Run $run, string $name, string $argsPreview, string $callId = '', ?StepInfo $info = null): void {}

    public function toolFinished(Run $run, string $callId, StepOutcome $outcome): void {
        $this->digest->add($outcome->failed, $outcome->info, $outcome->detail, null);
    }

    public function textDelta(Run $run, string $text): void {}

    public function commentary(Run $run, string $text): void {}

    public function busy(Run $run, string $text): void {}

    public function waiting(Run $run, string $text): void {}

    public function finished(Run $run, string $finalText, ?StopReason $reason): void {}
}
