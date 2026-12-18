<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Mercurius\Messenger\ChatType;
use OpenCCK\App\Api\AppChatError;
use OpenCCK\App\Api\AppChats;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Group\Group;
use OpenCCK\Domain\Messenger\AppChat;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Test\Support\InMemoryAppChatRepository;
use OpenCCK\Test\Support\InMemoryGroupRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use OpenCCK\Test\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

/**
 * spec: brief/client-app.md#чаты-клиентского-приложения — who sees, writes, joins, invites and manages app chats, and
 *       the bounds on them
 */
final class AppChatsTest extends TestCase {
    private InMemoryMemberRepository $members;
    private InMemoryProjectRepository $projects;
    private InMemoryGroupRepository $groups;
    private InMemoryAppChatRepository $chats;
    private RecordingLogger $log;
    private AppChats $service;
    private Member $agentOwner;
    private Member $roman;
    private Member $vera;
    private Member $oleg;
    private Project $project;

    protected function setUp(): void {
        parent::setUp();
        $this->members = new InMemoryMemberRepository();
        $this->agentOwner = $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->roman = $this->person('77', 'Roman');
        $this->vera = $this->person('78', 'Vera');
        $this->oleg = $this->person('79', 'Oleg');
        $this->projects = new InMemoryProjectRepository();
        $this->groups = new InMemoryGroupRepository();
        $this->chats = new InMemoryAppChatRepository();
        $this->log = new RecordingLogger();
        $this->service = new AppChats($this->chats, $this->projects, $this->groups, $this->members, $this->log);
        // Roman owns the project
        $this->project = $this->projects->create('Work', 'goal', $this->roman->id);
    }

    private function person(string $id, string $name): Member {
        $m = $this->members->createVisitor('telegram', $id, $name);
        return $this->members->decideVisitor($m->id, Role::user(), MemberStatus::Active) ?? $m;
    }

    private function refusal(callable $call): string {
        try {
            $call();
        } catch (AppChatError $e) {
            return $e->reason;
        }
        self::fail('No refusal');
    }

    /** spec: brief/client-app.md#личный-чат-становится-общим */
    public function testThePrivateChatOfAProjectBecomesShared(): void {
        $busy = false;
        $shared = [];
        $this->service->useConversations(static function (string $chat) use (&$busy): bool {
            return $busy;
        }, static function (string $chat) use (&$shared): void {
            $shared[] = $chat;
        });
        $this->projects->share($this->project->id, $this->vera->id, 'write', $this->roman->id);
        $this->projects->share($this->project->id, $this->oleg->id, 'read', $this->roman->id);
        $chat = $this->service->create($this->vera, AppChat::PRIVATE, $this->project->id, 'Draft');
        $id = $chat->place();
        self::assertFalse($this->service->canRead($this->oleg, $id));
        self::assertTrue($this->row($this->vera, $id)['canShare'] ?? null);

        $busy = true;
        self::assertSame(AppChatError::BUSY, $this->refusal(fn() => $this->service->share($this->vera, $chat->id)));
        self::assertSame(AppChat::PRIVATE, $this->chats->find($chat->id)?->kind, 'a run started with the rights of a private chat does not end in a shared one');
        $busy = false;
        $this->service->share($this->vera, $chat->id);

        $after = $this->chats->chats[$chat->id];
        self::assertSame([AppChat::SHARED, 'Draft', $this->vera->id], [$after->kind, $after->title, $after->creatorId]);
        self::assertSame([$this->vera->id], $this->chats->members($chat->id));
        self::assertSame($this->project->id, $this->projects->active('ws', $id)?->id);
        self::assertSame(Group::APPROVED, $this->groups->find('ws', $id)?->status);
        self::assertSame(ChatType::Group, $this->service->kind($id));
        self::assertSame([$id], $shared, 'its conversation is told once');
        self::assertTrue($this->service->canRead($this->oleg, $id), 'whoever reads the project reads the chat');
        self::assertFalse($this->service->canWrite($this->oleg, $id));
        self::assertFalse($this->row($this->vera, $id)['canShare'] ?? null);
        self::assertSame(AppChatError::FORBIDDEN, $this->refusal(fn() => $this->service->share($this->vera, $chat->id)), 'it is shared already');
    }

