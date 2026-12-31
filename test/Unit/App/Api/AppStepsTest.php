<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Mercurius\Messenger\ChatType;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\StepInfo;
use OpenCCK\App\Api\AppHistory;
use OpenCCK\App\Api\AppSteps;
use OpenCCK\App\Agent\Step\RunningSteps;
use OpenCCK\App\Agent\Step\StepKey;
use OpenCCK\App\Service\PlaceKind;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Messenger\AppChat;
use OpenCCK\Test\Support\InMemoryAppChatRepository;
use OpenCCK\Test\Support\InMemoryAppMessageRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use OpenCCK\Test\Support\InMemoryRunStepRepository;
use OpenCCK\Test\Support\TelegramIds;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/client-app.md#подробности-шага
 */
final class AppStepsTest extends TestCase {
    private InMemoryRunStepRepository $rows;
    private InMemoryAppChatRepository $chats;
    private InMemoryProjectRepository $projects;
    private AppSteps $steps;

    protected function setUp(): void {
        $this->rows = new InMemoryRunStepRepository();
        $this->chats = new InMemoryAppChatRepository();
        $this->projects = new InMemoryProjectRepository();
        $this->steps = new AppSteps($this->rows, $this->chats, $this->projects);
        PlaceKind::use(fn(string $chat): ChatType => AppChat::idOf($chat) !== null && $this->chats->find((int) AppChat::idOf($chat))?->kind === AppChat::SHARED ? ChatType::Group : ChatType::Private);
    }

    protected function tearDown(): void {
        PlaceKind::use(TelegramIds::kinds());
    }

    /** @param positive-int $id */
    private static function member(int $id, bool $agentOwner = false, MemberStatus $status = MemberStatus::Active): Member {
        return new Member($id, MemberType::Human, $agentOwner ? Role::admin() : Role::user(), null, $status);
    }

    private function sees(Member $m, string $chat, string $scope): bool {
        $id = $this->rows->add(1, 'c', $chat, 's', false, [], $scope, ['files' => []]);
        self::assertIsInt($id);
        return $this->steps->detail($m, $chat, $id) !== null;
    }

    public function testWhoSeesWhatIsBehindAStep(): void {
        $project = $this->projects->create('Site', 'goal', 1);
        $other = $this->projects->create('Other', 'goal', 1);
        $this->projects->share($project->id, 2, 'write', 1);
        $this->projects->share($project->id, 3, 'read', 1);
        $this->projects->share($other->id, 2, 'write', 1);
        $shared = AppChat::PREFIX . $this->chats->create(AppChat::SHARED, $project->id, 1, 'Team')->id;
        $mine = AppChat::PREFIX . $this->chats->create(AppChat::PRIVATE, $project->id, 3, 'Mine')->id;
        $scope = 'project:' . $project->id;

        self::assertTrue($this->sees(self::member(2), $shared, $scope), 'writes in the project');
        self::assertFalse($this->sees(self::member(3), $shared, $scope), 'only reads it');
        self::assertTrue($this->sees(self::member(3), $mine, $scope), 'their own chat with the agent');
        self::assertFalse($this->sees(self::member(4), $shared, $scope), 'no access any more');
        self::assertFalse($this->sees(self::member(2), $shared, 'project:' . $other->id), 'a chat of another project');
        self::assertFalse($this->sees(self::member(2), $shared, 'member:1'), 'the folder or the machine of another');
        self::assertTrue($this->sees(self::member(2), $shared, 'member:2'), 'their own machine');
        self::assertFalse($this->sees(self::member(2), $shared, 'owners'));
        self::assertTrue($this->sees(self::member(9, true), $shared, 'owners'));

        $id = $this->rows->add(1, 'c', $mine, 's', false, [], $scope, ['files' => []]);
        self::assertNull($this->steps->detail(self::member(2), $shared, (int) $id), 'a step of another chat is not found');
    }

