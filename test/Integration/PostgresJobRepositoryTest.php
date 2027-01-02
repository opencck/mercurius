<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use Amp\Postgres\PostgresConnection;
use DateTimeImmutable;
use OpenCCK\Domain\Job\Job;
use OpenCCK\Domain\Job\Schedule;
use OpenCCK\Infrastructure\Repository\PostgresJobRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * @group integration
 */
final class PostgresJobRepositoryTest extends AsyncTestCase {
    private PostgresConnection $db;
    private PostgresJobRepository $jobs;
    private int $memberId;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
        [$this->memberId] = TestDatabase::conversation($this->db);
        $this->jobs = new PostgresJobRepository($this->db);
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }

    public function testAJobIsClaimedOnceAndAOneOffEndsAfterItsRun(): void {
        $now = new DateTimeImmutable('2026-11-17 10:00 UTC');
        $every = $this->jobs->create($this->memberId, 'telegram', '42', 'Диск', 'Проверь диск', 'every:60', $now->modify('-1 minute'));
        $once = $this->jobs->create($this->memberId, 'telegram', '42', 'Вода', 'Напомни', 'once:2026-11-17T09:59:00Z', $now->modify('-1 minute'));

        self::assertSame([$every->id, $once->id], array_map(static fn(Job $j): int => $j->id, $this->jobs->due($now, 5)));
        self::assertTrue($this->jobs->claim($every->id, $now, $now->modify('+60 minutes')));
        self::assertFalse($this->jobs->claim($every->id, $now, $now->modify('+60 minutes')), 'a claimed job is not due');
        self::assertTrue($this->jobs->claim($once->id, $now, null));

        $this->jobs->finish($every->id, 'занято 41%');
        $this->jobs->finish($once->id, 'Выпейте воды');

        $after = $this->jobs->find($every->id);
        self::assertSame([1, 'занято 41%', Job::ACTIVE], [$after?->runs, $after?->lastResult, $after?->status]);
        self::assertEquals($now->modify('+60 minutes'), $after?->nextRunAt);
        self::assertSame(Job::DONE, $this->jobs->find($once->id)?->status);
    }

    public function testAJobByEventTakesEachDeliveryOnceAndStaysActive(): void {
        $job = $this->jobs->create($this->memberId, 'telegram', '42', 'PR', 'Разбери', Schedule::EVENT, null);
        $timed = $this->jobs->create($this->memberId, 'telegram', '42', 'Время', 'x', 'every:60', new DateTimeImmutable());

        self::assertFalse($this->jobs->bindHook($timed->id, 'gh-hook'), 'only a job by event takes a webhook');
        self::assertTrue($this->jobs->bindHook($job->id, 'gh-hook'));
        self::assertSame('gh-hook', $this->jobs->find($job->id)?->hookSecret);
        self::assertSame([], array_filter($this->jobs->due(new DateTimeImmutable('+1 year'), 5), static fn(Job $j): bool => $j->id === $job->id), 'never due by time');

        self::assertTrue($this->jobs->claimEvent($job->id));
        self::assertFalse($this->jobs->claimEvent($job->id), 'running');
        self::assertTrue($this->jobs->recordDelivery($job->id, 'd1'));
        self::assertFalse($this->jobs->recordDelivery($job->id, 'd1'));
        self::assertSame(1, $this->jobs->deliveriesSince($job->id, new DateTimeImmutable('-1 hour')));
        $this->jobs->finish($job->id, 'разобран');
        self::assertSame([Job::ACTIVE, 1], [$this->jobs->find($job->id)?->status, $this->jobs->find($job->id)?->runs]);

        self::assertTrue($this->jobs->claimEvent($job->id));
        $this->jobs->release($job->id);
        self::assertSame(1, $this->jobs->find($job->id)?->runs, 'a released claim does not count');
        self::assertTrue($this->jobs->bindHook($job->id, null));
        self::assertNull($this->jobs->find($job->id)?->hookSecret);
    }

    /** spec: brief/scheduler.md#задание-по-сообщению — it has no next run by the clock, and still runs again */
    public function testAJobByMessageStaysActiveAfterItsRun(): void {
        $job = $this->jobs->create($this->memberId, 'telegram', '-100', 'Ответы', 'Ответь', Schedule::MESSAGE, null);

        self::assertTrue($this->jobs->claimEvent($job->id));
        $this->jobs->finish($job->id, 'ответил');

        self::assertSame(Job::ACTIVE, $this->jobs->find($job->id)?->status);
    }

    public function testAJobKeepsItsOriginAndTheTrustOfTheAgentOwner(): void {
        $job = $this->jobs->create($this->memberId, 'telegram', '42', 'Цена', 'Сообщи цену', 'every:60', new DateTimeImmutable(), 'http_request');
        self::assertSame('http_request', $job->origin);
        self::assertFalse($job->trusted);

        self::assertTrue($this->jobs->setTrusted($job->id, true));
        self::assertTrue($this->jobs->find($job->id)?->trusted);
        self::assertNull($this->jobs->create($this->memberId, 'telegram', '42', 'Сводка', 'Пришли', 'every:60', null)->origin);
    }

    public function testThePlaceOfTheReportIsKeptAndResetToTheDefault(): void {
        // spec: brief/scheduler.md#место-итога-задания
        $job = $this->jobs->create($this->memberId, 'telegram', '-100500', 'Курс', 'Узнай', 'every:60', null, threadId: '577');
        self::assertSame(Job::DELIVER_DEFAULT, $job->deliver);

        self::assertTrue($this->jobs->setDelivery($job->id, Job::DELIVER_CHAT, '-100600', '12'));
        $found = $this->jobs->find($job->id);
        self::assertSame([Job::DELIVER_CHAT, '-100600', '12'], [$found?->deliver, $found?->deliverChat, $found?->deliverThread]);
        $this->jobs->setDelivery($job->id, Job::DELIVER_DEFAULT, '', '');
        self::assertSame(Job::DELIVER_DEFAULT, $this->jobs->find($job->id)?->deliver);
    }

    /** spec: brief/scheduler.md#очередь-итогов */
    public function testHeldReportsWaitInOrderAndTheOldestGoesAboveTheLimit(): void {
        $job = $this->jobs->create($this->memberId, 'telegram', '42', 'Сводка', 'Пришли', 'every:60', null);
        foreach (range(1, 6) as $n) {
            $this->jobs->hold($job->id, $n, 'итог ' . $n, $n === 6 ? 'cap' : 'quiet', $n === 6 ? 'поздно' : '');
        }

        $held = array_values(array_filter($this->jobs->held(), static fn(\OpenCCK\Domain\Job\HeldReport $h): bool => $h->jobId === $job->id));
        self::assertSame([2, 3, 4, 5, 6], array_map(static fn(\OpenCCK\Domain\Job\HeldReport $h): int => $h->number, $held));
        self::assertSame(['итог 6', 'cap', 'поздно'], [$held[4]->report, $held[4]->reason, $held[4]->note]);
        self::assertEqualsWithDelta(time(), $held[4]->heldAt->getTimestamp(), 60);
        self::assertSame([$job->id => ['count' => 5, 'reason' => 'cap']], $this->jobs->heldCounts([$job->id]));

        $this->jobs->dropHeld($job->id, [$held[0]->id, $held[4]->id]);
        self::assertSame([$job->id => ['count' => 3, 'reason' => 'quiet']], $this->jobs->heldCounts([$job->id]));
        $this->jobs->finish($job->id, 'молча');
        self::assertSame(3, $this->jobs->heldCounts([$job->id])[$job->id]['count'] ?? null, 'another run does not touch them');
    }

    /** spec: brief/scheduler.md#сторож-изменений */
    public function testTheWayAJobRunsIsKeptAndAnotherCheckStartsFromABaseline(): void {
        $job = $this->jobs->create($this->memberId, 'telegram', '42', 'Сверка', 'Сверь', 'every:60', null);
        self::assertSame([false, false, null, null, []], [$job->noModel, $job->onChange, $job->checkHash, $job->tools, $job->skills]);

        $this->jobs->setRunOptions($job->id, 'ls', 0, true, true);
        $this->jobs->setCheckHash($job->id, 'h1');
        $this->jobs->setRunOptions($job->id, 'ls', 500, false, true);
        $kept = $this->jobs->find($job->id);
        self::assertSame([false, true, 'h1', 500], [$kept?->noModel, $kept?->onChange, $kept?->checkHash, $kept?->tokenBudget]);
        $this->jobs->setRunOptions($job->id, 'ls -l', 500, false, true);
        self::assertNull($this->jobs->find($job->id)?->checkHash);

        $this->jobs->setToolset($job->id, [], ['план']);
        self::assertSame([[], ['план']], [$this->jobs->find($job->id)?->tools, $this->jobs->find($job->id)?->skills]);
        $this->jobs->setToolset($job->id, null, []);
        self::assertNull($this->jobs->find($job->id)?->tools);
    }

    /** spec: brief/scheduler.md#журнал-запусков-заданий */
    public function testTheLogTellsTheLastRunItsActionsAndTheDay(): void {
        $log = new \OpenCCK\Infrastructure\Repository\PostgresJobRunRepository($this->db);
        $job = $this->jobs->create($this->memberId, 'telegram', '42', 'Сверка', 'Сверь', 'every:60', null);
        self::assertNull($log->last($job->id));
        $log->add($job->id, 1, null, new DateTimeImmutable('-2 days'), 'done', 900, 'давно', null, false);
        $log->add($job->id, 2, null, new DateTimeImmutable('-1 hour'), 'done', 100, 'итог', null, false);
        $log->add($job->id, 3, null, new DateTimeImmutable(), 'failed', 0, 'сбой', null, false, 'send_message «Вера» — done');

        self::assertSame([3, 'send_message «Вера» — done'], [$log->last($job->id)?->number, $log->last($job->id)?->actions]);
        self::assertSame([$job->id => ['runs' => 2, 'model' => 0, 'tokens' => 100]], $log->day([$job->id], new DateTimeImmutable('-24 hours')));
        self::assertGreaterThanOrEqual(0, $log->agentTokens(new DateTimeImmutable('-24 hours')));
    }
}
