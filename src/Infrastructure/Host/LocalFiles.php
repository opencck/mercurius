<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Host;

use Amp\File\Driver\ParallelFilesystemDriver;
use Amp\Parallel\Worker\ContextWorkerPool;
use Revolt\EventLoop;

use function Amp\File\filesystem;

/**
 * The files of the process (amphp/file without eio or uv): every open file holds a worker of a pool, and the worker
 * goes back to the pool only when the object of the file is gone, not when it is closed. An object of a file caught in
 * a cycle of references (a request and its answer) lives until PHP collects cycles; with the default eight workers a
 * few such files exhausted the pool, and the next open waited for ever — an edit of a video hung with no request sent.
 *
 * spec: brief/architecture.md#как-сделано-каркас — a wide pool, created as needed, and cycles collected on a timer
 */
final class LocalFiles {
    public const WORKERS = 32;
    public const COLLECT_EVERY = 30.0;

    /** @return string the timer of the collection of cycles */
    public static function install(int $workers = self::WORKERS, float $collectEvery = self::COLLECT_EVERY): string {
        filesystem(new ParallelFilesystemDriver(new ContextWorkerPool(max(1, $workers))));
        $timer = EventLoop::repeat($collectEvery, static function (): void {
            gc_collect_cycles();
        });
        EventLoop::unreference($timer);
        return $timer;
    }
}
