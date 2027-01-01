<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Delegation;

use Mercurius\Messenger\StepInfo;
use OpenCCK\App\Agent\RunObserver;
use OpenCCK\App\Agent\Step\RunningSteps;
use OpenCCK\App\Agent\Step\StepOutcome;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\StopReason;
use OpenCCK\Domain\Repository\RunStepRepository;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Keeps what a subagent does — its actions, its thoughts, its report at the end — for who opens its run. No messenger is
 * told of them: the run is read by its number.
 *
 * spec: brief/client-app.md#ход-субагента
 */
final class SubagentObserver implements RunObserver {
    public function __construct(
        private readonly RunStepRepository $kept,
        private readonly RunningSteps $running,
        private readonly string $chat,
        private readonly LoggerInterface $logger,
    ) {}

    public function toolStarted(Run $run, string $name, string $argsPreview, string $callId = '', ?StepInfo $info = null): void {
        if ($callId !== '' && $info !== null) {
            $this->running->began($run->id, $callId, $info, $this->chat, inFeed: false);
        }
    }

    public function toolFinished(Run $run, string $callId, StepOutcome $outcome): void {
        if ($callId !== '') {
            $this->keep($run, $callId, $outcome->failed, $outcome->info, $outcome->detail?->scope, $outcome->detail?->toArray());
        }
        $this->running->ended($run->id, $callId);
    }

    public function commentary(Run $run, string $text): void {
        if (trim($text) !== '') {
            $this->keep($run, 'thought:' . bin2hex(random_bytes(8)), false, StepInfo::thought(SecretMasker::mask(trim($text))));
        }
    }

    public function finished(Run $run, string $finalText, ?StopReason $reason): void {
        if (trim($finalText) !== '') {
            $this->keep($run, 'report', $reason !== StopReason::Answered, StepInfo::report(SecretMasker::mask(trim($finalText))));
        }
        $this->running->over($run->id);
    }

    public function textDelta(Run $run, string $text): void {}

    public function retracted(Run $run): void {}

    public function busy(Run $run, string $text): void {}

    public function waiting(Run $run, string $text): void {}

    /** @param array<string, mixed>|null $detail */
    private function keep(Run $run, string $callId, bool $failed, StepInfo $info, ?string $scope = null, ?array $detail = null): void {
        try {
            $this->kept->add($run->id, $callId, $this->chat, '', $failed, $info->toArray(), $scope, $detail, false);
        } catch (Throwable $e) {
            $this->logger->warning('A step of a subagent was not kept', ['run' => $run->id, 'error' => $e::class]);
        }
    }
}
