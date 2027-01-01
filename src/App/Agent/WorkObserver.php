<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use Mercurius\Messenger\StepInfo;
use OpenCCK\App\Agent\Step\RunDigest;
use OpenCCK\App\Agent\Step\StepOutcome;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\StopReason;

/**
 * A run for another agent: no messenger shows it, but the one who gave the task may know how much was done — in numbers,
 * and read its steps, which another observer keeps.
 *
 * spec: brief/channels.md#сводка-хода
 */
final class WorkObserver implements RunObserver {
    private readonly RunDigest $digest;

    public function __construct(private readonly ?RunObserver $kept = null) {
        $this->digest = new RunDigest();
    }

    /** @return array{steps: int, failed: int, changed: int} */
    public function counts(): array {
        return $this->digest->counts();
    }

    public function toolStarted(Run $run, string $name, string $argsPreview, string $callId = '', ?StepInfo $info = null): void {
        $this->kept?->toolStarted($run, $name, $argsPreview, $callId, $info);
    }

    public function toolFinished(Run $run, string $callId, StepOutcome $outcome): void {
        $this->digest->add($outcome->failed, $outcome->info, $outcome->detail, null);
        $this->kept?->toolFinished($run, $callId, $outcome);
    }

    public function textDelta(Run $run, string $text): void {
        $this->kept?->textDelta($run, $text);
    }

    public function retracted(Run $run): void {
        $this->kept?->retracted($run);
    }

    public function commentary(Run $run, string $text): void {
        $this->kept?->commentary($run, $text);
    }

    public function busy(Run $run, string $text): void {
        $this->kept?->busy($run, $text);
    }

    public function waiting(Run $run, string $text): void {
        $this->kept?->waiting($run, $text);
    }

    public function finished(Run $run, string $finalText, ?StopReason $reason): void {
        $this->kept?->finished($run, $finalText, $reason);
    }
}