    /** spec: brief/client-app.md#подробности-шага — a run is read by its number wherever it went, by who may see it */
    /** spec: brief/network.md#управление-по-a2a — a turn a peer started is read by that peer, whole */
    public function testTheTurnOfAPeerIsReadByThatPeerAlone(): void {
        $this->steps->useRuns(static fn(int $run): int => 5, static fn(): bool => false);
        $id = (int) $this->rows->add(10, 'c1', 'a2a:a2a-5-ctx-1', '', false, ['tool' => 'delegate_task', 'kind' => 'delegate', 'target' => 'a.ts'], 'member:5', ['files' => []]);
        $parts = [['run' => 11, 'goal' => 'the sea', 'state' => 'running']];

        self::assertSame('a.ts', $this->steps->ofRun(self::member(5), 10)['steps'][0]['target'] ?? null);
        self::assertNotNull($this->steps->detailOfRun(self::member(5), 10, $id));
        self::assertSame($parts, $this->steps->given(self::member(5), 10, 'a2a:a2a-5-ctx-1', $parts));
        self::assertNull($this->steps->ofRun(self::member(6), 10), 'another peer');
        self::assertNull($this->steps->given(self::member(6), 10, 'a2a:a2a-5-ctx-1', $parts));
        self::assertNotNull($this->steps->ofRun(self::member(9, true), 10), 'an owner of the agent');
    }

    public function testARunIsReadByItsNumberByWhoMaySeeIt(): void {
        $project = $this->projects->create('Site', 'goal', 1);
        $this->projects->share($project->id, 2, 'write', 1);
        $this->projects->share($project->id, 3, 'read', 1);
        $this->projects->activate('telegram', '-100500', $project->id, '7');
        PlaceKind::use(TelegramIds::kinds());
        $reads = fn(Member $m, string $chat): bool => $chat === 'telegram:-100500#7' && in_array($m->id, [1, 2, 3], true);
        $this->steps->useRuns(static fn(int $run): ?int => [10 => 5, 11 => 2][$run] ?? null, $reads);
        $info = ['tool' => 'write_file', 'kind' => 'edit', 'target' => 'a.ts', 'note' => '+1 −0', 'reason' => 'why', 'group' => 'g', 'fold' => false, 'approved' => false];
        // a run of member 5 in their private chat of Telegram; a run in a group of the project
        $own = (int) $this->rows->add(10, 'c1', 'telegram:55', '', false, $info, 'member:5', ['files' => []]);
        $this->rows->add(10, 'c2', 'telegram:55', '', true, $info, null, null);
        $inGroup = (int) $this->rows->add(11, 'c1', 'telegram:-100500#7', '', false, $info, 'project:' . $project->id, ['files' => []]);
        $machine = (int) $this->rows->add(11, 'c2', 'telegram:-100500#7', '', false, $info, 'member:2', ['files' => []]);

        $mine = $this->steps->ofRun(self::member(5), 10);
        self::assertSame([null, [StepKey::of(10, 'c1'), 'done', 'a.ts', $own, $own], [StepKey::of(10, 'c2'), 'failed', 'a.ts', null, $own + 1]], [$mine === null ? 0 : $mine['chat'], ...array_map(static fn(array $s): array => [$s['step'], $s['state'], $s['target'], $s['detail'], $s['row']], $mine['steps'] ?? [])]);
        self::assertNull($this->steps->ofRun(self::member(2), 10), 'a private chat of another');
        self::assertNotNull($this->steps->ofRun(self::member(9, true), 10), 'an owner of the agent');
        self::assertNull($this->steps->ofRun(self::member(5), 99), 'no such run');
        self::assertNull($this->steps->ofRun(self::member(5, status: MemberStatus::Rejected), 10));

        $group = $this->steps->ofRun(self::member(3), 11);
        self::assertSame(['telegram:-100500#7', ['', ''], ['', '']], [$group['chat'] ?? null, ...array_map(static fn(array $s): array => [$s['target'], $s['reason']], $group['steps'] ?? [])], 'others read the chat: no paths, no errors');
        self::assertNull($this->steps->ofRun(self::member(4), 11), 'does not read the place');

        self::assertNotNull($this->steps->detailOfRun(self::member(5), 10, $own));
        self::assertNotNull($this->steps->detailOfRun(self::member(2), 11, $inGroup), 'writes in the project of the place');
        self::assertNull($this->steps->detailOfRun(self::member(3), 11, $inGroup), 'only reads it');
        self::assertNull($this->steps->detailOfRun(self::member(1), 11, $machine), 'the machine of another');
        self::assertNotNull($this->steps->detailOfRun(self::member(2), 11, $machine));
        self::assertNull($this->steps->detailOfRun(self::member(5), 10, $inGroup), 'a step of another run');
        self::assertNull($this->steps->detailOfRun(self::member(2), 10, $own));
    }

