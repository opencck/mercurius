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
