<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use OpenCCK\Domain\Repository\RunFeedbackRepository;

/** spec: brief/channels.md#slack-ответ-статус-и-стрим */
abstract class RunFeedbackStoreContract extends AsyncTestCase {
    protected RunFeedbackRepository $feedback;
    /** @var array{int, int} two runs */
    protected array $runs;
    /** @var array{int, int} two participants */
    protected array $people;

    public function testASecondPressChangesTheVote(): void {
        $since = new DateTimeImmutable('-1 hour');
        $this->feedback->record($this->runs[0], $this->people[0], true, new DateTimeImmutable());
        $this->feedback->record($this->runs[0], $this->people[0], false, new DateTimeImmutable());
        $this->feedback->record($this->runs[1], $this->people[1], true, new DateTimeImmutable());

        $summary = $this->feedback->summary($since);
        self::assertGreaterThanOrEqual(1, $summary['down']);
        self::assertGreaterThanOrEqual(1, $summary['up']);
        $downs = array_map(static fn(array $d): int => $d['run'], $this->feedback->downs($since, 50));
        self::assertContains($this->runs[0], $downs);
        self::assertNotContains($this->runs[1], $downs);
    }
}