    /** spec: brief/client-app.md#личный-чат-становится-общим */
    public function testWhatCannotBecomeShared(): void {
        $this->projects->share($this->project->id, $this->vera->id, 'read', $this->roman->id);
        $alone = $this->service->create($this->vera, AppChat::PRIVATE, null, 'Notes');
        $reader = $this->service->create($this->vera, AppChat::PRIVATE, $this->project->id, 'Read only');

        self::assertSame(AppChatError::PROJECT, $this->refusal(fn() => $this->service->share($this->vera, $alone->id)), 'a shared chat lies in a project');
        self::assertSame(AppChatError::FORBIDDEN, $this->refusal(fn() => $this->service->share($this->vera, $reader->id)), 'the creator does not write in the project');
        self::assertSame(AppChatError::NOT_FOUND, $this->refusal(fn() => $this->service->share($this->roman, $reader->id)), 'not even the project owner sees a private chat of another');
        self::assertSame(AppChatError::NOT_FOUND, $this->refusal(fn() => $this->service->share($this->agentOwner, $reader->id)));
        self::assertFalse($this->row($this->vera, $alone->place())['canShare'] ?? null);
        self::assertFalse($this->row($this->vera, $reader->place())['canShare'] ?? null);
    }

    /** spec: brief/client-app.md#личный-чат-становится-общим — the client offers only what the server lets */
    public function testTheListTellsWhoManagesAChat(): void {
        $this->projects->share($this->project->id, $this->vera->id, 'write', $this->roman->id);
        $this->projects->share($this->project->id, $this->oleg->id, 'write', $this->roman->id);
        $this->projects->activate('telegram', '-100500', $this->project->id, '7');
        $id = $this->service->create($this->vera, AppChat::SHARED, $this->project->id, 'Team')->place();

        self::assertTrue($this->row($this->vera, $id)['canManage'] ?? null, 'the creator');
        self::assertTrue($this->row($this->roman, $id)['canManage'] ?? null, 'the project owner');
        self::assertTrue($this->row($this->agentOwner, $id)['canManage'] ?? null);
        self::assertFalse($this->row($this->oleg, $id)['canManage'] ?? null);
        self::assertFalse($this->row($this->roman, 'telegram:-100500#7')['canManage'] ?? null, 'a place is managed in its messenger');
    }

    /** @return array<string, mixed> the row of a chat in the list of a member */
    private function row(Member $m, string $chat): array {
        foreach ($this->service->visible($m) as $row) {
            if ($row['id'] === $chat) {
                return $row;
            }
        }
        self::fail('Not in the list: ' . $chat);
    }

    public function testPrivateChatIsSeenOnlyByItsCreator(): void {
        $chat = $this->service->create($this->vera, AppChat::PRIVATE, null, 'Notes');
        $id = $chat->place();

        self::assertTrue($this->service->canRead($this->vera, $id));
        self::assertTrue($this->service->canWrite($this->vera, $id));
        self::assertFalse($this->service->canRead($this->oleg, $id));
        self::assertFalse($this->service->canRead($this->agentOwner, $id));
        self::assertSame([$id], array_column($this->service->visible($this->vera), 'id'));
        self::assertSame([], $this->service->visible($this->oleg));
        self::assertSame(['ws:p' . $this->vera->id], $this->service->audience($id));
        self::assertSame(ChatType::Private, $this->service->kind($id));
        // the personal chat of a member is theirs alone
        self::assertTrue($this->service->canRead($this->vera, 'ws:p' . $this->vera->id));
        self::assertTrue($this->service->canWrite($this->vera, 'ws:p' . $this->vera->id));
        self::assertFalse($this->service->canRead($this->oleg, 'ws:p' . $this->vera->id));
        // the creator does not leave their own private chat: deleting it is the way
        self::assertSame('forbidden', $this->refusal(fn() => $this->service->leave($this->vera, $chat->id)));
    }

