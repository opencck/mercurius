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

    public function testEachAccountIsAnOwnerOfItsOwnUntilLinked(): void {
        $members = new InMemoryMemberRepository();
        $owner = (new OwnerAccounts(['telegram' => '42', 'slack' => 'U1', 'ws' => '']))->ensure($members, new InMemoryPrincipalMerge($members));

        self::assertNotNull($owner);
        self::assertSame(['telegram' => '42'], $members->identities($owner->id), 'the first account is the participant returned');
        $second = $members->findByIdentity('slack', 'U1');
        self::assertNotNull($second);
        self::assertNotSame($owner->id, $second->id, 'two accounts are two owners until /link joins them');
        self::assertTrue($second->isOwner());
    }

    public function testAStrangerHoldingTheAccountBecomesAnOwner(): void {
        $members = new InMemoryMemberRepository();
        $stranger = $members->createVisitor('slack', 'U1', 'Кто-то');
        $merge = new InMemoryPrincipalMerge($members);

        (new OwnerAccounts(['telegram' => '42', 'slack' => 'U1']))->ensure($members, $merge);

        self::assertSame([], $merge->merged);
        $holder = $members->findByIdentity('slack', 'U1');
        self::assertNotNull($holder);
        self::assertSame($stranger->id, $holder->id);
        self::assertTrue($holder->isOwner());
    }

    public function testAnOwnerIsWrittenToWhereTheyWroteLast(): void {
        HomeChannel::usePrefixes(['slack' => 'slack:']);
        $members = new InMemoryMemberRepository();
        $owner = $members->ensureOwner('telegram', '42', 'Owner');
        $members->moveIdentity('slack', 'U1', $owner->id);
        $directory = new OwnerDirectory($members, 'telegram', '42');
        self::assertSame(['42'], $directory->chatIds(), 'before anyone wrote — the home channel');

        $members->seen('slack', 'U1', new \DateTimeImmutable('2026-12-05 11:00 UTC'));
        self::assertSame(['slack:U1'], $directory->chatIds());
        self::assertSame('slack:U1', $directory->chatId());

        $members->seen('telegram', '42', new \DateTimeImmutable('2026-12-05 12:00 UTC'));
        self::assertSame(['42'], $directory->chatIds());
    }

    public function testTwoOwnersAreEachWrittenToInTheirOwnMessenger(): void {
        HomeChannel::usePrefixes(['slack' => 'slack:']);
        $members = new InMemoryMemberRepository();
        (new OwnerAccounts(['telegram' => '42', 'slack' => 'U1']))->ensure($members, new InMemoryPrincipalMerge($members));

        self::assertSame(['42', 'slack:U1'], (new OwnerDirectory($members, 'telegram', '42'))->chatIds());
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
