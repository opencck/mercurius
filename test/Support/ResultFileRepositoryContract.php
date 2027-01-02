<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Domain\Repository\ResultFileRepository;

/** spec: brief/agent-loop.md#файлы-результатов */
abstract class ResultFileRepositoryContract extends AsyncTestCase {
    protected ResultFileRepository $files;
    protected int $holder = 1;

    public function testAMarkOnceNotedIsNotTakenOff(): void {
        self::assertNull($this->files->find($this->holder, 'h1'));
        $this->files->save($this->holder, 'h1', 10, 'web', 'web');
        $this->files->save($this->holder, 'h1', 10, null, null);
        $this->files->save($this->holder, 'h2', 10, null, null);
        $this->files->save($this->holder, 'h2', 10, null, 'mail');

        self::assertSame(['frame' => 'web', 'outside' => 'web'], $this->files->find($this->holder, 'h1'));
        self::assertSame(['frame' => null, 'outside' => 'mail'], $this->files->find($this->holder, 'h2'));
        self::assertNull($this->files->find($this->holder + 1_000_000, 'h1'));
    }

    public function testTheOldestGoAboveTheLimits(): void {
        foreach (['a', 'b', 'c', 'd'] as $hash) {
            $this->files->save($this->holder, $hash, 10, null, null);
        }

        self::assertSame([], $this->files->evict($this->holder, 40, 4));
        self::assertSame(['a'], $this->files->evict($this->holder, 30, 4));
        self::assertSame(['b'], $this->files->evict($this->holder, 1000, 2));
        self::assertNull($this->files->find($this->holder, 'a'));
        self::assertNotNull($this->files->find($this->holder, 'd'));

        self::assertSame(0, $this->files->expire(14));
        self::assertGreaterThanOrEqual(2, $this->files->expire(0));
        self::assertNull($this->files->find($this->holder, 'd'));
    }
}
