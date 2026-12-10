<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use OpenCCK\App\Api\LoginLimits;
use PHPUnit\Framework\TestCase;

/**
 * The window of sign-in requests: a sender over its limit is refused until the window moves; IPv6 addresses count by
 * their /64, since one host holds a whole /64 and could change its address on every request.
 *
 * spec: brief/client-app.md#вход-в-клиентское-приложение
 */
final class LoginLimitsTest extends TestCase {
    public function testASenderOverItsLimitWaitsForTheWindow(): void {
        $limits = new LoginLimits();
        self::assertTrue($limits->allowed('a', 2, 100));
        self::assertTrue($limits->allowed('a', 2, 101));
        self::assertFalse($limits->allowed('a', 2, 102));
        self::assertTrue($limits->allowed('b', 2, 102));
        self::assertTrue($limits->allowed('a', 2, 161));
    }

    public function testIpv6AddressesCountByTheirSlash64(): void {
        self::assertSame(LoginLimits::network('2001:db8:1:2::1'), LoginLimits::network('2001:db8:1:2:ffff::9'));
        self::assertNotSame(LoginLimits::network('2001:db8:1:2::1'), LoginLimits::network('2001:db8:1:3::1'));
        self::assertSame('203.0.113.7', LoginLimits::network('203.0.113.7'));
        self::assertSame('not an address', LoginLimits::network('not an address'));
    }
}
