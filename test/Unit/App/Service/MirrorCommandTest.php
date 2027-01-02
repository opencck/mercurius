<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use DateTimeImmutable;
use Mercurius\Messenger\IncomingMessage;
use OpenCCK\App\Service\MirrorCommand;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use PHPUnit\Framework\TestCase;

use function Mercurius\I18n\t;

/** spec: brief/channels.md#зеркало-места — /mirror: the owner of the project turns the mirror of a place on and off */
final class MirrorCommandTest extends TestCase {
    private InMemoryProjectRepository $projects;
    private MirrorCommand $command;
    private Member $agentOwner;
    private Member $guest;
    private int $project;

    protected function setUp(): void {
        parent::setUp();
        Role::reset();
        // a chat of the client app is a shared place, as a group of Telegram
        $telegram = \OpenCCK\Test\Support\TelegramIds::kinds();
        \OpenCCK\App\Service\PlaceKind::use(static fn(string $chatId): \Mercurius\Messenger\ChatType => str_starts_with($chatId, 'ws:c') ? \Mercurius\Messenger\ChatType::Group : $telegram($chatId));
        $members = new InMemoryMemberRepository();
        $this->agentOwner = $this->member($members, '10', 'Анна');
        $this->guest = $this->member($members, '11', 'Борис');
        $this->projects = new InMemoryProjectRepository();
        $this->project = $this->projects->create('Мультики', '', $this->agentOwner->id)->id;
        $this->projects->activate('telegram', '-100', $this->project, '5');
        $this->projects->activate('ws', 'ws:c53', $this->project);
        $this->command = new MirrorCommand($this->projects);
    }

    protected function tearDown(): void {
        \OpenCCK\App\Service\PlaceKind::use(\OpenCCK\Test\Support\TelegramIds::kinds());
        Role::reset();
        parent::tearDown();
    }

    private function member(InMemoryMemberRepository $members, string $id, string $name): Member {
        $m = $members->createVisitor('telegram', $id, $name);
        return $members->decideVisitor($m->id, Role::user(), MemberStatus::Active) ?? $m;
    }

    private function in(string $chat, ?string $thread, bool $private = false): IncomingMessage {
        return new IncomingMessage('telegram', $chat, '10', null, 'Анна', '/mirror', '1', null, $private, new DateTimeImmutable(), '1', $thread, isForum: $thread !== null, threadIsConversation: $thread !== null);
    }

    public function testThePlaceSaidInAndAPlaceNamed(): void {
        self::assertStringStartsWith(sprintf(t('mirror.command.on'), 'telegram:-100#5', 'Мультики'), $this->command->run($this->agentOwner, $this->in('-100', '5'), ''));
        self::assertStringStartsWith(sprintf(t('mirror.command.off'), 'telegram:-100#5', 'Мультики'), $this->command->run($this->agentOwner, $this->in('-100', '5'), 'off'));
        self::assertFalse($this->projects->mirrorOf('telegram', '-100', '5'));

        self::assertStringContainsString(t('mirror.command.by_default'), $this->command->run($this->agentOwner, $this->in('-100', '5'), 'auto'));
        // from a private chat, a place named: a chat of the client app is out by default
        self::assertStringStartsWith(sprintf(t('mirror.command.off'), 'ws:ws:c53', 'Мультики'), $this->command->run($this->agentOwner, $this->in('10', null, true), 'auto ws:ws:c53'));
        $this->command->run($this->agentOwner, $this->in('10', null, true), 'on ws:ws:c53');
        self::assertTrue($this->projects->mirrorOf('ws', 'ws:c53'));
        $this->command->run($this->agentOwner, $this->in('10', null, true), 'auto ws:ws:c53');
        self::assertNull($this->projects->mirrorOf('ws', 'ws:c53'));
    }

    public function testOnlyTheOwnerOfTheProjectChangesItAndOnlyABoundPlace(): void {
        self::assertSame(t('mirror.command.not_owner'), $this->command->run($this->guest, $this->in('-100', '5'), 'off'));
        self::assertNull($this->projects->mirrorOf('telegram', '-100', '5'));
        self::assertSame(t('mirror.command.not_bound'), $this->command->run($this->agentOwner, $this->in('-200', '1'), 'on'));
        self::assertSame(t('mirror.command.usage'), $this->command->run($this->agentOwner, $this->in('-100', '5'), 'maybe'));
        self::assertSame(t('mirror.command.usage'), $this->command->run($this->agentOwner, $this->in('10', null, true), 'on'), 'a private chat is no place');
    }
}
