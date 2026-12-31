<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use DateTimeImmutable;
use OpenCCK\Domain\Messenger\AppMessage;
use OpenCCK\Domain\Repository\AppMessageRepository;

class InMemoryAppMessageRepository implements AppMessageRepository {
    /** @var array<int, AppMessage> by the number of the row */
    public array $rows = [];
    /** the sequence the steps of runs take their places from too */
    public int $next = 0;

    public function add(AppMessage $message): void {
        if ($this->find($message->chatId, $message->messageId) !== null) {
            return;
        }
        $id = ++$this->next;
        $this->rows[$id] = new AppMessage($id, $message->chatId, $message->messageId, $message->author, $message->memberId, $message->name, $message->text, $message->replyTo, $message->buttons, $message->files, $message->at, $message->editedAt, $message->quote);
    }

    public function edit(string $chatId, string $messageId, string $text, array $buttons, DateTimeImmutable $at): void {
        $id = $this->find($chatId, $messageId);
        if ($id === null) {
            return;
        }
        $m = $this->rows[$id];
        $this->rows[$id] = new AppMessage($m->id, $m->chatId, $m->messageId, $m->author, $m->memberId, $m->name, $text, $m->replyTo, $buttons, $m->files, $m->at, $at, $m->quote);
    }

    public function transcribed(string $chatId, string $messageId, string $fileId, string $text): void {
        $id = $this->find($chatId, $messageId);
        if ($id === null) {
            return;
        }
        $m = $this->rows[$id];
        $files = array_map(static fn(array $f): array => $f['file'] === $fileId ? ['transcript' => $text] + $f : $f, $m->files);
        $this->rows[$id] = new AppMessage($m->id, $m->chatId, $m->messageId, $m->author, $m->memberId, $m->name, $m->text, $m->replyTo, $m->buttons, $files, $m->at, $m->editedAt, $m->quote);
    }

    public function delete(string $chatId, string $messageId): void {
        $id = $this->find($chatId, $messageId);
        if ($id !== null) {
            unset($this->rows[$id]);
        }
    }

    public function toEnd(string $chatId, string $messageId): void {
        $at = $this->find($chatId, $messageId);
        if ($at !== null) {
            $m = $this->rows[$at];
            unset($this->rows[$at]);
            $id = ++$this->next;
            $this->rows[$id] = new AppMessage($id, $m->chatId, $m->messageId, $m->author, $m->memberId, $m->name, $m->text, $m->replyTo, $m->buttons, $m->files, $m->at, $m->editedAt, $m->quote);
        }
    }

    public function rowBefore(string $chatId, ?int $before, array $except = []): int {
        $found = 0;
        foreach ($this->rows as $id => $m) {
            if ($m->chatId === $chatId && ($before === null || $id < $before) && !in_array($m->messageId, $except, true)) {
                $found = max($found, $id);
            }
        }
        return $found;
    }

    public function forget(string $chatId): void {
        $this->rows = array_filter($this->rows, static fn(AppMessage $m): bool => $m->chatId !== $chatId);
    }

    public function pageAfter(string $chatId, int $after, int $limit): array {
        $found = [];
        foreach ($this->rows as $id => $m) {
            if ($m->chatId === $chatId && $id > $after && count($found) < $limit) {
                $found[] = $m;
            }
        }
        return $found;
    }

    public function page(string $chatId, ?int $before, int $limit): array {
        $found = [];
        foreach (array_reverse($this->rows, true) as $id => $m) {
            if ($m->chatId === $chatId && ($before === null || $id < $before)) {
                $found[] = $m;
                if (count($found) >= $limit) {
                    break;
                }
            }
        }
        return $found;
    }

    public function message(string $chatId, string $messageId): ?AppMessage {
        $id = $this->find($chatId, $messageId);
        return $id === null ? null : $this->rows[$id];
    }

    public function unread(int $memberId, array $since, int $max): array {
        $out = [];
        foreach ($since as $chat => $at) {
            $count = 0;
            foreach ($this->rows as $m) {
                if ($m->chatId === $chat && ($at === null || $m->at > $at) && !($m->author === AppMessage::PERSON && $m->memberId === $memberId)) {
                    $count++;
                }
            }
            $out[$chat] = min($max, $count);
        }
        return $out;
    }

    private function find(string $chatId, string $messageId): ?int {
        foreach ($this->rows as $id => $m) {
            if ($m->chatId === $chatId && $m->messageId === $messageId) {
                return $id;
            }
        }
        return null;
    }
}
