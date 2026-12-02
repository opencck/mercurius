<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Infrastructure\Repository\PostgresPeerModelShareRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * @group integration
 */
final class PostgresPeerModelShareRepositoryTest extends AsyncTestCase {
    public function testGrantsAliasesAndLimits(): void {
        $db = TestDatabase::connect();
        $shares = new PostgresPeerModelShareRepository($db);
        $role = 'guests-' . bin2hex(random_bytes(3));
        $provider = 'p' . bin2hex(random_bytes(3));

        self::assertTrue($shares->grant(null, $role, $provider, null, 0));
        self::assertFalse($shares->grant(null, $role, $provider, null, 0), 'the same grant once');
        self::assertTrue($shares->grant(null, $role, $provider, 'a/b', 0), 'one model beside the provider');
        $mine = array_values(array_filter($shares->grants(), static fn(array $g): bool => $g['provider'] === $provider));
        self::assertSame([
            ['principal' => null, 'role' => $role, 'provider' => $provider, 'model' => null],
            ['principal' => null, 'role' => $role, 'provider' => $provider, 'model' => 'a/b'],
        ], $mine);
        self::assertTrue($shares->revoke(null, $role, $provider, null));
        self::assertFalse($shares->revoke(null, $role, $provider, null));
        self::assertTrue($shares->revoke(null, $role, $provider, 'a/b'));

        $shares->setAlias($provider . ':a/b', 'al-' . $provider);
        $shares->setAlias($provider . ':a/b', 'al2-' . $provider);
        self::assertSame('al2-' . $provider, $shares->aliases()[$provider . ':a/b'] ?? null);
        $shares->setAlias($provider . ':a/b', null);
        self::assertArrayNotHasKey($provider . ':a/b', $shares->aliases());

        $shares->setLimit(null, $role, 2.5, null, 'week');
        $shares->setLimit(null, $role, null, 1000, 'day');
        $mine = array_values(array_filter($shares->limits(), static fn(array $l): bool => $l['role'] === $role));
        self::assertSame([['principal' => null, 'role' => $role, 'usd' => null, 'tokens' => 1000, 'period' => 'day']], $mine);
        $shares->setLimit(null, $role, null, null, 'day');
        self::assertSame([], array_values(array_filter($shares->limits(), static fn(array $l): bool => $l['role'] === $role)));
        $db->close();
    }
}
