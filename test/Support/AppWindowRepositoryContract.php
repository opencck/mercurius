<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Domain\Repository\AppWindowRepository;

/** Behaviour every store of windows must have: the in-memory fake locally, PostgreSQL on the server. */
abstract class AppWindowRepositoryContract extends AsyncTestCase {
    protected AppWindowRepository $windows;
    protected int $member = 1;
    protected int $other = 2;

    public function testWindowsKeepTheirOrderAndTheLastWins(): void {
        $this->windows->put($this->member, 'w2', '{"b":1}', 2);
        $this->windows->put($this->member, 'main', '{"a":1}', 0);
        $this->windows->put($this->member, 'w2', '{"b":2}', 2);
        $this->windows->put($this->other, 'main', '{"o":1}', 0);

        self::assertSame([['id' => 'main', 'data' => '{"a":1}'], ['id' => 'w2', 'data' => '{"b":2}']], $this->windows->list($this->member));
        self::assertTrue($this->windows->remove($this->member, 'w2'));
        self::assertFalse($this->windows->remove($this->member, 'w2'));
        self::assertSame(['main'], array_column($this->windows->list($this->member), 'id'));
        self::assertSame(['main'], array_column($this->windows->list($this->other), 'id'));
    }
}
