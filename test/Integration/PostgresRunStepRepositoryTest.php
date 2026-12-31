<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use Amp\Postgres\PostgresConnection;
use OpenCCK\Domain\Messenger\AppMessage;
use OpenCCK\Domain\Repository\RunStepRepository;
use OpenCCK\Infrastructure\Repository\PostgresAppMessageRepository;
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

    private static function message(string $id): AppMessage {
        return new AppMessage(0, 'ws:p1', $id, AppMessage::BOT, null, 'Mercurius', $id, null, [], [], new \DateTimeImmutable());
    }

    /** spec: brief/client-app.md#порядок-ленты — messages and steps are numbered by one sequence */
    public function testStepsStandBetweenTheMessagesOfTheirChat(): void {
        $messages = new PostgresAppMessageRepository($this->db);
        $messages->add(self::message('m1'));
        $first = $this->steps->add(7, 'a', 'ws:p1', 'st1', false, ['tool' => 'write_file', 'detail' => null], 'member:1', ['files' => [['path' => 'ы.txt']]]);
        $this->steps->add(7, 'b', 'ws:p1', 'st2', true, ['tool' => 'run_command', 'detail' => null], null, null);
        $this->steps->add(9, 'sub', 'ws:p1', '', false, ['tool' => 'other'], null, null, false);
        $messages->add(self::message('m2'));
        $this->steps->add(8, 'a', 'ws:p1', 'st3', false, ['tool' => 'other', 'detail' => null], null, null);
        $this->steps->add(8, 'a', 'ws:p2', 'st3', false, ['tool' => 'other', 'detail' => null], null, null);

        $last = $messages->rowBefore('ws:p1', null);
        $before = $messages->rowBefore('ws:p1', $last);
        self::assertSame([$before, 0], [$messages->rowBefore('ws:p1', null, ['m2']), $messages->rowBefore('ws:p1', $before)]);
        $between = $this->steps->between('ws:p1', $before, $last);
        self::assertSame([['write_file', 'a', $first, false], ['run_command', 'b', null, true]], array_map(static fn($s): array => [$s->info['tool'], $s->callId, $s->info['detail'], $s->failed], $between));
        self::assertSame(['other'], array_map(static fn($s): mixed => $s->info['tool'], $this->steps->between('ws:p1', $last, null)));
        self::assertCount(1, $this->steps->ofRun(9), 'a step out of the feed is read by its run');
        self::assertSame(['files' => [['path' => 'ы.txt']]], $this->steps->find('ws:p1', (int) $first)?->detail);
        self::assertNull($this->steps->find('ws:p2', (int) $first), 'another chat');

        self::assertSame(0, $this->steps->prune(30));
        $this->db->query("UPDATE run_steps SET created_at = now() - interval '31 days'");
        self::assertSame(1, $this->steps->prune(30));
        self::assertNull($this->steps->between('ws:p1', $before, $last)[0]->info['detail'], 'the line stays, what was behind it is gone');

        // a message the model has got moves under everything
        $messages->toEnd('ws:p1', 'm1');
        self::assertGreaterThan($last, $messages->rowBefore('ws:p1', null));
        self::assertCount(3, $this->steps->between('ws:p1', 0, null));
        $this->steps->forgetBetween('ws:p1', 0, $last);
        self::assertCount(1, $this->steps->between('ws:p1', 0, null));
    }

    /** spec: brief/client-app.md#ход-субагента — the steps of a subagent go with the call that gave it the work */
    public function testACallKeepsThePartsItGaveAway(): void {
        $id = function (string $sql): int {
            $id = $this->db->query($sql . ' RETURNING id')->fetchRow()['id'] ?? null;
            self::assertIsInt($id);
            return $id;
        };
        $member = $id("INSERT INTO members (type, role) VALUES ('human', 'user')");
        $talk = static fn(string $chat): int => $id("INSERT INTO conversations (member_id, messenger, chat_id) VALUES ($member, 'subagent', '$chat')");
        $run = static fn(int $conversation, string $parent): int => $id("INSERT INTO runs (conversation_id, member_id, parent_run_id, model, status, max_turns, token_budget, run_timeout, tool_timeout) VALUES ($conversation, $member, $parent, 'm', 'done', 1, 1, 1, 1)");
        $call = $run($talk('ws:p1'), 'NULL');
        $sub = $run($talk("run$call-d-1"), (string) $call);
        $other = $run($talk("run$call-d2-1-retry"), (string) $call);
        $this->steps->add($other, 'a', 'ws:p1', '', false, ['tool' => 'other'], null, null, false);
        $this->steps->add($call, 'd', 'ws:p1', 's', false, ['tool' => 'delegate_task', 'kind' => 'delegate'], null, null);
        $this->steps->add($sub, 'a', 'ws:p1', '', false, ['tool' => 'write_file'], 'member:1', ['files' => [['path' => 'a']]], false);
        $parts = [['run' => $sub, 'goal' => 'раз', 'state' => 'done']];
        $this->steps->setParts($call, 'd', $parts);
        self::assertEquals($parts, $this->steps->ofRun($call)[0]->info['parts'] ?? null);
        self::assertNull($this->steps->lastChanged('ws:p1'), 'the feed has no run that changed files');

        $given = fn(string $context): array => array_map(static fn(\OpenCCK\Domain\Agent\RunStep $s): int => $s->runId, $this->steps->givenInContext($context, 30));
        self::assertSame([[$call], []], [$given('member:' . $member), $given('project:1')]);
        $this->db->query("INSERT INTO delegations (conversation_id, run_id, member_id, call_id, reserved, status, deadline_at) SELECT conversation_id, id, member_id, 'd', 1, 'running', now() FROM runs WHERE id = $call");
        self::assertSame([], $given('member:' . $member), 'a background delegation is listed as such');

        $this->steps->forgetBetween('ws:p1', 0, (int) $this->steps->ofRun($call)[0]->pos + 1);
        self::assertSame([[], []], [$this->steps->ofRun($call), $this->steps->ofRun($sub)]);
        self::assertCount(1, $this->steps->ofRun($other), 'another call of the run keeps its own');
        self::assertFalse($this->steps->setParts($call, 'd', $parts));
        $this->steps->forgetParts($call, 'd2');
        self::assertSame([], $this->steps->ofRun($other));
        self::assertNull($this->steps->add(9, 'x', 'ws:c987654', '', false, [], null, null), 'a deleted chat keeps nothing more');
    }

    /** spec: brief/client-app.md#порядок-ленты — the steps kept before the order was get their places */
    public function testTheMigrationPlacesOldSteps(): void {
        $root = dirname(__DIR__, 2) . '/migrations/';
        $run = function (string $file) use ($root): void {
            foreach (array_filter(array_map('trim', explode(";\n", (string) preg_replace('/^--.*$/m', '', (string) file_get_contents($root . $file)) . "\n"))) as $sql) {
                $this->db->query($sql);
            }
        };
        $run('down/0202_run_steps_order.down.sql');
        try {
            $this->db->query("INSERT INTO app_messages (chat_id, message_id, author, name, text, at) VALUES ('ws:p1', 'm1', 'person', 'V', 'x', now() - interval '3 hours'), ('ws:p1', 'm2', 'bot', 'M', 'x', now() - interval '1 hour')");
            $this->db->query("INSERT INTO run_steps (run_id, call_id, chat_id, stream_id, failed, info, message_id, created_at) VALUES
                (1, 'answered', 'ws:p1', 's', false, '{}', 'm2', now() - interval '2 hours'), (1, 'lost', 'ws:p1', 's', false, '{}', 'gone', now() - interval '2 hours'),
                (1, 'open', 'ws:p1', 's', false, '{}', NULL, now()), (1, 'else', 'telegram:42', '', false, '{}', NULL, now())");
        } finally {
            $run('0202_run_steps_order.sql');
        }
        $messages = new PostgresAppMessageRepository($this->db);
        $last = $messages->rowBefore('ws:p1', null);
        $calls = fn(int $after, ?int $before): array => array_map(static fn(\OpenCCK\Domain\Agent\RunStep $s): string => $s->callId, $this->steps->between('ws:p1', $after, $before));
        self::assertSame(['answered', 'lost'], $calls($messages->rowBefore('ws:p1', $last), $last));
        self::assertSame(['open'], $calls($last, null));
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
