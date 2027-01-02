<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer;

use OpenCCK\App\Api\FileShelf;
use OpenCCK\Domain\Repository\PlaceFeedRepository;

/**
 * Carries the big copies of files the base has kept onto the shelf. Copying changes nothing in the base and pushes no file
 * off the shelf: with no room it stops and says how much is left. A file is the same by its size and sum.
 *
 * spec: brief/operations.md#файлы-ленты-вне-базы
 * No counterpart in the references: hermes never kept files in its base.
 */
final readonly class FeedFileMove {
    public function __construct(
        private PlaceFeedRepository $feed,
        private FileShelf $shelf,
        private int $over = PlaceFeed::BASE_MAX,
    ) {}

    /**
     * Numbers only: what the base holds, what of it is on the shelf whole already.
     *
     * @return array{files: int, bytes: int, over: int, overBytes: int, whole: int, wholeBytes: int, used: int, total: int}
     */
    public function check(): array {
        [$whole, $wholeBytes] = [0, 0];
        foreach ($this->each() as $f) {
            if ($this->whole($f)) {
                $whole++;
                $wholeBytes += $f['size'];
            }
        }
        return $this->feed->weight($this->over) + ['whole' => $whole, 'wholeBytes' => $wholeBytes, 'used' => $this->shelf->used(), 'total' => $this->shelf->total()];
    }

    /** @return array{copied: int, bytes: int, there: int, wrong: int, full: bool} */
    public function copy(): array {
        $out = ['copied' => 0, 'bytes' => 0, 'there' => 0, 'wrong' => 0, 'full' => false];
        foreach ($this->each() as $f) {
            if ($this->whole($f)) {
                $out['there']++;
                continue;
            }
            $bytes = $this->feed->kept($f['entry'], $f['no']);
            if ($bytes === null) {
                continue;
            }
            $id = $f['entry'] . ':' . $f['no'];
            if (!$this->shelf->put(FileShelf::FEED, $id, $f['name'], $bytes, evict: false)) {
                $out['full'] = true;
                break;
            }
            $this->shelf->stamp(FileShelf::FEED, $id, $f['at']);
            if (!$this->whole($f)) {
                $this->shelf->forget(FileShelf::FEED, $id);
                $out['wrong']++;
                continue;
            }
            $out['copied']++;
            $out['bytes'] += $f['size'];
        }
        return $out;
    }

    /**
     * Takes out of the base what the shelf holds whole, compared anew file by file; the rest stays where it is.
     *
     * @return array{dropped: int, bytes: int, left: int}
     */
    public function drop(): array {
        $out = ['dropped' => 0, 'bytes' => 0, 'left' => 0];
        foreach ($this->each() as $f) {
            if ($this->whole($f) && $this->feed->release($f['entry'], $f['no'])) {
                $out['dropped']++;
                $out['bytes'] += $f['size'];
            } else {
                $out['left']++;
            }
        }
        return $out;
    }

    /** @return \Generator<int, array{entry: int, no: int, size: int, at: int, name: string}> */
    private function each(): \Generator {
        [$entry, $no] = [0, -1];
        while (($some = $this->feed->bulky($this->over, $entry, $no, 50)) !== []) {
            foreach ($some as $f) {
                [$entry, $no] = [$f['entry'], $f['no']];
                yield $f;
            }
        }
    }

    /**
     * The file on the shelf is the very copy of the base: read from the disk each time.
     *
     * @phpstan-impure
     * @param array{entry: int, no: int, size: int, at: int, name: string} $f
     */
    private function whole(array $f): bool {
        $there = $this->shelf->find(FileShelf::FEED, $f['entry'] . ':' . $f['no']);
        if ($there === null || $there['size'] !== $f['size']) {
            return false;
        }
        $bytes = $this->feed->kept($f['entry'], $f['no']);
        $sum = hash_file('sha256', $there['path']);
        return $bytes !== null && $sum !== false && hash_equals(hash('sha256', $bytes), $sum);
    }
}
