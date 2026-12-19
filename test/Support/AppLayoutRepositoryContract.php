<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Domain\Repository\AppLayoutRepository;

/** Behaviour every store of layouts must have: the in-memory fake locally, PostgreSQL on the server. */
abstract class AppLayoutRepositoryContract extends AsyncTestCase {
    protected AppLayoutRepository $layouts;
    protected int $member = 1;
    protected int $other = 2;

    public function testTheLastLayoutWinsAndCountsItsVersions(): void {
        self::assertNull($this->layouts->get($this->member, 0));

        self::assertSame(1, $this->layouts->put($this->member, 0, '{"a":1}', 1));
        self::assertSame(2, $this->layouts->put($this->member, 0, '{"a":2}', 1));

        self::assertSame(['layout' => '{"a":2}', 'schema' => 1, 'version' => 2], $this->layouts->get($this->member, 0));
    }

    public function testEachMemberAndProjectHasItsOwn(): void {
        $this->layouts->put($this->member, 0, 'none', 1);
        $this->layouts->put($this->member, 7, 'seven', 2);
        $this->layouts->put($this->other, 7, 'other', 1);

        self::assertSame('none', $this->layouts->get($this->member, 0)['layout'] ?? null);
        self::assertSame(['layout' => 'seven', 'schema' => 2, 'version' => 1], $this->layouts->get($this->member, 7));
        self::assertSame('other', $this->layouts->get($this->other, 7)['layout'] ?? null);
    }

    /** spec: brief/client-app.md#окна-приложения — each window of the app has its own layout */
    public function testEachWindowHasItsOwn(): void {
        $this->layouts->put($this->member, 7, 'first', 1);
        $this->layouts->put($this->member, 7, 'second', 1, 'w2');

        self::assertSame('first', $this->layouts->get($this->member, 7)['layout'] ?? null);
        self::assertSame('second', $this->layouts->get($this->member, 7, 'w2')['layout'] ?? null);
        self::assertNull($this->layouts->get($this->member, 7, 'w3'));
    }
}
