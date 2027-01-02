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
            if ($this->pinned && $messenger !== 'job') {
                $this->starts[$this->open[$key]] = 0;
            }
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
        $c = $this->compactions[$conversationId] ?? new Compaction(null, 0, 0, null);
        return new Compaction($c->summary, $c->uptoId, $c->failures, $c->cooldownUntil, $c->message, $this->starts[$conversationId] ?? null);
    }

    public ?InMemoryTranscriptRepository $transcript = null;
    public bool $pinned = false;
    /** @var array<int, int> conversation => the message its history begins after */
    public array $starts = [];

    public function pinHistoryStarts(int $window): int {
        $pinned = 0;
        foreach (array_keys($this->meta) as $id) {
            if (!isset($this->starts[$id]) && $this->meta[$id]->messenger !== 'job') {
                $last = $this->transcript?->historyEntries($id, PHP_INT_MAX, $window + 1, $this->compaction($id)->uptoId) ?? [];
                $this->starts[$id] = count($last) > $window ? $last[0]->id : 0;
                $pinned++;
            }
        }
        return $pinned;
    }

    public function saveSummary(int $conversationId, string $summary, int $uptoId, ?string $message = null): void {
        $this->compactions[$conversationId] = new Compaction($summary, max($uptoId, $this->compaction($conversationId)->uptoId), 0, null, $message);
    }

    public function keepSummaryMessage(int $conversationId, int $uptoId, string $message): bool {
        $c = $this->compaction($conversationId);
        if ($c->summary === null || $c->message !== null || $c->uptoId !== $uptoId) {
            return false;
        }
        $this->compactions[$conversationId] = new Compaction($c->summary, $c->uptoId, $c->failures, $c->cooldownUntil, $message);
        return true;
    }

    public function redactSummaries(string $text, string $replacement): int {
        $changed = 0;
        foreach ($this->compactions as $id => $c) {
            if ($text === '' || !str_contains(($c->summary ?? '') . "\0" . ($c->message ?? ''), $text)) {
                continue;
            }
            $clean = static fn(?string $s): ?string => $s === null ? null : str_replace($text, $replacement, $s);
            $this->compactions[$id] = new Compaction($clean($c->summary), $c->uptoId, $c->failures, $c->cooldownUntil, $clean($c->message));
            $changed++;
        }
        return $changed;
    }

    /** @var array<int, bool> */
    private array $todoTold = [];

    public function todoTold(int $conversationId): bool {
        return $this->todoTold[$conversationId] ?? false;
    }

    public function setTodoTold(int $conversationId, bool $told): void {
        $this->todoTold[$conversationId] = $told;
    }

    /** @var array<int, int> */
    public array $talkSeen = [];

    public function talkSeen(int $conversationId): int {
        return $this->talkSeen[$conversationId] ?? 0;
    }

    public function setTalkSeen(int $conversationId, int $lineId): void {
        $this->talkSeen[$conversationId] = max($this->talkSeen[$conversationId] ?? 0, $lineId);
    }

    public function compactionFailed(int $conversationId, DateTimeImmutable $cooldownUntil): int {
        $c = $this->compaction($conversationId);
        $this->compactions[$conversationId] = new Compaction($c->summary, $c->uptoId, $c->failures + 1, $cooldownUntil, $c->message);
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