    public function testSharedChatNeedsAProject(): void {
        self::assertSame('project', $this->refusal(fn() => $this->service->create($this->roman, AppChat::SHARED, null, 'Team')));
        // a project the member does not see looks missing
        $foreign = $this->projects->create('Foreign', 'goal', $this->oleg->id);
        self::assertSame('project', $this->refusal(fn() => $this->service->create($this->roman, AppChat::SHARED, $foreign->id, 'Team')));
        self::assertSame('project', $this->refusal(fn() => $this->service->create($this->roman, AppChat::PRIVATE, 999, 'Mine')));
        self::assertSame([], $this->chats->chats);
    }

    public function testSharedChatIsAnApprovedGroupBoundToTheProject(): void {
        $chat = $this->service->create($this->roman, AppChat::SHARED, $this->project->id, 'Team');

        $group = $this->groups->find('ws', $chat->place());
        self::assertNotNull($group);
        self::assertSame(Group::APPROVED, $group->status);
        self::assertSame(Group::MENTION, $group->mode);
        self::assertSame($this->project->id, $this->projects->active('ws', $chat->place())?->id);
        self::assertSame([$this->roman->id], $this->chats->members($chat->id));
        self::assertSame(ChatType::Group, $this->service->kind($chat->place()));
        self::assertSame(['ws:p' . $this->roman->id], $this->service->audience($chat->place()));

        $item = $this->service->visible($this->roman)[0];
        self::assertSame(['id' => $chat->place(), 'kind' => 'shared', 'project' => $this->project->id, 'title' => 'Team', 'mentionOnly' => false, 'mirror' => false, 'archived' => false, 'lastMessageAt' => null, 'canWrite' => true, 'canManage' => true, 'canShare' => false], $item);
        // spec: brief/channels.md#зеркало-места — a shared chat keeps to itself until who manages it says otherwise
        $this->service->setMirror($this->roman, $chat->id, true);
        self::assertTrue($this->service->visible($this->roman)[0]['mirror'] ?? null);
        self::assertTrue($this->projects->mirrorOf('ws', $chat->place()));
    }

    public function testProjectWriterJoinsByHimselfReaderCannot(): void {
        $chat = $this->service->create($this->roman, AppChat::SHARED, $this->project->id, 'Team');
        $this->projects->share($this->project->id, $this->vera->id, 'write', $this->roman->id);
        $this->projects->share($this->project->id, $this->oleg->id, 'read', $this->roman->id);

        // a reader sees the chat but does not write in it
        self::assertTrue($this->service->canRead($this->oleg, $chat->place()));
        self::assertFalse($this->service->canWrite($this->oleg, $chat->place()));
        self::assertSame([false], array_column($this->service->visible($this->oleg), 'canWrite'));
        self::assertSame('forbidden', $this->refusal(fn() => $this->service->join($this->oleg, $chat->id)));

        $this->service->join($this->vera, $chat->id);
        self::assertTrue($this->service->canWrite($this->vera, $chat->place()));
        self::assertSame(['ws:p' . $this->roman->id, 'ws:p' . $this->vera->id], $this->service->audience($chat->place()));
        // a member who is no longer active hears nothing of the chat
        $this->members->setRole($this->vera->id, \OpenCCK\Domain\Entity\Role::reader(), \OpenCCK\Domain\Entity\MemberStatus::Rejected);
        self::assertSame(['ws:p' . $this->roman->id], $this->service->audience($chat->place()));
        $this->members->setRole($this->vera->id, \OpenCCK\Domain\Entity\Role::user(), \OpenCCK\Domain\Entity\MemberStatus::Active);

        // the refusal is logged with the member and the chat, never the title
        $notice = array_values(array_filter($this->log->records, static fn(array $r): bool => $r['level'] === LogLevel::NOTICE));
        self::assertCount(1, $notice);
        self::assertSame($this->oleg->id, $notice[0]['context']['member']);
        self::assertSame($chat->place(), $notice[0]['context']['chat']);
        self::assertStringNotContainsString('Team', json_encode($notice, JSON_THROW_ON_ERROR));
    }

