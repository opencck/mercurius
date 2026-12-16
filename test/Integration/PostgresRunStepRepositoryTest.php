<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use Amp\Postgres\PostgresConnection;
use OpenCCK\Domain\Repository\RunStepRepository;
use OpenCCK\Infrastructure\Repository\PostgresRunStepRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * spec: brief/client-app.md#подробности-шага
 *
 * @group integration
 */
final class PostgresRunStepRepositoryTest extends AsyncTestCase {
    private PostgresConnection $db;
    private PostgresRunStepRepository $steps;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
        $this->steps = new PostgresRunStepRepository($this->db);
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }

    public function testStepsWaitForTheirAnswerAndComeWithIt(): void {
        $first = $this->steps->add(7, 'a', 'ws:p1', 'st1', false, ['tool' => 'write_file', 'detail' => null], 'member:1', ['files' => [['path' => 'ы.txt']]]);
        $this->steps->add(7, 'b', 'ws:p1', 'st2', true, ['tool' => 'run_command', 'detail' => null], null, null);
        $this->steps->add(8, 'a', 'ws:p1', 'st3', false, ['tool' => 'other', 'detail' => null], null, null);
        $this->steps->answered('ws:p1', 'st2', 'm1');

        $of = $this->steps->ofMessages('ws:p1', ['m1', 'm2']);
        self::assertSame(['m1'], array_keys($of));
        self::assertSame([['write_file', $first, false], ['run_command', null, true]], array_map(static fn($s): array => [$s->info['tool'], $s->info['detail'], $s->failed], $of['m1']));
        self::assertSame(['files' => [['path' => 'ы.txt']]], $this->steps->find('ws:p1', (int) $first)?->detail);
        self::assertNull($this->steps->find('ws:p2', (int) $first), 'another chat');

        self::assertSame(0, $this->steps->prune(30));
        $this->db->query("UPDATE run_steps SET created_at = now() - interval '31 days'");
        self::assertSame(1, $this->steps->prune(30));
        self::assertNull($this->steps->ofMessages('ws:p1', ['m1'])['m1'][0]->info['detail'], 'the line stays, what was behind it is gone');

        $this->steps->forgetMessage('ws:p1', 'm1');
        self::assertSame([], $this->steps->ofMessages('ws:p1', ['m1']));
    }

    public function testARunIsReadByItsNumberAndTheLastThatChangedFilesIsFound(): void {
        $files = static fn(string $path): array => ['files' => [['path' => $path]], 'command' => null];
        $first = $this->steps->add(7, 'a', 'telegram:42', '', false, ['tool' => 'write_file'], 'member:1', $files('a.txt'));
        $second = $this->steps->add(7, 'b', 'telegram:42', '', true, ['tool' => 'run_command'], 'member:1', ['files' => [], 'command' => 'ls']);
        $this->steps->add(8, 'a', 'telegram:42', '', false, ['tool' => 'run_command'], 'member:1', ['files' => [], 'command' => 'ls']);
        $this->steps->add(9, 'a', 'telegram:-100', '', false, ['tool' => 'write_file'], 'member:1', $files('b.txt'));

        self::assertSame([$first, $second], array_map(static fn($s): int => $s->id, $this->steps->ofRun(7)));
        self::assertSame($files('a.txt'), $this->steps->findOfRun(7, (int) $first)?->detail);
        self::assertNull($this->steps->findOfRun(8, (int) $first), 'a step of another run');
        self::assertSame([$first], array_map(static fn($s): int => $s->id, $this->steps->changedOfRun(7, 5)));
        $zero = $this->steps->add(10, 'z', 'telegram:44', '', false, ['tool' => "run\0"], 'member:1', ['files' => [], 'command' => "a\0b"]);
        self::assertSame('ab', $this->steps->findOfRun(10, (int) $zero)?->detail['command'] ?? null, 'a zero byte does not lose the step');
        self::assertSame([7, 9, null], [$this->steps->lastChanged('telegram:42'), $this->steps->lastChanged('telegram:-100'), $this->steps->lastChanged('telegram:43')]);
        $this->db->query("UPDATE run_steps SET created_at = now() - interval '31 days'");
        $this->steps->prune(30);
        self::assertNull($this->steps->lastChanged('telegram:42'), 'what is no longer kept is not offered');
    }

    public function testARunHasItsFill(): void {
        $this->db->execute("INSERT INTO run_steps (run_id, call_id, chat_id, stream_id, failed, info) SELECT 9, 'c', 'ws:p1', 's', false, '{}' FROM generate_series(1, ?::int)", [RunStepRepository::OF_RUN_MAX]);
        self::assertNull($this->steps->add(9, 'x', 'ws:p1', 's', false, [], null, null));
        $this->steps->forget('ws:p1');
        self::assertIsInt($this->steps->add(9, 'x', 'ws:p1', 's', false, [], null, null));
    }
}
