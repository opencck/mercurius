<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Peer\PlaceStream;
use OpenCCK\Domain\Repository\PlaceStreamRepository;

final class InMemoryPlaceStreamRepository implements PlaceStreamRepository {
    /** @var array<int, PlaceStream> */
    public array $streams = [];

    public function grant(int $memberId, string $messenger, string $chatId, string $threadId, string $title, ?int $by, bool $write = true): PlaceStream {
        foreach ($this->streams as $stream) {
            if ($stream->memberId === $memberId && $stream->messenger === $messenger && $stream->chatId === $chatId && $stream->threadId === $threadId) {
                return $this->streams[$stream->id] = new PlaceStream($stream->id, $memberId, $messenger, $chatId, $threadId, $title, $stream->subscribed, $write);
            }
        }
        $id = $this->streams === [] ? 1 : max(array_keys($this->streams)) + 1;
        return $this->streams[$id] = new PlaceStream($id, $memberId, $messenger, $chatId, $threadId, $title, false, $write);
    }

    public function setWrite(int $id, bool $write): ?PlaceStream {
        $s = $this->streams[$id] ?? null;
        return $s === null ? null : $this->streams[$id] = new PlaceStream($s->id, $s->memberId, $s->messenger, $s->chatId, $s->threadId, $s->title, $s->subscribed, $write);
    }

    public function revoke(int $id): ?PlaceStream {
        $stream = $this->streams[$id] ?? null;
        unset($this->streams[$id]);
        return $stream;
    }

    public function find(int $id): ?PlaceStream {
        return $this->streams[$id] ?? null;
    }

    public function of(?int $memberId): array {
        return array_values(array_filter($this->streams, static fn(PlaceStream $s): bool => $memberId === null || $s->memberId === $memberId));
    }

    public function setSubscribed(int $id, bool $subscribed): void {
        $s = $this->streams[$id] ?? null;
        if ($s !== null) {
            $this->streams[$id] = new PlaceStream($s->id, $s->memberId, $s->messenger, $s->chatId, $s->threadId, $s->title, $subscribed, $s->write);
        }
    }

    public function listeners(string $messenger, string $chatId): array {
        return array_values(array_filter($this->streams, static fn(PlaceStream $s): bool => $s->subscribed && $s->messenger === $messenger && $s->chatId === $chatId));
    }
}
