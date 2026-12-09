<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Messenger\CallbackHandler;
use Mercurius\Messenger\IncomingCallback;
use OpenCCK\App\Agent\CallbackRouter;
use OpenCCK\App\Service\AgentOwnerDirectory;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryMemberRepository;

/**
 * The owner from the configuration is only the first one: the directory reads the owners at the moment it is asked.
 *
 * spec: brief/participants.md#свои-роли
 */
final class AgentOwnerDirectoryTest extends AsyncTestCase {
    public function testAnAddedAgentOwnerLeavesTheFirstAgentOwnerReachable(): void {
        $members = new InMemoryMemberRepository();
        $first = $members->ensureAgentOwner('telegram', '100', 'Первый');
        $next = $members->createVisitor('telegram', '200', 'Второй');
        $members->decideVisitor($next->id, Role::user(), MemberStatus::Active);
        $agentOwner = new AgentOwnerDirectory($members, 'telegram', '100');
        $messenger = new FakeMessenger();
        $handler = new class implements CallbackHandler {
            /** @var list<string> */
            public array $pressed = [];

            public function handleCallback(IncomingCallback $callback): void {
                $this->pressed[] = $callback->userId;
            }
        };
        $router = new CallbackRouter($messenger, $agentOwner, ['ap' => $handler]);
        $press = static fn(string $user): IncomingCallback => new IncomingCallback('telegram', 'cb', $user, $user, null, '1', 'ap:1:a', 'u');

        self::assertSame('100', $agentOwner->chatId());
        $router->handleCallback($press('100'));

        $members->addAgentOwner($next->id);
        $agentOwner->forget();

        self::assertSame('100', $agentOwner->chatId(), 'the first owner stays the one reached first');
        self::assertSame($first->id, $agentOwner->member()?->id);
        $router->handleCallback($press('100'));
        self::assertSame(['100', '100'], $handler->pressed);
    }

    /** spec: brief/connections.md#вход-клиента-без-мессенджеров — a messenger switched off is not where the owner is reached */
    public function testAnAgentOwnerIsNotReachedInAMessengerThatIsOff(): void {
        \OpenCCK\App\Service\HomeMessenger::usePrefixes(['ws' => 'ws:']);
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '100', 'Owner');
        $members->bindMessengerAccount($agentOwner->id, 'ws', 'p' . $agentOwner->id);
        $members->seen('telegram', '100', new \DateTimeImmutable());
        $directory = new AgentOwnerDirectory($members, 'ws', 'p' . $agentOwner->id);

        $directory->useHome('ws', null, ['ws']);