    /** spec: brief/client-app.md#подробности-шага — a run that goes on is read with the step that runs now, by the same right */
    public function testARunThatGoesOnIsReadWithTheStepThatRunsNow(): void {
        PlaceKind::use(TelegramIds::kinds());
        $this->steps->useRuns(static fn(int $run): ?int => [10 => 5, 11 => 5, 12 => 5][$run] ?? null, static fn(Member $m, string $chat): bool => $m->id === 3);
        $running = new \OpenCCK\App\Agent\Step\RunningSteps();
        $goes = [10 => true, 11 => true];
        $this->steps->useRunning($running, static function (int $run) use (&$goes): bool { return $goes[$run] ?? false; });
        $info = new \Mercurius\Messenger\StepInfo('run_command', 'command', 'make', reason: 'why');
        $running->began(10, 'x', $info, 'telegram:55');
        $running->began(11, 'x', $info, 'telegram:-100500#7');
        $running->began(12, 'x', $info, 'telegram:55');
        $told = fn(Member $member, int $run): ?array => ($r = $this->steps->ofRun($member, $run)) === null ? null : [$r['going'], ...array_map(static fn(array $s): array => [$s['step'], $s['state'], $s['target'], $s['detail']], $r['steps'])];

        self::assertSame([true, [$now = StepKey::of(10, 'x'), 'running', 'make', null]], $told(self::member(5), 10), 'no step has ended yet');
        self::assertNull($told(self::member(2), 10), 'the run of another');
        self::assertSame([true, [StepKey::of(11, 'x'), 'running', '', null]], $told(self::member(3), 11), 'others read the chat: no command');
        self::assertNull($told(self::member(4), 11), 'does not read the place');
        self::assertNull($told(self::member(5), 12), 'it does not go on and left no steps');

        $this->rows->add(10, 'c', 'telegram:55', '', false, ['tool' => 'read_file', 'target' => 'a.ts', 'detail' => null], null, null);
        self::assertSame([true, [$ended = StepKey::of(10, 'c'), 'done', 'a.ts', null], [$now, 'running', 'make', null]], $told(self::member(5), 10));
        $goes = [];
        self::assertSame([false, [$ended, 'done', 'a.ts', null]], $told(self::member(5), 10), 'nothing runs in a run that is over');
    }

    private AppHistory $history;
    /** @var list<string> */
    private array $waiting = [];
    private RunningSteps $running;

    /** A history whose messages and steps take their places from one sequence. */
    private function chat(): void {
        $messages = new InMemoryAppMessageRepository();
        $this->rows = new InMemoryRunStepRepository($messages);
        $this->steps = new AppSteps($this->rows, $this->chats, $this->projects);
        $this->running = new RunningSteps();
        $this->steps->useRunning($this->running, static fn(int $run): bool => true);
        $this->history = new AppHistory($messages, 'Mercurius');
        $this->history->useSteps($this->steps);
        $this->history->useWaiting(fn(string $chat): array => $this->waiting);
    }

