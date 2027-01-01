<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use DateTimeImmutable;
use OpenCCK\Domain\Agent\Compaction;
use OpenCCK\Domain\Agent\ConversationMeta;
use OpenCCK\Domain\Repository\ConversationRepository;

final class InMemoryConversationRepository implements ConversationRepository {
    /** @var array<string, int> open conversation per channel:chat */
    private array $open = [];
    private int $next = 1;
    /** @var array<int, ConversationMeta> */
    public array $meta = [];
    /** @var array<int, Compaction> */
    public array $compactions = [];

    public function openConversation(int $memberId, string $messenger, string $chatId, string $threadId = ''): int {
        $key = $messenger . ':' . $chatId . ':' . $threadId;
        if (!isset($this->open[$key])) {
            $this->open[$key] = $this->next++;
            $this->meta[$this->open[$key]] = new ConversationMeta($this->open[$key], $memberId, $messenger, $chatId, null, null, $threadId);
        }
        return $this->open[$key];
    }

    public function openId(string $messenger, string $chatId, string $threadId = ''): ?int {
        return $this->open[$messenger . ':' . $chatId . ':' . $threadId] ?? null;
    }

    public function close(string $messenger, string $chatId, string $threadId = ''): void {
        unset($this->open[$messenger . ':' . $chatId . ':' . $threadId]);
    }

    /** @var array<int, list<string>> */
    private array $tainted = [];

    public function taint(int $conversationId, string $source): void {
        $this->tainted[$conversationId] = array_values(array_unique([...($this->tainted[$conversationId] ?? []), $source]));
    }

    public function takeTaint(int $conversationId): array {
        $sources = $this->tainted[$conversationId] ?? [];
        unset($this->tainted[$conversationId]);
        return $sources;
    }

    /** @var array<int, bool> */
    private array $privateChats = [];

    public function setPrivateChat(int $conversationId, bool $private): void {
        $this->privateChats[$conversationId] = $private;
    }

    public function privateChat(int $conversationId): ?bool {
        return $this->privateChats[$conversationId] ?? null;
    }

    public function isOpen(int $conversationId): bool {
        return in_array($conversationId, $this->open, true);
    }

    public function meta(int $conversationId): ?ConversationMeta {
        return $this->meta[$conversationId] ?? null;
    }

    public function compaction(int $conversationId): Compaction {
        return $this->compactions[$conversationId] ?? new Compaction(null, 0, 0, null);
    }

    public function saveSummary(int $conversationId, string $summary, int $uptoId): void {
        $this->compactions[$conversationId] = new Compaction($summary, max($uptoId, $this->compaction($conversationId)->uptoId), 0, null);
    }

    public function compactionFailed(int $conversationId, DateTimeImmutable $cooldownUntil): int {
        $c = $this->compaction($conversationId);
        $this->compactions[$conversationId] = new Compaction($c->summary, $c->uptoId, $c->failures + 1, $cooldownUntil);
        return $c->failures + 1;
    }

    /** @var array<int, int|null> */
    public array $promptVersions = [];

    public function openModels(): array {
        $models = [];
        foreach ($this->open as $id) {
            $model = $this->meta[$id]->model ?? null;
            if ($model !== null) {
                $models[$id] = $model;
            }
        }
        return $models;
    }

    public function switchModel(int $conversationId, string $model): void {
        $meta = $this->meta[$conversationId] ?? null;
        if ($meta !== null && in_array($conversationId, $this->open, true)) {
            $this->meta[$conversationId] = new ConversationMeta($meta->id, $meta->memberId, $meta->messenger, $meta->chatId, $meta->systemPrompt, $model, $meta->threadId, $meta->context);
        }
    }

    public function setContext(int $conversationId, ?string $context): void {
        $meta = $this->meta[$conversationId] ?? null;
        if ($meta !== null) {
            $this->meta[$conversationId] = new ConversationMeta($meta->id, $meta->memberId, $meta->messenger, $meta->chatId, $meta->systemPrompt, $meta->model, $meta->threadId, $context);
        }
    }

    /** The context of the open conversation of a chat, as the project repository reads it. */
    public function openContext(string $messenger, string $chatId, string $threadId = ''): ?string {
        $id = $this->open[$messenger . ':' . $chatId . ':' . $threadId] ?? null;
        return $id === null ? null : ($this->meta[$id]->context ?? null);
    }

    public function setMeta(int $conversationId, string $systemPrompt, string $model, ?int $promptVersion = null): void {
        $this->promptVersions[$conversationId] ??= $promptVersion;
        $meta = $this->meta[$conversationId];
        if ($meta->systemPrompt === null) {
            $this->meta[$conversationId] = new ConversationMeta($meta->id, $meta->memberId, $meta->messenger, $meta->chatId, $systemPrompt, $model, $meta->threadId, $meta->context);
        }
    }
}
