<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\Future;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Infrastructure\Repository\PostgresPeerModelShareRepository;
use OpenCCK\Test\Support\TestDatabase;

use function Amp\async;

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

    /** spec: brief/network.md#отдающая-сторона — two calls at the edge of the limit do not both pass */
    public function testTwoReservesAtTheEdge(): void {
        $db = TestDatabase::connect();
        $other = TestDatabase::connect();
        $principal = self::agent($db);
        $start = 1_796_169_600;
        $a = new PostgresPeerModelShareRepository($db);
        $b = new PostgresPeerModelShareRepository($other);

        self::assertTrue($a->reserve($principal, $start, 'first', 'claude:opus', 'opus', 'chat', 'key', 600, 0.0, 1000, null));
        $both = Future\await([
            async(fn(): bool => $a->reserve($principal, $start, 'second', 'claude:opus', 'opus', 'chat', 'key', 300, 0.0, 1000, null)),
            async(fn(): bool => $b->reserve($principal, $start, 'third', 'claude:opus', 'opus', 'chat', 'key', 300, 0.0, 1000, null)),
        ]);
        self::assertSame(1, count(array_filter($both)), 'exactly one passes');
        self::assertSame(900, $a->usageOf($principal, $start)['reservedTokens']);
        self::assertFalse($a->reserve($principal, $start, 'big', 'claude:opus', 'opus', 'chat', 'key', 2000, 0.0, 1000, null), 'a call over the limit alone is refused');

        self::assertTrue($a->settle($principal, 'first', 100, 50, 0.02, 'key', 'completed', null));
        self::assertFalse($a->settle($principal, 'first', 100, 50, 0.02, 'key', 'completed', null), 'settled once');
        $used = $a->usageOf($principal, $start);
        self::assertSame([150, 300], [$used['tokens'], $used['reservedTokens']]);
        self::assertEqualsWithDelta(0.02, $used['usd'], 1e-9);
        self::assertSame(1, $a->sweep(time() + 1), 'the open call is lost');
        self::assertSame(0, $a->usageOf($principal, $start)['reservedTokens']);
        self::assertSame([['model' => 'opus', 'calls' => 2, 'tokens' => 150, 'usd' => 0.02]], $a->callUsage($principal, $start));
        $db->execute('DELETE FROM principals WHERE id = ?', [$principal]);
        $db->close();
        $other->close();
    }

    private static function agent(\Amp\Postgres\PostgresLink $db): int {
        $row = $db->execute("INSERT INTO principals (kind, role, display_name) VALUES ('agent', 'user', ?) RETURNING id", ['ledger-' . bin2hex(random_bytes(3))])->fetchRow();
        $id = $row['id'] ?? null;
        self::assertIsInt($id);
        return $id;
    }
}
