<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Job;

use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use DateTimeZone;
use OpenCCK\App\Agent\Tool\Sandbox\RunCommandTool;
use OpenCCK\App\Job\JobCheck;
use OpenCCK\App\Job\Scheduler;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Job\HeldReport;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryJobRepository;
use OpenCCK\Test\Support\InMemoryJobRunRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

/**
 * spec: brief/scheduler.md#очередь-итогов
 */
final class HeldReportsTest extends AsyncTestCase {
    private InMemoryJobRepository $jobs;
    private InMemoryJobRunRepository $log;
    private InMemoryProjectRepository $projects;
    private AgentStack $stack;
    private Member $agentOwner;
    private FakeSandbox $sandbox;
    private DateTimeImmutable $now;

    protected function setUp(): void {
        parent::setUp();
        $this->jobs = new InMemoryJobRepository();
        $this->log = new InMemoryJobRunRepository();
        $this->projects = new InMemoryProjectRepository();
        $this->sandbox = new FakeSandbox();
        $this->now = new DateTimeImmutable('2026-12-21 23:30 UTC');
    }

    private function scheduler(ScriptedLlm $llm): Scheduler {
        $this->stack = new AgentStack($llm);
        $this->agentOwner = $this->stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->stack->registry->register(new RunCommandTool($this->sandbox, 60));
        $scheduler = new Scheduler(
            $this->jobs,
            $this->stack->loop,
            $this->stack->runs,
            $this->stack->transcript,
            $this->stack->conversations,
            $this->stack->members,
            new \OpenCCK\App\Service\PolicyService(new \OpenCCK\Test\Support\InMemoryPolicyRepository(), new \OpenCCK\Domain\Agent\RunLimits(30, 100_000, 900, 120), new \OpenCCK\Domain\Agent\SandboxLimits(100_000_000, 64, 60, 0, 4)),
            $this->stack->registry,
            $this->stack->messenger,
            'test/model',
            new DateTimeZone('UTC'),
            [23, 8],
            new NullLogger(),
            fn(): DateTimeImmutable => $this->now,
            tokenBudget: 300_000,
        );
        $scheduler->useCheck(new JobCheck($this->sandbox, $this->stack->registry, $this->stack->approvals));
        $scheduler->useProjects($this->projects);
        $scheduler->useRunLog($this->log, 90);
        return $scheduler;
    }

    /** The next slot of a job every 10 minutes. */
    private function later(int $jobId): void {
        $this->now = $this->now->modify('+11 minutes');
        $this->jobs->setNext($jobId, $this->now->modify('-1 minute'));
    }

    /** @return list<string> */
    private function sent(): array {
        return $this->stack->messenger->texts('send');
    }

    public function testEveryReportOfTheNightComesInTheMorningInOneMessage(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([ScriptedLlm::text('итог А'), ScriptedLlm::text('итог Б')]));
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Ночь', 'Проверь', 'every:10', $this->now);
        $this->jobs->clock = $this->now;
        $scheduler->tick(true);
        $this->later($job->id);
        $scheduler->tick(true);
        self::assertSame([], $this->sent());
        self::assertSame([HeldReport::QUIET, HeldReport::QUIET], array_map(static fn(HeldReport $h): string => $h->reason, $this->jobs->held()));

        $this->now = new DateTimeImmutable('2026-12-22 08:01 UTC');
        $this->jobs->setNext($job->id, $this->now->modify('+1 hour'));
        $scheduler->tick(true);

        self::assertCount(1, $this->sent());
        self::assertMatchesRegularExpression('~итог А.*итог Б~su', $this->sent()[0]);
        self::assertSame([], $this->jobs->held());
    }

    public function testTheNewestStayWhenTheyDoNotFitAndTheOldAreNotSent(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $this->now = new DateTimeImmutable('2026-12-22 09:00 UTC');
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Ночь', 'Проверь', 'every:600', $this->now->modify('+1 hour'));
        $this->jobs->clock = $this->now->modify('-4 days');
        $this->jobs->hold($job->id, 1, 'забытый', HeldReport::QUIET);
        $this->jobs->clock = $this->now->modify('-1 hour');
        $this->jobs->hold($job->id, 2, 'старый ' . str_repeat('а', 3000), HeldReport::QUIET);
        $this->jobs->hold($job->id, 3, 'новый ' . str_repeat('б', 3000), HeldReport::QUIET);

        $scheduler->tick(true);

        self::assertCount(1, $this->sent());
        self::assertStringContainsString('Ещё 1 более ранних', $this->sent()[0]);
        self::assertStringContainsString('новый', $this->sent()[0]);
        self::assertStringNotContainsString('старый', $this->sent()[0]);
        self::assertStringNotContainsString('забытый', $this->sent()[0]);
        self::assertSame([], $this->jobs->held());
    }

    public function testAMessengerThatIsDownKeepsTheQueue(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $this->now = new DateTimeImmutable('2026-12-22 09:00 UTC');
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Ночь', 'Проверь', 'every:600', $this->now->modify('+1 hour'));
        $this->jobs->clock = $this->now;
        $this->jobs->hold($job->id, 1, 'итог', HeldReport::QUIET);
        $this->stack->messenger->sendResults[] = \Mercurius\Messenger\SendResult::failed(\Mercurius\Messenger\SendErrorKind::Transient, 'Bad Gateway');

        $scheduler->tick(true);
        self::assertCount(1, $this->jobs->held());
        $scheduler->tick(true);
        self::assertSame([], $this->jobs->held());
    }
}
