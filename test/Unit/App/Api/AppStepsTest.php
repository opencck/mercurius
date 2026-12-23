<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Mercurius\Messenger\ChatType;
use OpenCCK\App\Api\AppHistory;
use OpenCCK\App\Api\AppSteps;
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
        self::assertSame([null, ['s' . $own, 'done', 'a.ts', $own], ['s' . ($own + 1), 'failed', 'a.ts', null]], [$mine === null ? 0 : $mine['chat'], ...array_map(static fn(array $s): array => [$s['step'], $s['state'], $s['target'], $s['detail']], $mine['steps'] ?? [])]);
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

        self::assertSame([true, ['r1', 'running', 'make', null]], $told(self::member(5), 10), 'no step has ended yet');
        self::assertNull($told(self::member(2), 10), 'the run of another');
        self::assertSame([true, ['r2', 'running', '', null]], $told(self::member(3), 11), 'others read the chat: no command');
        self::assertNull($told(self::member(4), 11), 'does not read the place');
        self::assertNull($told(self::member(5), 12), 'it does not go on and left no steps');

        $id = (int) $this->rows->add(10, 'c', 'telegram:55', '', false, ['tool' => 'read_file', 'target' => 'a.ts', 'detail' => null], null, null);
        self::assertSame([true, ['s' . $id, 'done', 'a.ts', null], ['r1', 'running', 'make', null]], $told(self::member(5), 10));
        $goes = [];
        self::assertSame([false, ['s' . $id, 'done', 'a.ts', null]], $told(self::member(5), 10), 'nothing runs in a run that is over');
    }

    public function testThePageOfTheHistoryCarriesTheStepsThatLedToTheAnswer(): void {
        $history = new AppHistory(new InMemoryAppMessageRepository(), 'Mercurius');
        $history->useSteps($this->steps);
        $info = ['tool' => 'write_file', 'target' => 'a.txt', 'reason' => 'why', 'note' => '+1 −0'];
        $this->rows->add(7, 'c1', 'ws:p1', 'st1', false, $info, 'member:1', ['files' => []]);
        // the run waited for a card and went on in another stream
        $this->rows->add(7, 'c2', 'ws:p1', 'st2', true, $info, null, null);
        $history->sent('ws:p1', ['type' => 'stream.stop', 'stream' => 'st2', 'text' => 'Done', 'message' => 'm1']);

        $steps = $history->page('ws:p1', null, 10)['items'][0]['steps'] ?? [];
        self::assertSame([['done', 'a.txt', 1], ['failed', 'a.txt', null]], array_map(static fn(array $s): array => [$s['state'] ?? null, $s['target'] ?? null, $s['detail'] ?? null], $steps));

        // an answer too long for a stream comes as messages: the first takes the steps
        $this->rows->add(8, 'c1', 'ws:p1', 'st3', false, $info, null, null);
        $history->sent('ws:p1', ['type' => 'stream.stop', 'stream' => 'st3', 'text' => '', 'message' => null]);
        $history->sent('ws:p1', ['type' => 'message', 'id' => 'm2', 'text' => 'Long']);
        self::assertCount(1, $history->page('ws:p1', null, 10)['items'][1]['steps'] ?? []);

        $history->deleted('ws:p1', 'm1');
        self::assertSame([], $this->rows->ofMessages('ws:p1', ['m1']));
    }

    public function testInAChatOthersReadTheLineNamesNoPathAndNoError(): void {
        $chat = AppChat::PREFIX . $this->chats->create(AppChat::SHARED, $this->projects->create('Site', 'goal', 1)->id, 1, 'Team')->id;
        $this->rows->add(7, 'c1', $chat, 'st1', true, ['tool' => 'write_file', 'target' => '/home/ann/a.txt', 'reason' => 'no room in /home/ann', 'note' => ''], null, null);
        $this->rows->answered($chat, 'st1', 'm1');
        self::assertStringNotContainsString('ann', (string) json_encode($this->steps->ofMessages($chat, ['m1'])));
    }
}
