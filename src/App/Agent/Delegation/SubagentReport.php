<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Delegation;

use OpenCCK\Domain\Agent\StopReason;

/**
 * The subagent report: what a subagent did, for its orchestrator. A failure is a value here, not an exception.
 *
 * spec: brief/orchestration.md#схема-отчёта-субагента
 */
final class SubagentReport {
    public function __construct(
        public readonly int $index,
        public readonly ?int $runId,
        /** done, failed, limit, stopped */
        public readonly string $status,
        public readonly string $model,
        public readonly int $turns,
        public readonly int $tokens,
        public readonly string $summary,
        public readonly ?string $reason = null,
        /** how the run ended; null when it never started */
        public readonly ?StopReason $stopReason = null,
        /** принято, отклонено, не проверено; null when the part was not to be checked */
        public readonly ?string $verdict = null,
        /** the reviewer's reasons */
        public readonly ?string $verdictNote = null,
        /** @var list<string>|null what is wrong with the answer by its schema, [] — it holds; null — no schema */
        public readonly ?array $schemaErrors = null,
        /** the model the run started on when it switched to another; null — the model answered from the start */
        public readonly ?string $startModel = null,
    ) {}

    /** @param list<string> $errors */
    public function withSchema(array $errors): self {
        return new self($this->index, $this->runId, $this->status, $this->model, $this->turns, $this->tokens, $this->summary, $this->reason, $this->stopReason, $this->verdict, $this->verdictNote, $errors, $this->startModel);
    }

    /** The same report with the reviewer's verdict and its spend added. */
    public function withVerdict(string $verdict, ?string $note, int $tokens = 0): self {
        return new self($this->index, $this->runId, $this->status, $this->model, $this->turns, $this->tokens + $tokens, $this->summary, $this->reason, $this->stopReason, $verdict, $note, $this->schemaErrors, $this->startModel);
    }

    /** The model as the orchestrator reads it: the one that answered, after the one the run started on if it switched. */
    public function modelShown(): string {
        return $this->startModel === null ? $this->model : $this->startModel . ' → ' . $this->model;
    }

    /** @return array<string, mixed> what a background delegation keeps in the database */
    public function toArray(): array {
        return [
            'index' => $this->index,
            'run' => $this->runId,
            'status' => $this->status,
            'model' => $this->model,
            'turns' => $this->turns,
            'tokens' => $this->tokens,
            'summary' => $this->summary,
            'reason' => $this->reason,
            'stop' => $this->stopReason?->value,
            'verdict' => $this->verdict,
            'verdict_note' => $this->verdictNote,
            'schema_errors' => $this->schemaErrors,
            'start_model' => $this->startModel,
        ];
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self {
        $int = static fn(string $key): int => isset($data[$key]) && is_int($data[$key]) ? $data[$key] : 0;
        $text = static fn(string $key): ?string => isset($data[$key]) && is_string($data[$key]) ? $data[$key] : null;
        $stop = $text('stop');
        return new self(
            $int('index'),
            isset($data['run']) && is_int($data['run']) ? $data['run'] : null,
            $text('status') ?? 'failed',
            $text('model') ?? '',
            $int('turns'),
            $int('tokens'),
            $text('summary') ?? '',
            $text('reason'),
            $stop === null ? null : StopReason::tryFrom($stop),
            $text('verdict'),
            $text('verdict_note'),
            isset($data['schema_errors']) && is_array($data['schema_errors'])
                ? array_values(array_filter($data['schema_errors'], 'is_string'))
                : null,
            $text('start_model'),
        );
    }
}
