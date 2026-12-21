<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use DateTimeImmutable;
use OpenCCK\Domain\Repository\DaemonQuestionRepository;

final class InMemoryDaemonQuestionRepository implements DaemonQuestionRepository {
    /** @var array<int, array{id: int, daemon: int, messenger: string, chat: string, message: string, status: string, answer: string, deadline: ?DateTimeImmutable}> */
    public array $questions = [];
    private int $next = 1;

    public function ask(int $daemonId, string $messenger, string $chatId, string $threadId, string $text, ?DateTimeImmutable $deadline): int {
        $id = $this->next++;
        $this->questions[$id] = ['id' => $id, 'daemon' => $daemonId, 'messenger' => $messenger, 'chat' => $chatId, 'message' => '', 'status' => 'open', 'answer' => '', 'deadline' => $deadline];
        return $id;
    }

    public function setMessage(int $id, string $messageId): void {
        if (isset($this->questions[$id])) {
            $this->questions[$id]['message'] = $messageId;
        }
    }

    public function find(int $id): ?array {
        $q = $this->questions[$id] ?? null;
        return $q === null ? null : ['id' => $q['id'], 'daemon' => $q['daemon'], 'status' => $q['status'], 'answer' => $q['answer']];
    }

    public function openFor(string $chatId, string $messageId): ?int {
        foreach ($this->questions as $q) {
            if ($q['status'] === 'open' && ($q['chat'] === $chatId || str_ends_with($q['chat'], ':' . $chatId)) && $q['message'] === $messageId) {
                return $q['id'];
            }
        }
        return null;
    }

    public function answer(int $id, string $answer, ?int $by): bool {
        if (($this->questions[$id]['status'] ?? null) !== 'open') {
            return false;
        }
        $this->questions[$id]['status'] = 'answered';
        $this->questions[$id]['answer'] = $answer;
        return true;
    }

    public function expire(DateTimeImmutable $now): int {
        $gone = 0;
        foreach ($this->questions as $id => $q) {
            if ($q['status'] === 'open' && $q['deadline'] !== null && $q['deadline'] <= $now) {
                $this->questions[$id]['status'] = 'expired';
                $gone++;
            }
        }
        return $gone;
    }
}
