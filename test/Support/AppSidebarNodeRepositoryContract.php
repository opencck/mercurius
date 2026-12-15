<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Domain\Repository\AppSidebarNodeRepository;

/** Behaviour every store of sidebar nodes must have: the in-memory fake locally, PostgreSQL on the server. */
abstract class AppSidebarNodeRepositoryContract extends AsyncTestCase {
    protected AppSidebarNodeRepository $nodes;
    protected int $member = 1;
    protected int $other = 2;

    public function testTheLastNodesWinAndCountTheirVersions(): void {
        self::assertNull($this->nodes->get($this->member));

        self::assertSame(1, $this->nodes->put($this->member, '{"none":true}'));
        self::assertSame(2, $this->nodes->put($this->member, '{"project:3":true}'));

        self::assertSame(['nodes' => '{"project:3":true}', 'version' => 2], $this->nodes->get($this->member));
    }

    public function testEachMemberHasTheirOwn(): void {
        $this->nodes->put($this->member, 'a');
        $this->nodes->put($this->other, 'b');

        self::assertSame('a', $this->nodes->get($this->member)['nodes'] ?? null);
        self::assertSame(['nodes' => 'b', 'version' => 1], $this->nodes->get($this->other));
    }
}
