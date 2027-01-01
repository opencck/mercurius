<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\App\Agent\RunObserver;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\StopReason;

final class RecordingObserver implements RunObserver {
    /** @var list<string> */
    public array $tools = [];
    public string $streamed = '';
    public ?string $final = null;
    public ?StopReason $reason = null;
    public ?string $waiting = null;
    /** @var list<string> */
    public array $commentary = [];

    public function commentary(Run $run, string $text): void {
        $this->commentary[] = $text;
    }

    public function toolStarted(Run $run, string $name, string $argsPreview, string $callId = '', ?\Mercurius\Messenger\StepInfo $info = null): void {
        $this->tools[] = $name;
    }

    /** @var array<string, \OpenCCK\App\Agent\Step\StepOutcome> call => how it ended */
    public array $outcomes = [];

    public function toolFinished(Run $run, string $callId, \OpenCCK\App\Agent\Step\StepOutcome $outcome): void {
        $this->outcomes[$callId] = $outcome;
    }

    public function textDelta(Run $run, string $text): void {
        $this->streamed .= $text;
    }

    /** times the text written so far was taken back */
    public int $retracted = 0;

    public function retracted(Run $run): void {
        $this->retracted++;
    }

    public function finished(Run $run, string $finalText, ?StopReason $reason): void {
        $this->final = $finalText;
        $this->reason = $reason;
    }

    public ?string $busy = null;

    public function busy(Run $run, string $text): void {
        $this->busy = $text;
    }

    public function waiting(Run $run, string $text): void {
        $this->waiting = $text;
    }
}
