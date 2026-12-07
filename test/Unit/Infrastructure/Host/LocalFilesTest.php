<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Host;

use Amp\File\Driver\ParallelFilesystemDriver;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Infrastructure\Host\LocalFiles;
use Revolt\EventLoop;

/**
 * spec: brief/architecture.md#как-сделано-каркас — the files of the process: a wide pool of workers, and the garbage
 * of cycles collected so that a closed file gives its worker back
 */
final class LocalFilesTest extends AsyncTestCase {
    public function testThePoolOfFileWorkersIsWideAndCyclesAreCollected(): void {
        $timer = LocalFiles::install(32, 30.0);

        $driver = (new \ReflectionProperty(\Amp\File\Filesystem::class, 'driver'))->getValue(\Amp\File\filesystem());
        self::assertInstanceOf(ParallelFilesystemDriver::class, $driver);
        self::assertSame(32, (new \ReflectionProperty(ParallelFilesystemDriver::class, 'workerLimit'))->getValue($driver));
        self::assertTrue(EventLoop::isEnabled($timer));
        self::assertFalse(EventLoop::isReferenced($timer), 'the collection does not keep the process alive');
        EventLoop::cancel($timer);
    }
}
