<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use Amp\Postgres\PostgresConnection;
use OpenCCK\Domain\Agent\CacheMissCause;
use OpenCCK\Domain\Agent\RequestKind;
use OpenCCK\Domain\Agent\RequestObservation;
use OpenCCK\Domain\Agent\RequestPart;
use OpenCCK\Domain\Entity\LlmCall;
use OpenCCK\Infrastructure\Repository\PostgresLlmCallRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * spec: brief/operations.md#наблюдение-запроса-и-причина-промаха-кеша
 *
 * @group integration
 */
final class PostgresLlmCallObservationTest extends AsyncTestCase {
    private PostgresConnection $db;
    private PostgresLlmCallRepository $calls;
    private int $conversation;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
        [, $this->conversation] = TestDatabase::conversation($this->db, 'observed-' . bin2hex(random_bytes(4)));
        $this->calls = new PostgresLlmCallRepository($this->db);
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }

    private static function seen(string $model = 'a/one', RequestKind $kind = RequestKind::Turn, string $all = 'aaaa', int $messages = 5): RequestObservation {
        return new RequestObservation($model, 'high', $kind, 'tttt', 'ssss', 'hhhh', $all, $messages, 2, 10, 20, 30, 40, 1234, true, 3, [RequestPart::Tools, RequestPart::Tail], CacheMissCause::Tools, 9000);
    }

    private function call(?RequestObservation $seen, ?string $error = null): void {
        $this->calls->record(new LlmCall($this->conversation, 'agent', 'a/one-dated', 'stop', $error, 100, 10, 900, 50, 0, 0.25, 5, observation: $seen));
    }

    /** @return array<string, mixed> */
    private function row(): array {
        return $this->db->execute('SELECT * FROM llm_calls WHERE conversation_id = ? ORDER BY id DESC LIMIT 1', [$this->conversation])->fetchRow() ?? [];
    }

    /** spec: brief/agent-loop.md#постоянная-часть-отрезком */
    public function testTheSmallestAndTheLargestRequestOfAPairAreFound(): void {
        $sized = static fn(int $chars, string $tools = 'tttt'): RequestObservation => new RequestObservation('a/one', null, RequestKind::Turn, $tools, 'ssss', 'hhhh', 'aaaa', 5, 2, 10, 20, $chars, 0);
        foreach ([500, 100, 9000, 700] as $chars) {
            $this->call($sized($chars));
        }
        $this->call($sized(5, 'other'));
        $this->call($sized(7), 'timeout');

        $sizes = array_column($this->calls->sizes($this->conversation, 'a/one', 'tttt', 'ssss'), 'tokens', 'chars');
        ksort($sizes);
        self::assertSame([100 => 1050, 9000 => 1050], $sizes);
        self::assertSame([], $this->calls->sizes($this->conversation, 'b/two', 'tttt', 'ssss'));
    }

    public function testAnObservationIsWrittenAndReadBack(): void {
        self::assertFalse($this->calls->requestsBefore($this->conversation, 'a/one')->any);
        $this->call(self::seen());
        $row = $this->row();
        self::assertSame(['tools,tail', 'tools', 3, 9000, 'turn', 1234, true, 20], [$row['request_diff'], $row['cache_miss'], $row['diverged_at'], $row['idle_ms'], $row['request_kind'], $row['predicted_tokens'], $row['anchored'], $row['fixed_other']]);

        $this->call(self::seen(kind: RequestKind::Closing, all: 'cccc'));
        $this->call(self::seen(all: 'ffff'), 'timeout');
        $known = $this->calls->requestsBefore($this->conversation, 'a/one');
        self::assertSame([true, false], [$known->any, $known->other]);
        $last = $known->last;
        self::assertNotNull($last);
        self::assertSame(['tttt', 'ssss', 'hhhh', 'aaaa', 5, 2, 'high', 900, 50, 1050], [$last->tools, $last->system, $last->head, $last->all, $last->messages, $last->headMessages, $last->effort, $last->read, $last->written, $last->prompt]);
        self::assertEqualsWithDelta(microtime(true), $last->endedAt ?? 0.0, 120.0);

        $other = $this->calls->requestsBefore($this->conversation, 'b/two');
        self::assertSame([null, true, true], [$other->last, $other->any, $other->other]);
    }

    public function testABrokenObservationDoesNotLoseTheRowOfTheSpend(): void {
        $this->call(self::seen(messages: 3_000_000_000));
        $row = $this->row();
        self::assertSame([100, null, null], [$row['input_tokens'], $row['messages'], $row['fp_all']]);
        self::assertEqualsWithDelta(0.25, (float) (is_scalar($row['cost_usd']) ? $row['cost_usd'] : 0), 0.0001);
    }

    public function testACallWithoutAnObservationIsWrittenAsBefore(): void {
        $this->call(null);
        self::assertNull($this->row()['request_kind']);
        self::assertTrue($this->calls->requestsBefore($this->conversation, 'a/one')->any);
    }
}