    public function testInviteOnlyByCreatorProjectOwnerOrAgentOwner(): void {
        $this->projects->share($this->project->id, $this->vera->id, 'write', $this->roman->id);
        $this->projects->share($this->project->id, $this->oleg->id, 'read', $this->roman->id);
        $chat = $this->service->create($this->vera, AppChat::SHARED, $this->project->id, 'Team');
        $dana = $this->person('80', 'Dana');
        $this->projects->share($this->project->id, $dana->id, 'read', $this->roman->id);

        // a reader of the project who is not the creator does not invite
        self::assertSame('forbidden', $this->refusal(fn() => $this->service->invite($this->oleg, $chat->id, $dana->id)));
        // the creator, the project owner and the agent owner invite those with access
        $this->service->invite($this->vera, $chat->id, $this->oleg->id);
        $this->service->invite($this->roman, $chat->id, $dana->id);
        self::assertSame([$this->vera->id, $this->oleg->id, $dana->id], $this->chats->members($chat->id));
        // a member who joined by invitation is not the creator: they do not invite
        $eve = $this->person('81', 'Eve');
        $this->projects->share($this->project->id, $eve->id, 'read', $this->roman->id);
        self::assertSame('forbidden', $this->refusal(fn() => $this->service->invite($this->oleg, $chat->id, $eve->id)));
        $this->service->invite($this->agentOwner, $chat->id, $eve->id);
        self::assertContains($eve->id, $this->chats->members($chat->id));
        // an unknown or inactive member is not found
        self::assertSame('not_found', $this->refusal(fn() => $this->service->invite($this->vera, $chat->id, 999)));
        $pending = $this->members->createVisitor('telegram', '90', 'Pending');
        $this->projects->share($this->project->id, $pending->id, 'read', $this->roman->id);
        self::assertSame('not_found', $this->refusal(fn() => $this->service->invite($this->vera, $chat->id, $pending->id)));
        // a private chat takes nobody
        $private = $this->service->create($this->vera, AppChat::PRIVATE, $this->project->id, 'Mine');
        self::assertSame('forbidden', $this->refusal(fn() => $this->service->invite($this->vera, $private->id, $this->oleg->id)));
    }

    public function testCreatorCannotInviteSomeoneWithoutProjectAccess(): void {
        $this->projects->share($this->project->id, $this->vera->id, 'write', $this->roman->id);
        $chat = $this->service->create($this->vera, AppChat::SHARED, $this->project->id, 'Team');
        $dana = $this->person('80', 'Dana');

        self::assertSame('forbidden', $this->refusal(fn() => $this->service->invite($this->vera, $chat->id, $this->oleg->id)));
        self::assertNotContains($this->oleg->id, $this->chats->members($chat->id));

        $this->service->invite($this->roman, $chat->id, $this->oleg->id);
        $this->service->invite($this->agentOwner, $chat->id, $dana->id);
        self::assertSame([$this->vera->id, $this->oleg->id, $dana->id], $this->chats->members($chat->id));
    }

    public function testInvitedOutsiderSeesOnlyThisChatOfTheProject(): void {
        $team = $this->service->create($this->roman, AppChat::SHARED, $this->project->id, 'Team');
        $other = $this->service->create($this->roman, AppChat::SHARED, $this->project->id, 'Other');
        $this->service->create($this->roman, AppChat::PRIVATE, $this->project->id, 'Mine');
        $this->service->invite($this->roman, $team->id, $this->oleg->id);

        self::assertSame([$team->place()], array_column($this->service->visible($this->oleg), 'id'));
        self::assertTrue($this->service->canRead($this->oleg, $team->place()));
        self::assertTrue($this->service->canWrite($this->oleg, $team->place()));
        self::assertFalse($this->service->canRead($this->oleg, $other->place()));
        self::assertSame('not_found', $this->refusal(fn() => $this->service->join($this->oleg, $other->id)));
        // the invitation does not open the project
        self::assertNull($this->projects->memberLevel($this->project->id, $this->oleg->id));
    }

    public function testLeftMemberLosesReadAndAudience(): void {
        $team = $this->service->create($this->roman, AppChat::SHARED, $this->project->id, 'Team');
        $this->service->invite($this->roman, $team->id, $this->oleg->id);
        self::assertContains('ws:p' . $this->oleg->id, $this->service->audience($team->place()) ?? []);

        $this->service->leave($this->oleg, $team->id);

        self::assertFalse($this->service->canRead($this->oleg, $team->place()));
        self::assertFalse($this->service->canWrite($this->oleg, $team->place()));
        self::assertSame(['ws:p' . $this->roman->id], $this->service->audience($team->place()));
        self::assertSame([], $this->service->visible($this->oleg));
        // the chat is gone for them: leaving again looks like a missing chat
        self::assertSame('not_found', $this->refusal(fn() => $this->service->leave($this->oleg, $team->id)));
    }

