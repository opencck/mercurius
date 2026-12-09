<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Domain\Machine\DoorCredentials;
use OpenCCK\Domain\Repository\MachineNetRepository;

/**
 * Directions of machines and door credentials, run on the in-memory fake locally and on PostgreSQL on the server.
 *
 * spec: brief/connections.md#сеть-через-машину
 */
abstract class MachineNetRepositoryContract extends AsyncTestCase {
    protected MachineNetRepository $net;
    /** two machines and a member that exist in the store under test */
    protected int $machine;
    protected int $other;
    protected int $member;

    public function testADirectionIsOpenForItsContextOnly(): void {
        $this->net->allow($this->machine, 'member:1', 'db.corp', 5432, null);
        $this->net->allow($this->machine, 'member:1', 'db.corp', 5432, null);

        self::assertTrue($this->net->allowed($this->machine, 'member:1', 'db.corp', 5432));
        self::assertFalse($this->net->allowed($this->machine, 'project:1', 'db.corp', 5432));
        self::assertFalse($this->net->allowed($this->other, 'member:1', 'db.corp', 5432));
        self::assertSame([['host' => 'db.corp', 'port' => 5432]], $this->net->directions($this->machine, 'member:1'));

        self::assertTrue($this->net->deny($this->machine, 'member:1', 'db.corp', 5432));
        self::assertFalse($this->net->allowed($this->machine, 'member:1', 'db.corp', 5432));
        self::assertFalse($this->net->deny($this->machine, 'member:1', 'db.corp', 5432));
    }

    public function testKeysLiveUntilRevokedOrExpired(): void {
        $route = $this->net->addKey(hash('sha256', 'a' . random_bytes(8)), $this->member, 'member:1', $this->machine, DoorCredentials::ROUTE, null, null, 'MACHINE_DESK_ROUTE', null);
        $forward = $this->net->addKey(hash('sha256', 'b' . random_bytes(8)), $this->member, 'member:1', $this->machine, DoorCredentials::FORWARD, 'db.corp', 5432, 'desk-5432', 3600);

        $key = $this->net->key($forward);
        self::assertNotNull($key);
        self::assertSame([DoorCredentials::FORWARD, 'db.corp', 5432, 'desk-5432'], [$key->kind, $key->host, $key->port, $key->label]);
        self::assertTrue($key->live(time()));
        self::assertFalse($key->live(time() + 7200));
        self::assertSame([$route], array_map(static fn(DoorCredentials $k): int => $k->id, $this->net->keysOf($this->member, DoorCredentials::ROUTE)));
        self::assertCount(2, $this->net->keysTo($this->machine));

        $this->net->setLabel($forward, 'desk-5432#relay');
        self::assertSame('desk-5432#relay', $this->net->key($forward)?->label);

        self::assertTrue($this->net->revokeKey($route));
        self::assertFalse($this->net->revokeKey($route));
        self::assertTrue($this->net->key($route)?->revoked);
        self::assertSame([$forward], array_map(static fn(DoorCredentials $k): int => $k->id, $this->net->keysOf($this->member)));
    }
}
