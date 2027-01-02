<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Closure;
use DateTimeImmutable;
use OpenCCK\Domain\Peer\PlaceFeedEntry;
use OpenCCK\Domain\Repository\PlaceFeedRepository;

/** spec: brief/network.md#чтение-мест-агентами */
final class InMemoryPlaceFeedRepository implements PlaceFeedRepository {
    /** @var array<int, PlaceFeedEntry> */
    public array $entries = [];
    /** @var array<string, string> "<entry>:<file>" => bytes */
    private array $files = [];
    private int $next = 1;
    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $now;

    /** @param (Closure(): DateTimeImmutable)|null $now */
    public function __construct(?Closure $now = null) {
        $this->now = $now ?? static fn(): DateTimeImmutable => new DateTimeImmutable();
    }

    public function put(PlaceFeedEntry $entry): int {
        $known = $this->of($entry->messenger, $entry->chatId, $entry->messageId);
        $id = $known !== null ? $known->id : $this->next++;
        $this->entries[$id] = $entry->withId($id);
        return $id;
    }

    public function edit(string $messenger, string $chatId, string $messageId, string $text, bool $fixed = false): ?PlaceFeedEntry {
        $known = $this->of($messenger, $chatId, $messageId);
        if ($known === null) {
            return null;
        }
        return $this->entries[$known->id] = $known->withText($text, $fixed);
    }

    public function remove(string $messenger, string $chatId, string $messageId): ?PlaceFeedEntry {
        $known = $this->of($messenger, $chatId, $messageId);
        if ($known !== null) {
            $this->drop($known->id);
        }
        return $known;
    }

    public function keep(int $entryId, int $fileNo, string $bytes): void {
        if (isset($this->entries[$entryId])) {
            $this->files[$entryId . ':' . $fileNo] = $bytes;
        }
    }

    public function kept(int $entryId, int $fileNo): ?string {
        return $this->files[$entryId . ':' . $fileNo] ?? null;
    }

    public function release(int $entryId, int $fileNo): bool {
        $entry = $this->entries[$entryId] ?? null;
        if ($entry === null) {
            return false;
        }
        if (!isset($this->files[$entryId . ':' . $fileNo])) {
            return false;
        }
        $files = [];
        foreach ($entry->files as $no => $file) {
            $files[] = $no === $fileNo ? ['kept' => false] + $file : $file;
        }
        $this->entries[$entryId] = $entry->withFiles($files);
        unset($this->files[$entryId . ':' . $fileNo]);
        return true;
    }

    public function bulky(int $over, int $afterEntry, int $afterNo, int $limit): array {
        $found = [];
        foreach ($this->files as $key => $bytes) {
            [$entry, $no] = array_map(intval(...), explode(':', $key));
            if (strlen($bytes) > $over && [$entry, $no] > [$afterEntry, $afterNo] && isset($this->entries[$entry])) {
                $found[] = ['entry' => $entry, 'no' => $no, 'size' => strlen($bytes), 'at' => $this->entries[$entry]->at->getTimestamp(), 'name' => $this->entries[$entry]->files[$no]['name'] ?? 'file'];
            }
        }
        usort($found, static fn(array $a, array $b): int => [$a['entry'], $a['no']] <=> [$b['entry'], $b['no']]);
        return array_slice($found, 0, $limit);
    }

    public function weight(int $over): array {
        $sizes = array_map(strlen(...), array_values($this->files));
        $big = array_filter($sizes, static fn(int $size): bool => $size > $over);
        return ['files' => count($sizes), 'bytes' => array_sum($sizes), 'over' => count($big), 'overBytes' => array_sum($big)];
    }

    public function find(int $id): ?PlaceFeedEntry {
        return $this->entries[$id] ?? null;
    }

    public function byMessage(string $messenger, string $chatId, string $threadId, string $messageId): ?PlaceFeedEntry {
        $found = null;
        foreach ($this->entries as $e) {
            if ($e->messenger === $messenger && $e->chatId === $chatId && ($threadId === '*' || $e->threadId === $threadId) && $e->messageId === $messageId && ($found === null || $e->id > $found->id)) {
                $found = $e;
            }
        }
        return $found;
    }

    public function page(string $messenger, string $chatId, string $threadId, ?DateTimeImmutable $since, ?DateTimeImmutable $until, ?int $beforeId, int $limit): array {
        $found = array_filter($this->entries, static fn(PlaceFeedEntry $e): bool => $e->messenger === $messenger && $e->chatId === $chatId && ($threadId === '*' || $e->threadId === $threadId)
            && ($since === null || $e->at >= $since) && ($until === null || $e->at <= $until) && ($beforeId === null || $e->id < $beforeId));
        usort($found, static fn(PlaceFeedEntry $a, PlaceFeedEntry $b): int => [$a->at, $a->id] <=> [$b->at, $b->id]);
        return array_slice($found, -max(1, $limit));
    }

    public function pageAfter(string $messenger, string $chatId, string $threadId, int $afterId, int $limit): array {
        $found = array_filter($this->entries, static fn(PlaceFeedEntry $e): bool => $e->messenger === $messenger && $e->chatId === $chatId && ($threadId === '*' || $e->threadId === $threadId) && $e->id > $afterId);
        usort($found, static fn(PlaceFeedEntry $a, PlaceFeedEntry $b): int => [$a->at, $a->id] <=> [$b->at, $b->id]);
        return array_slice($found, 0, max(1, $limit));
    }

    public function activity(array $places, int $max): array {
        $out = [];
        foreach ($places as $key => $p) {
            $last = null;
            $unread = 0;
            foreach ($this->entries as $e) {
                if ($e->messenger !== $p['messenger'] || $e->chatId !== $p['chatId'] || ($p['threadId'] !== '*' && $e->threadId !== $p['threadId'])) {
                    continue;
                }
                $last = $last === null || $e->at > $last ? $e->at : $last;
                if ($p['since'] === null || $e->at > $p['since']) {
                    $unread++;
                }
            }
            $out[$key] = ['last' => $last, 'unread' => min($max, $unread)];
        }
        return $out;
    }

    public function prune(int $days): void {
        if ($days <= 0) {
            return;
        }
        $edge = ($this->now)()->modify('-' . $days . ' days');
        foreach ($this->entries as $id => $entry) {
            if ($entry->at < $edge) {
                $this->drop($id);
            }
        }
    }

    private function of(string $messenger, string $chatId, string $messageId): ?PlaceFeedEntry {
        foreach ($this->entries as $entry) {
            if ($entry->messenger === $messenger && $entry->chatId === $chatId && $entry->messageId === $messageId) {
                return $entry;
            }
        }
        return null;
    }

    private function drop(int $id): void {
        unset($this->entries[$id]);
        foreach (array_keys($this->files) as $key) {
            if (str_starts_with($key, $id . ':')) {
                unset($this->files[$key]);
            }
        }
    }
}