    public function testLostProjectAccessLosesReadButNotOwnMembership(): void {
        $this->projects->share($this->project->id, $this->vera->id, 'write', $this->roman->id);
        $this->projects->share($this->project->id, $this->oleg->id, 'read', $this->roman->id);
        $team = $this->service->create($this->roman, AppChat::SHARED, $this->project->id, 'Team');
        $this->service->join($this->vera, $team->id);

        $this->projects->unshare($this->project->id, $this->vera->id);
        $this->projects->unshare($this->project->id, $this->oleg->id);

        self::assertFalse($this->service->canRead($this->oleg, $team->place()));
        self::assertTrue($this->service->canRead($this->vera, $team->place()));
        self::assertTrue($this->service->canWrite($this->vera, $team->place()));
        self::assertSame([$team->place()], array_column($this->service->visible($this->vera), 'id'));
    }

    public function testLimitsOfMemberAndProject(): void {
        // the member has 500 chats already
        for ($i = 0; $i < AppChat::MAX_OF_MEMBER; $i++) {
            $this->chats->create(AppChat::PRIVATE, null, $this->vera->id, 'c' . $i);
        }
        self::assertSame('limit', $this->refusal(fn() => $this->service->create($this->vera, AppChat::PRIVATE, null, 'One more')));

        // the project has 200 chats already, made by others
        $this->chats->chats = [];
        for ($i = 0; $i < AppChat::MAX_OF_PROJECT; $i++) {
            $this->chats->create(AppChat::PRIVATE, $this->project->id, $this->oleg->id, 'c' . $i);
        }
        self::assertSame('limit', $this->refusal(fn() => $this->service->create($this->roman, AppChat::SHARED, $this->project->id, 'One more')));
        self::assertSame('limit', $this->refusal(fn() => $this->service->create($this->roman, AppChat::PRIVATE, $this->project->id, 'One more')));
        self::assertSame('Outside', $this->service->create($this->roman, AppChat::PRIVATE, null, 'Outside')->title);

        // a shared chat takes 100 members
        $this->chats->chats = [];
        $team = $this->service->create($this->roman, AppChat::SHARED, $this->project->id, 'Team');
        for ($i = 1; $i < AppChat::MAX_MEMBERS; $i++) {
            $this->chats->join($team->id, 10_000 + $i);
        }
        self::assertSame('limit', $this->refusal(fn() => $this->service->invite($this->roman, $team->id, $this->oleg->id)));
    }

    public function testTitleIsOneCleanLine(): void {
        $chat = $this->service->create($this->vera, AppChat::PRIVATE, null, "  a\nb\u{0007}c\r\n\u{200B}\u{00A0} ");
        self::assertSame('a b c', $chat->title);
        self::assertSame("x y", $this->service->create($this->vera, AppChat::PRIVATE, null, "x \t\u{00A0}  y")->title);

        self::assertSame('title', $this->refusal(fn() => $this->service->create($this->vera, AppChat::PRIVATE, null, str_repeat('я', 121))));
        self::assertSame('title', $this->refusal(fn() => $this->service->create($this->vera, AppChat::PRIVATE, null, " \u{00A0}\n\t ")));
        self::assertSame('title', $this->refusal(fn() => $this->service->create($this->vera, AppChat::PRIVATE, null, "\xff\xfe")));
        self::assertSame(str_repeat('я', 120), $this->service->create($this->vera, AppChat::PRIVATE, null, str_repeat('я', 120))->title);

        $this->service->rename($this->vera, $chat->id, "new\u{0000}name");
        self::assertSame('new name', $this->chats->find($chat->id)?->title);
        self::assertSame('title', $this->refusal(fn() => $this->service->rename($this->vera, $chat->id, "\n")));
    }

