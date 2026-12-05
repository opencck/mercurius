<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use DateTimeImmutable;
use OpenCCK\Domain\Repository\RunFeedbackRepository;

final class InMemoryRunFeedbackRepository implements RunFeedbackRepository {
    /** @var array<string, array{run: int, up: bool, at: DateTimeImmutable}> run:principal => vote */
    public array $votes = [];

    public function record(int $runId, int $principalId, bool $up, DateTimeImmutable $at): void {
        $this->votes[$runId . ':' . $principalId] = ['run' => $runId, 'up' => $up, 'at' => $at];
    }

    public function summary(DateTimeImmutable $since): array {
        $up = 0;
        $down = 0;
        foreach ($this->votes as $vote) {
            if ($vote['at'] >= $since) {
                $vote['up'] ? $up++ : $down++;
            }
        }
        return ['up' => $up, 'down' => $down];
    }

    public function downs(DateTimeImmutable $since, int $limit): array {
        $found = array_values(array_filter($this->votes, static fn(array $v): bool => !$v['up'] && $v['at'] >= $since));
        usort($found, static fn(array $a, array $b): int => [$b['at'], $b['run']] <=> [$a['at'], $a['run']]);
        return array_map(static fn(array $v): array => ['run' => $v['run'], 'at' => $v['at']], array_slice($found, 0, $limit));
    }
}
