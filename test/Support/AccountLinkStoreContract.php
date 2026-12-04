<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Domain\Repository\AccountLinkRepository;

/**
 * Behaviour of the store of link codes, run on the in-memory fake locally and on PostgreSQL on the server.
 *
 * spec: brief/participants.md#связь-учётных-записей
 */
abstract class AccountLinkStoreContract extends AsyncTestCase {
    protected AccountLinkRepository $links;
    /** two participants that exist in the store under test */
    protected int $first;
    protected int $second;
    /** a value unique to the run: hashes and accounts of earlier runs do not interfere */
    protected string $salt;

    public function testATakenCodeIsGone(): void {
        $this->links->issue($this->first, 'h1' . $this->salt, 600);

        self::assertSame($this->first, $this->links->take('h1' . $this->salt));
        self::assertNull($this->links->take('h1' . $this->salt));
    }

    public function testAnExpiredCodeIsNotTaken(): void {
        $this->links->issue($this->first, 'h2' . $this->salt, 0);

        self::assertNull($this->links->take('h2' . $this->salt));
    }

    public function testANewCodeReplacesTheOld(): void {
        $this->links->issue($this->first, 'h3' . $this->salt, 600);
        $this->links->issue($this->first, 'h4' . $this->salt, 600);
        $this->links->issue($this->second, 'h5' . $this->salt, 600);

        self::assertNull($this->links->take('h3' . $this->salt));
        self::assertSame($this->first, $this->links->take('h4' . $this->salt));
        self::assertSame($this->second, $this->links->take('h5' . $this->salt));
    }

    public function testAttemptsAreCountedSince(): void {
        $who = 'u' . $this->salt;
        $this->links->attempt('telegram', $who);
        $this->links->attempt('telegram', $who);
        $this->links->attempt('ws', $who);

        self::assertSame(2, $this->links->attempts('telegram', $who, time() - 3600));
        self::assertSame(0, $this->links->attempts('telegram', $who, time() + 60));
        self::assertSame(0, $this->links->attempts('telegram', 'other' . $this->salt, time() - 3600));
    }

    public function testAPendingLinkIsReadUntilDropped(): void {
        $id = $this->links->pend($this->first, 'ws', 'p' . $this->salt, 'Анна');

        self::assertSame(['principal' => $this->first, 'channel' => 'ws', 'external' => 'p' . $this->salt, 'name' => 'Анна'], $this->links->pending($id));
        $this->links->dropPending($id);
        self::assertNull($this->links->pending($id));
    }

    public function testTheJournalTakesALine(): void {
        $this->links->log($this->first, 'merge', 'ws', 'p' . $this->salt, $this->second, ['renamed' => ['a (2)']]);
        $this->expectNotToPerformAssertions();
    }
}