    public function testForeignChatLooksLikeMissing(): void {
        $private = $this->service->create($this->vera, AppChat::PRIVATE, null, 'Notes');
        $team = $this->service->create($this->roman, AppChat::SHARED, $this->project->id, 'Team');

        foreach ([$private->id, $team->id, 999] as $id) {
            self::assertSame('not_found', $this->refusal(fn() => $this->service->rename($this->oleg, $id, 'x')));
            self::assertSame('not_found', $this->refusal(fn() => $this->service->archive($this->oleg, $id, true)));
            self::assertSame('not_found', $this->refusal(fn() => $this->service->delete($this->oleg, $id)));
            self::assertSame('not_found', $this->refusal(fn() => $this->service->join($this->oleg, $id)));
            self::assertSame('not_found', $this->refusal(fn() => $this->service->setMentionOnly($this->oleg, $id, true)));
        }
        self::assertSame('not_found', $this->refusal(fn() => $this->service->invite($this->oleg, $private->id, $this->roman->id)));
        self::assertNull($this->service->audience('ws:c999'));
        self::assertFalse($this->service->canRead($this->oleg, 'ws:c999'));
        self::assertFalse($this->service->canRead($this->oleg, 'telegram:1'));
    }

    public function testManagersOfASharedChat(): void {
        $this->projects->share($this->project->id, $this->vera->id, 'write', $this->roman->id);
        $team = $this->service->create($this->vera, AppChat::SHARED, $this->project->id, 'Team');
        $this->projects->share($this->project->id, $this->oleg->id, 'full', $this->roman->id);
        $this->service->join($this->oleg, $team->id);

        // a member of the chat who neither created it nor owns the project or the agent does not manage it
        self::assertSame('forbidden', $this->refusal(fn() => $this->service->rename($this->oleg, $team->id, 'x')));
        self::assertSame('forbidden', $this->refusal(fn() => $this->service->delete($this->oleg, $team->id)));

        $this->service->rename($this->vera, $team->id, 'Renamed');
        $this->service->setMentionOnly($this->roman, $team->id, true);
        $this->service->archive($this->agentOwner, $team->id, true);
        $item = $this->service->visible($this->vera)[0];
        self::assertSame(['Renamed', true, true], [$item['title'], $item['mentionOnly'], $item['archived']]);

        $this->service->delete($this->roman, $team->id);
        self::assertNull($this->chats->find($team->id));
        self::assertNull($this->projects->active('ws', $team->place()));
    }

    /** spec: brief/client-app.md#чаты-клиентского-приложения — a private chat has no switch «only on mention» */
    public function testMentionOnlyIsASwitchOfASharedChat(): void {
        $mine = $this->service->create($this->vera, AppChat::PRIVATE, null, 'Mine');
        self::assertSame('forbidden', $this->refusal(fn() => $this->service->setMentionOnly($this->vera, $mine->id, true)));
        self::assertFalse($this->service->visible($this->vera)[0]['mentionOnly']);
    }

    /** spec: brief/client-app.md#участники-общего-чата */
    public function testThePeopleOfAChat(): void {
        $this->projects->share($this->project->id, $this->vera->id, 'write', $this->roman->id);
        $this->projects->share($this->project->id, $this->oleg->id, 'read', $this->roman->id);
        $team = $this->service->create($this->vera, AppChat::SHARED, $this->project->id, 'Team');
        $this->service->invite($this->roman, $team->id, $this->agentOwner->id);
        $mine = $this->service->create($this->vera, AppChat::PRIVATE, null, 'Mine');

        // a reader of the project sees who is in the chat; the creator is marked
        self::assertSame([
            ['id' => $this->vera->id, 'name' => 'Vera', 'creator' => true],
            ['id' => $this->agentOwner->id, 'name' => 'Owner', 'creator' => false],
        ], $this->service->people($this->oleg, $team->place()));
        self::assertSame([['id' => $this->vera->id, 'name' => 'Vera', 'creator' => true]], $this->service->people($this->vera, $mine->place()));
        self::assertSame([['id' => $this->vera->id, 'name' => 'Vera', 'creator' => false]], $this->service->people($this->vera, 'ws:p' . $this->vera->id));
        // whoever does not read the chat learns nothing
        self::assertNull($this->service->people($this->oleg, $mine->place()));
        self::assertNull($this->service->people($this->oleg, 'ws:p' . $this->vera->id));
        self::assertNull($this->service->people($this->oleg, 'ws:c999'));
    }

