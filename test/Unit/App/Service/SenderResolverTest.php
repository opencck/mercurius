<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use OpenCCK\App\Service\SenderResolver;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use PHPUnit\Framework\TestCase;

final class AccessServiceTest extends TestCase {
    public function testAgentOwnerIsCreatedOnFirstContact(): void {
        $access = new SenderResolver(new InMemoryMemberRepository(), 'telegram', '42');

        $user = $access->resolve('telegram', '42', 'Owner');

        self::assertNotNull($user);
        self::assertTrue($user->isAgentOwner());
        self::assertSame($user, $access->resolve('telegram', '42', 'Owner'));
    }

    public function testVisitorIsRefused(): void {
        $access = new SenderResolver(new InMemoryMemberRepository(), 'telegram', '42');

        self::assertNull($access->resolve('telegram', '43', 'Visitor'));
    }

    public function testAgentOwnerIdOnAnotherChannelIsNotAgentOwner(): void {
        $access = new SenderResolver(new InMemoryMemberRepository(), 'telegram', '42');

        self::assertNull($access->resolve('slack', '42', null));
    }
}
