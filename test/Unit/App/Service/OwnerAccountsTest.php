<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use OpenCCK\App\Service\HomeChannel;
use OpenCCK\App\Service\OwnerAccounts;
use OpenCCK\App\Service\OwnerDirectory;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryPrincipalMerge;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/participants.md#связь-учётных-записей — the accounts from .env are the owner's; the owner is reached
 * through any linked account
 */
final class OwnerAccountsTest extends TestCase {
    protected function tearDown(): void {
        HomeChannel::usePrefixes([]);
    }

    public function testSecondAccountJoinsTheOwner(): void {
        $members = new InMemoryMemberRepository();
        $owner = (new OwnerAccounts(['telegram' => '42', 'slack' => 'U1', 'ws' => '']))->ensure($members, new InMemoryPrincipalMerge($members));

        self::assertNotNull($owner);
        self::assertSame(['slack' => 'U1', 'telegram' => '42'], $members->identities($owner->id));
    }

    public function testAStrangerHoldingTheAccountMergesIn(): void {
        $members = new InMemoryMemberRepository();
        $stranger = $members->createVisitor('slack', 'U1', 'Кто-то');
        $merge = new InMemoryPrincipalMerge($members);

        $owner = (new OwnerAccounts(['telegram' => '42', 'slack' => 'U1']))->ensure($members, $merge);

        self::assertNotNull($owner);
        self::assertTrue($owner->isOwner());
        self::assertSame([[$stranger->id, $owner->id]], $merge->merged);
        self::assertSame($owner->id, $members->findByIdentity('slack', 'U1')?->id);
    }

    public function testAnOwnerPressFromAnyMessenger(): void {
        $members = new InMemoryMemberRepository();
        $owner = $members->ensureOwner('telegram', '42', 'Owner');
        $members->moveIdentity('slack', 'U1', $owner->id);
        $directory = new OwnerDirectory($members, 'telegram', '42');

        self::assertTrue($directory->isOwnerAccount('U1'));
        self::assertTrue($directory->isOwnerAccount('42'));
        self::assertFalse($directory->isOwnerAccount('U2'));
        self::assertSame('Owner', $directory->nameOf('U1'));
    }

    public function testTheHomeChatFollowsTheHomeChannel(): void {
        HomeChannel::usePrefixes(['ws' => 'ws:']);
        $members = new InMemoryMemberRepository();
        $owner = $members->ensureOwner('telegram', '42', 'Owner');
        $members->moveIdentity('ws', 'p' . $owner->id, $owner->id);
        $directory = new OwnerDirectory($members, 'telegram', '42');

        $directory->useHome('ws', null);
        self::assertSame('ws:p' . $owner->id, $directory->chatId());
        self::assertSame(['ws:p' . $owner->id], $directory->chatIds());

        $members->unbindIdentity($owner->id, 'ws');
        self::assertSame('42', $directory->chatId(), 'no account at home — the configured one');
    }
}