    /** spec: brief/client-app.md#участники-общего-чата — the people of a place are those of its project, at most 200 */
    public function testThePeopleOfAPlaceAreBounded(): void {
        $this->projects->activate('telegram', '-100500', $this->project->id, '7');
        for ($i = 0; $i < AppChats::PEOPLE_MAX + 5; $i++) {
            $this->projects->share($this->project->id, $this->person((string) (1000 + $i), 'P' . $i)->id, 'read', $this->roman->id);
        }

        $people = $this->service->people($this->roman, 'telegram:-100500#7');

        self::assertIsArray($people);
        self::assertCount(AppChats::PEOPLE_MAX, $people);
        self::assertSame(['id' => $this->roman->id, 'name' => 'Roman', 'creator' => false], $people[0], 'the owner of the project first');
    }

    public function testInviteDoesNotTellWhichMembersExist(): void {
        $this->projects->share($this->project->id, $this->oleg->id, 'read', $this->roman->id);
        $team = $this->service->create($this->roman, AppChat::SHARED, $this->project->id, 'Team');

        // a reader without the right to invite learns nothing about the id
        self::assertSame('forbidden', $this->refusal(fn() => $this->service->invite($this->oleg, $team->id, 999)));
        self::assertSame('forbidden', $this->refusal(fn() => $this->service->invite($this->oleg, $team->id, $this->vera->id)));
        // whoever may invite learns that the member is missing
        self::assertSame('not_found', $this->refusal(fn() => $this->service->invite($this->roman, $team->id, 999)));
    }

    public function testPrivateChatOfAProjectIsReadOnlyWithoutAccess(): void {
        $this->projects->share($this->project->id, $this->vera->id, 'read', $this->roman->id);
        $mine = $this->service->create($this->vera, AppChat::PRIVATE, $this->project->id, 'Mine');
        self::assertTrue($this->service->canWrite($this->vera, $mine->place()));

        $this->projects->unshare($this->project->id, $this->vera->id);

        self::assertTrue($this->service->canRead($this->vera, $mine->place()));
        self::assertFalse($this->service->canWrite($this->vera, $mine->place()));
        self::assertSame([[$mine->place(), false]], array_map(static fn(array $c): array => [$c['id'], $c['canWrite']], $this->service->visible($this->vera)));
    }

    public function testCreatorManagesOnlyWhileAMemberWithAccess(): void {
        $this->projects->share($this->project->id, $this->vera->id, 'write', $this->roman->id);
        $left = $this->service->create($this->vera, AppChat::SHARED, $this->project->id, 'Left');
        $lost = $this->service->create($this->vera, AppChat::SHARED, $this->project->id, 'Lost');
        $mine = $this->service->create($this->vera, AppChat::PRIVATE, $this->project->id, 'Mine');

        // the creator left: they still see the chat through the project, but do not manage it
        $this->service->leave($this->vera, $left->id);
        self::assertSame('forbidden', $this->refusal(fn() => $this->service->rename($this->vera, $left->id, 'x')));

        // the creator lost the project: the shared chat they are a member of and their private chat of the project
        $this->projects->unshare($this->project->id, $this->vera->id);
        self::assertSame('forbidden', $this->refusal(fn() => $this->service->archive($this->vera, $lost->id, true)));
        self::assertSame('forbidden', $this->refusal(fn() => $this->service->setMentionOnly($this->vera, $lost->id, true)));
        self::assertSame('forbidden', $this->refusal(fn() => $this->service->delete($this->vera, $mine->id)));

        // the project owner and the agent owner always may
        $this->service->rename($this->roman, $left->id, 'Renamed');
        $this->service->delete($this->agentOwner, $lost->id);
        self::assertSame('Renamed', $this->chats->find($left->id)?->title);
        self::assertNull($this->chats->find($lost->id));
    }

    public function testTitleDropsFormatCharacters(): void {
        $chat = $this->service->create($this->vera, AppChat::PRIVATE, null, "so\u{00AD}ft\u{E0041}\u{180E}\u{061C} tag\u{E007F}");
        self::assertSame('soft tag', $chat->title);
        self::assertSame('title', $this->refusal(fn() => $this->service->create($this->vera, AppChat::PRIVATE, null, "\u{00AD}\u{E0001}\u{200B}")));
    }