    private function act(string $call, int $run = 7, string $chat = 'ws:p1'): void {
        $this->rows->add($run, $call, $chat, 'st', false, ['tool' => 'write_file', 'kind' => 'edit', 'target' => $call], null, null);
    }

    private function think(string $text, string $chat = 'ws:p1'): void {
        $this->rows->add(7, 'thought:' . $text, $chat, 'st', false, StepInfo::thought($text)->toArray(), null, null);
    }

    private function person(string $id): void {
        $this->history->heard(new IncomingMessage('ws', 'ws:p1', 'p7', null, 'Vera', $id, $id, null, false, new \DateTimeImmutable(), 'ws:' . $id));
    }

    private function bot(string $id): void {
        $this->history->sent('ws:p1', ['type' => 'message', 'id' => $id, 'text' => $id]);
    }

    /** @param list<array<string, mixed>> $steps */
    private static function words(array $steps): string {
        return implode(' ', array_map(static fn(array $s): string => (string) json_encode($s['text'] ?? $s['target'] ?? null), $steps));
    }

    /**
     * @param array<string, mixed> $page
     * @return list<string> the feed as it is read: steps, then the message under them; the tail after the last
     */
    private static function feed(array $page): array {
        $out = [];
        /** @var array{id: string, steps?: list<array<string, mixed>>} $item */
        foreach (is_array($page['items'] ?? null) ? $page['items'] : [] as $item) {
            $out[] = trim(str_replace('"', '', self::words($item['steps'] ?? [])) . ' [' . $item['id'] . ']');
        }
        /** @var list<array<string, mixed>>|null $tail */
        $tail = $page['tail'] ?? null;
        return $tail === null ? $out : [...$out, str_replace('"', '', self::words($tail))];
    }

    /** spec: brief/client-app.md#порядок-ленты */
    public function testStepsAndThoughtsStandWhereTheyHappened(): void {
        $this->chat();
        $this->person('q1');
        $this->think('plan');
        $this->act('a1');
        $this->bot('b1');
        $this->act('a2');
        self::assertSame(['[q1]', 'plan a1 [b1]', 'a2'], self::feed($this->history->page('ws:p1', null, 10)));

        // two steps run side by side; one of them has just ended and is not forgotten by the memory yet
        $this->running->began(7, 'a2', new StepInfo('write_file', 'edit', 'a2'), 'ws:p1');
        $this->running->began(7, 'a3', new StepInfo('write_file', 'edit', 'a3'), 'ws:p1');
        $this->running->began(9, 'z', new StepInfo('write_file', 'edit', 'z'), 'ws:p2');
        $tail = $this->history->page('ws:p1', null, 10)['tail'] ?? [];
        self::assertSame([['a2', 'done', 7], ['a3', 'running', 7]], array_map(static fn(array $s): array => [$s['target'] ?? null, $s['state'] ?? null, $s['run'] ?? null], $tail));

        // the answer of a stream takes its place as any message
        $this->running->ended(7, 'a2');
        $this->history->sent('ws:p1', ['type' => 'stream.stop', 'stream' => 'st', 'text' => 'Done', 'message' => 'b2']);
        self::assertSame(['[q1]', 'plan a1 [b1]', 'a2 [b2]', 'a3'], self::feed($this->history->page('ws:p1', null, 10)));
    }

