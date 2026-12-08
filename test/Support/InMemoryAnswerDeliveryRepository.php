<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Agent\AnswerDelivery;
use OpenCCK\Domain\Repository\AnswerDeliveryRepository;

final class InMemoryAnswerDeliveryRepository implements AnswerDeliveryRepository {
    /** @var array<int, AnswerDelivery> */
    private array $deliveries = [];

    public function open(?int $runId, string $messenger, string $chatId, ?string $threadId, ?string $replyTo, string $text, string $parseMode, ?int $createdAt = null): int {
        $id = count($this->deliveries) + 1;
        $this->deliveries[$id] = new AnswerDelivery($id, $runId, $messenger, $chatId, $threadId, $replyTo, $text, $parseMode, 0, AnswerDelivery::PENDING, 0, $createdAt ?? time());
        return $id;
    }

    public function attempting(int $id): void {
        $this->with($id, status: AnswerDelivery::ATTEMPTING);
    }

    public function progress(int $id, int $sent): void {
        $this->with($id, sent: $sent);
    }

    public function delivered(int $id): void {
        $this->with($id, status: AnswerDelivery::DELIVERED);
    }

    public function failed(int $id, string $error): void {
        $d = $this->deliveries[$id] ?? null;
        if ($d !== null) {
            $this->with($id, status: AnswerDelivery::FAILED, attempts: $d->attempts + 1);
        }
    }

    public function abandon(int $id): void {
        $this->with($id, status: AnswerDelivery::ABANDONED);
    }

    public function undelivered(): array {
        return array_values(array_filter($this->deliveries, static fn(AnswerDelivery $d): bool => in_array($d->status, [AnswerDelivery::PENDING, AnswerDelivery::ATTEMPTING, AnswerDelivery::FAILED], true)));
    }

    /** @return list<AnswerDelivery> */
    public function all(): array {
        return array_values($this->deliveries);
    }

    private function with(int $id, ?string $status = null, ?int $sent = null, ?int $attempts = null): void {
        $d = $this->deliveries[$id] ?? null;
        if ($d === null) {
            return;
        }
        $this->deliveries[$id] = new AnswerDelivery($d->id, $d->runId, $d->messenger, $d->chatId, $d->threadId, $d->replyTo, $d->text, $d->parseMode, $sent ?? $d->sent, $status ?? $d->status, $attempts ?? $d->attempts, $d->createdAt);
    }
}