        self::assertSame('ws:p' . $agentOwner->id, $directory->chatId(), 'Telegram is off: the desktop client, not the last messenger');
        self::assertSame(['ws:p' . $agentOwner->id], $directory->chatIds());
    }

    /** spec: brief/connections.md#вход-клиента-без-мессенджеров — cards follow the owner to the desktop client they wrote from last */
    public function testCardsGoToTheDesktopClientTheAgentOwnerWroteFromLast(): void {
        \OpenCCK\App\Service\HomeMessenger::usePrefixes(['ws' => 'ws:']);
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '100', 'Owner');
        $members->bindMessengerAccount($agentOwner->id, 'ws', 'p' . $agentOwner->id);
        $directory = new AgentOwnerDirectory($members, 'telegram', '100');
        $directory->useHome('telegram', '100', ['telegram', 'ws']);
        $members->seen('telegram', '100', new \DateTimeImmutable('-1 hour'));

        $members->seen('ws', 'p' . $agentOwner->id, new \DateTimeImmutable());

        self::assertSame('ws:p' . $agentOwner->id, $directory->chatId());
        self::assertTrue($directory->isAgentOwnerAccount('p' . $agentOwner->id), 'and a press from there is the owner\'s');
    }

    /** spec: brief/connections.md#вход-клиента-без-мессенджеров — a client that is closed shows no card: it goes to the messenger */
    public function testACardSkipsAClientThatIsClosedButStaysWhenThereIsNothingElse(): void {
        \OpenCCK\App\Service\HomeMessenger::usePrefixes(['ws' => 'ws:']);
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '100', 'Owner');
        $members->bindMessengerAccount($agentOwner->id, 'ws', 'p' . $agentOwner->id);
        $members->seen('telegram', '100', new \DateTimeImmutable('-1 hour'));
        $members->seen('ws', 'p' . $agentOwner->id, new \DateTimeImmutable());
        $client = new class {
            public bool $open = false;
        };
        $directory = new AgentOwnerDirectory($members, 'telegram', '100');
        $directory->useHome('telegram', '100', ['telegram', 'ws']);
        $directory->useReach(static fn(string $messenger, int $memberId): bool => $messenger !== 'ws' || $client->open);

        self::assertSame('100', $directory->chatId(), 'the client is closed: Telegram');
        $client->open = true;
        self::assertSame('ws:p' . $agentOwner->id, $directory->chatId(), 'the client is open: there');

        $only = new AgentOwnerDirectory($members, 'ws', 'p' . $agentOwner->id);
        $only->useHome('ws', null, ['ws']);
        $only->useReach(static fn(string $messenger, int $memberId): bool => false);
        self::assertSame('ws:p' . $agentOwner->id, $only->chatId(), 'no messenger at all: the card waits in the client');
    }

    public function testTwoAgentOwnersBothRecognised(): void {
        $members = new InMemoryMemberRepository();
        $first = $members->ensureAgentOwner('telegram', '100', 'Первый');
        $next = $members->createVisitor('telegram', '200', 'Второй');
        $members->decideVisitor($next->id, Role::user(), MemberStatus::Active);
        $members->addAgentOwner($next->id);
        $guest = $members->createVisitor('telegram', '300', 'Гость');
        $members->decideVisitor($guest->id, Role::user(), MemberStatus::Active);
        $agentOwner = new AgentOwnerDirectory($members, 'telegram', '100');

        self::assertSame(['100', '200'], $agentOwner->chatIds());
        self::assertSame([$first->id, $next->id], array_map(static fn(Member $m): int => $m->id, $agentOwner->agentOwners()));
        self::assertTrue($agentOwner->isAgentOwnerAccount('200'));
        self::assertTrue($agentOwner->isAgentOwnerAccount('p' . $next->id), 'the id of the WebSocket API too');
        self::assertFalse($agentOwner->isAgentOwnerAccount('300'));
    }

    public function testSecondAgentOwnerMayPress(): void {
        $members = new InMemoryMemberRepository();
        $members->ensureAgentOwner('telegram', '100', 'Первый');
        $next = $members->createVisitor('telegram', '200', 'Второй');
        $members->decideVisitor($next->id, Role::user(), MemberStatus::Active);
        $members->addAgentOwner($next->id);
        $handler = new class implements CallbackHandler {
            /** @var list<string> */
            public array $pressed = [];

            public function handleCallback(IncomingCallback $callback): void {
                $this->pressed[] = $callback->userId;
            }
        };
        $router = new CallbackRouter(new FakeMessenger(), new AgentOwnerDirectory($members, 'telegram', '100'), ['ap' => $handler]);

        $router->handleCallback(new IncomingCallback('telegram', 'cb', '200', '200', null, '1', 'ap:1:a', 'u'));
        $router->handleCallback(new IncomingCallback('telegram', 'cb', '300', '300', null, '1', 'ap:1:a', 'u'));

        self::assertSame(['200'], $handler->pressed);
    }


    public function testAnAgentOwnerGivenOrTakenByARoleIsSeenAtOnce(): void {
        $members = new InMemoryMemberRepository();
        $members->ensureAgentOwner('telegram', '100', 'Первый');
        $next = $members->createVisitor('telegram', '200', 'Второй');
        $members->decideVisitor($next->id, Role::user(), MemberStatus::Active);
        $agentOwner = new AgentOwnerDirectory($members, 'telegram', '100');
        self::assertSame(['100'], $agentOwner->chatIds());

        $members->setRole($next->id, Role::admin(), MemberStatus::Active);
        self::assertTrue($agentOwner->isAgentOwnerAccount('200'), 'a new owner presses at once');

        $members->setRole($next->id, Role::user(), MemberStatus::Active);
        self::assertFalse($agentOwner->isAgentOwnerAccount('200'), 'a former owner presses no more');
    }

}