    /** spec: brief/client-app.md#порядок-ленты — a message sent during the work stands under it, and goes in when the model gets it */
    public function testAMessageSentDuringTheWorkTakesItsPlaceWhenTheModelGetsIt(): void {
        $this->chat();
        $this->person('q1');
        $this->act('a1');
        $this->person('q2');
        $this->waiting = ['q2'];
        $this->act('a2');
        self::assertSame(['[q1]', '[q2]', 'a1 a2'], self::feed($this->history->page('ws:p1', null, 10)), 'no step belongs to one that waits');

        $this->waiting = [];
        $this->history->taken('ws:p1', ['q2']);
        $this->act('a3');
        self::assertSame(['[q1]', 'a1 a2 [q2]', 'a3'], self::feed($this->history->page('ws:p1', null, 10)));
        self::assertSame(['[q1]', '[q2]', 'a1 a2'], (function (): array {
            // dropped by a stop: it stays where it was sent
            $this->chat();
            $this->person('q1');
            $this->person('q2');
            $this->act('a1');
            $this->act('a2');
            return self::feed($this->history->page('ws:p1', null, 10));
        })());
    }

    public function testPagesMeetWithoutLosingAStep(): void {
        $this->chat();
        foreach (range(1, 6) as $i) {
            $this->act('a' . $i);
            $i % 2 === 0 ? $this->bot('m' . $i) : $this->person('m' . $i);
        }
        $this->act('last');
        $newest = $this->history->page('ws:p1', null, 2);
        self::assertSame(['a5 [m5]', 'a6 [m6]', 'last'], self::feed($newest));
        $older = $this->history->page('ws:p1', $newest['next'], 2);
        self::assertSame(['a3 [m3]', 'a4 [m4]'], self::feed($older), 'an older page has no tail');
        $row = $older['items'][0]['row'] ?? 0;
        self::assertSame(['a4 [m4]', 'a5 [m5]'], self::feed($this->history->page('ws:p1', null, 2, $row)));
        self::assertSame(['a4 [m4]', 'a5 [m5]', 'a6 [m6]', 'last'], self::feed($this->history->page('ws:p1', null, 10, $row)), 'it reaches the end');
        self::assertSame(['a3 [m3]', 'a4 [m4]'], self::feed($this->history->pageAt('ws:p1', 'm4', 2)));
        self::assertSame(['a5 [m5]', 'a6 [m6]', 'last'], self::feed($this->history->pageAt('ws:p1', 'm6', 2)));
    }

    public function testADeletedAnswerTakesItsStepsAndAMessageOfAPersonDoesNot(): void {
        $this->chat();
        $this->act('a1');
        $this->person('q1');
        $this->act('a2');
        $this->bot('b1');
        $this->act('a3');
        $this->bot('b2');
        $this->history->deleted('ws:p1', 'b1');
        self::assertSame(['a1 [q1]', 'a3 [b2]', ''], self::feed($this->history->page('ws:p1', null, 10)));
        $this->history->deleted('ws:p1', 'q1');
        self::assertSame(['a1 a3 [b2]', ''], self::feed($this->history->page('ws:p1', null, 10)));
    }

    public function testAPageAndARunStayWithinTheirBytes(): void {
        $this->chat();
        foreach (range(1, 400) as $i) {
            $this->think($i . str_repeat('ы', 7000));
        }
        $this->bot('b1');
        foreach (range(401, 800) as $i) {
            $this->rows->add(8, 'thought:' . $i, 'ws:p1', 'st', false, StepInfo::thought($i . str_repeat('ы', 7000))->toArray(), null, null);
        }
        $page = $this->history->page('ws:p1', null, 10);
        self::assertLessThanOrEqual(AppHistory::PAGE_BYTES, strlen((string) json_encode($page, JSON_UNESCAPED_UNICODE)));
        $texts = array_column($page['tail'] ?? [], 'text');
        $newest = array_pop($texts);
        self::assertTrue(is_string($newest) && str_starts_with($newest, '800'), 'the newest are told');
        self::assertNotSame([], $page['items'][0]['steps'] ?? []);
        $this->steps->useRuns(static fn(int $run): int => 5, static fn(): bool => true);
        self::assertLessThanOrEqual(AppHistory::PAGE_BYTES + 100, strlen((string) json_encode($this->steps->ofRun(self::member(5), 7), JSON_UNESCAPED_UNICODE)));
    }