    public function testInactiveMemberHasNoRights(): void {
        $team = $this->service->create($this->roman, AppChat::SHARED, $this->project->id, 'Team');
        $mine = $this->service->create($this->roman, AppChat::PRIVATE, null, 'Mine');
        $blocked = $this->members->setRole($this->roman->id, Role::user(), MemberStatus::Rejected);
        self::assertNotNull($blocked);

        self::assertFalse($this->service->canRead($blocked, $team->place()));
        self::assertFalse($this->service->canWrite($blocked, $mine->place()));
        self::assertFalse($this->service->canRead($blocked, 'ws:p' . $blocked->id));
        self::assertSame([], $this->service->visible($blocked));
        self::assertSame('not_found', $this->refusal(fn() => $this->service->create($blocked, AppChat::PRIVATE, null, 'x')));
        self::assertSame('not_found', $this->refusal(fn() => $this->service->rename($blocked, $mine->id, 'x')));
        self::assertSame('not_found', $this->refusal(fn() => $this->service->delete($blocked, $team->id)));
        self::assertSame('not_found', $this->refusal(fn() => $this->service->invite($blocked, $team->id, $this->vera->id)));
        self::assertSame('not_found', $this->refusal(fn() => $this->service->leave($blocked, $team->id)));
    }

    public function testArchivedChatIsReadOnly(): void {
        $this->projects->share($this->project->id, $this->vera->id, 'write', $this->roman->id);
        $team = $this->service->create($this->roman, AppChat::SHARED, $this->project->id, 'Team');
        $mine = $this->service->create($this->roman, AppChat::PRIVATE, null, 'Mine');
        $this->service->archive($this->roman, $team->id, true);
        $this->service->archive($this->roman, $mine->id, true);

        self::assertTrue($this->service->canRead($this->roman, $team->place()));
        self::assertFalse($this->service->canWrite($this->roman, $team->place()));
        self::assertFalse($this->service->canWrite($this->roman, $mine->place()));
        self::assertSame('forbidden', $this->refusal(fn() => $this->service->join($this->vera, $team->id)));

        $this->service->archive($this->roman, $team->id, false);
        self::assertTrue($this->service->canWrite($this->roman, $team->place()));
        $this->service->join($this->vera, $team->id);
        self::assertTrue($this->service->canWrite($this->vera, $team->place()));
    }

    public function testProjectOwnerDoesNotSeeAnotherMembersPrivateChat(): void {
        $this->projects->share($this->project->id, $this->vera->id, 'read', $this->roman->id);
        $mine = $this->service->create($this->vera, AppChat::PRIVATE, $this->project->id, 'Mine');

        self::assertFalse($this->service->canRead($this->roman, $mine->place()));
        self::assertSame('not_found', $this->refusal(fn() => $this->service->rename($this->roman, $mine->id, 'x')));
        self::assertSame('not_found', $this->refusal(fn() => $this->service->delete($this->roman, $mine->id)));
        self::assertSame([], $this->service->visible($this->roman));
    }

    public function testMalformedIdsLookMissing(): void {
        $this->service->create($this->roman, AppChat::SHARED, $this->project->id, 'Team');
        foreach (['ws:c0', 'ws:c01', 'ws:p0', 'ws:p01', 'ws:c1:5', 'ws:c-1'] as $id) {
            self::assertFalse($this->service->canRead($this->roman, $id), $id);
            self::assertFalse($this->service->canWrite($this->roman, $id), $id);
            self::assertNull($this->service->audience($id), $id);
        }
        self::assertSame('not_found', $this->refusal(fn() => $this->service->rename($this->roman, 0, 'x')));
        self::assertSame('not_found', $this->refusal(fn() => $this->service->join($this->roman, -1)));
    }

    public function testJoiningTwiceChangesNothing(): void {
        $this->projects->share($this->project->id, $this->vera->id, 'write', $this->roman->id);
        $team = $this->service->create($this->roman, AppChat::SHARED, $this->project->id, 'Team');
        $this->service->join($this->vera, $team->id);
        $this->service->join($this->vera, $team->id);
        $this->service->join($this->roman, $team->id);
        self::assertSame([$this->roman->id, $this->vera->id], $this->chats->members($team->id));
    }
}