    /** spec: brief/client-app.md#ход-субагента */
    public function testInAChatOthersReadASubagentTellsItsWordsToItsMemberAlone(): void {
        $project = $this->projects->create('Site', 'goal', 1);
        $this->projects->share($project->id, 3, 'read', 1);
        $chat = AppChat::PREFIX . $this->chats->create(AppChat::SHARED, $project->id, 1, 'Team')->id;
        $this->steps->useRuns(static fn(int $run): ?int => $run === 7 || $run === 8 ? 2 : null, static fn(Member $m, string $to): bool => $to === $chat);
        $running = new RunningSteps();
        $this->steps->useRunning($running, static fn(int $run): bool => $run === 8);
        $parts = [['run' => 7, 'goal' => 'the secret goal', 'state' => 'done']];
        $this->rows->add(6, 'd', $chat, 's', false, (new StepInfo('delegate_task', 'delegate'))->withParts($parts)->toArray(), null, null);
        $this->rows->add(7, 't', $chat, '', false, StepInfo::thought('I look')->toArray(), null, null, false);
        $this->rows->add(7, 'a', $chat, '', false, (new StepInfo('read_file', 'read', '/a/b'))->toArray(), null, null, false);
        $this->rows->add(7, 'report', $chat, '', false, StepInfo::report('Found it')->toArray(), null, null, false);

        $kinds = fn(Member $m): array => array_column($this->steps->ofRun($m, 7)['steps'] ?? [], 'kind');
        self::assertSame([['thought', 'read', 'report'], ['read']], [$kinds(self::member(2)), $kinds(self::member(3))]);
        [$tail] = $this->steps->tail($chat, 0, 100_000);
        self::assertSame([[['run' => 7, 'goal' => '', 'state' => 'done']]], array_column($tail, 'parts'), 'the parts say how they go, not what they are about');

        // a list of subagents: the goals for the member and an owner of the agent, nothing of a private chat for others
        $hidden = [['goal' => ''] + $parts[0]];
        $given = fn(Member $m, string $in): ?array => $this->steps->given($m, 7, $in, $parts);
        self::assertEquals([$parts, $hidden, $parts], [$given(self::member(2), $chat), $given(self::member(3), $chat), $given(self::member(9, true), $chat)]);
        self::assertEquals([$parts, null], [$given(self::member(2), 'ws:p2'), $given(self::member(3), 'ws:p2')]);

        // one that has done nothing yet can be opened, and no feed has its steps
        $running->opened(8, $chat);
        self::assertSame([true, []], array_values(array_slice($this->steps->ofRun(self::member(2), 8) ?? [], 1)));
        $running->began(8, 'x', new StepInfo('read_file', 'read', '/a/b'), $chat, inFeed: false);
        self::assertCount(1, $this->steps->ofRun(self::member(2), 8)['steps'] ?? []);
        self::assertSame([], $running->inChat($chat));
    }

    public function testInAChatOthersReadTheLineNamesNoPathAndNoError(): void {
        $chat = AppChat::PREFIX . $this->chats->create(AppChat::SHARED, $this->projects->create('Site', 'goal', 1)->id, 1, 'Team')->id;
        $this->chat();
        $this->rows->add(7, 'c1', $chat, 'st1', true, ['tool' => 'write_file', 'target' => '/home/ann/a.txt', 'reason' => 'no room in /home/ann', 'note' => ''], null, null);
        $this->think('I look', $chat);
        $this->running->began(7, 'c2', new StepInfo('write_file', 'edit', '/home/ann/b.txt'), $chat);
        $tail = $this->history->page($chat, null, 10)['tail'] ?? [];
        self::assertCount(3, $tail);
        self::assertStringNotContainsString('ann', (string) json_encode($tail));
        self::assertSame('I look', $tail[1]['text'] ?? null, 'a thought was seen by everybody while it was written');
    }
}
