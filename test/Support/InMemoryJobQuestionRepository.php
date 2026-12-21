<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use DateTimeImmutable;
use OpenCCK\Domain\Job\JobQuestion;
use OpenCCK\Domain\Repository\JobQuestionRepository;

final class InMemoryJobQuestionRepository implements JobQuestionRepository {
    /** @var array<int, JobQuestion> */
    public array $questions = [];

    public function ask(int $jobId, int $runNumber, string $messenger, string $chatId, string $threadId, string $text, string $then, bool $runAfter, ?DateTimeImmutable $deadline): ?JobQuestion {
        if ($this->openFor($jobId) !== null) {
            return null;
        }
        $id = count($this->questions) + 1;
        return $this->questions[$id] = new JobQuestion($id, $jobId, $runNumber, $messenger, $chatId, $threadId, '', $text, $then, $runAfter, $deadline, JobQuestion::OPEN, createdAt: new DateTimeImmutable());
    }

    public function setTabs(int $id, string $profile, array $tabs): void {
        $q = $this->questions[$id] ?? null;
        if ($q !== null) {
            $this->questions[$id] = new JobQuestion($q->id, $q->jobId, $q->runNumber, $q->messenger, $q->chatId, $q->threadId, $q->messageId, $q->text, $q->then, $q->runAfter, $q->deadline, $q->status, $q->answeredBy, $q->answer, $q->createdAt, $profile, $tabs);
        }
    }

    public function setMessage(int $id, string $messageId): void {
        $q = $this->questions[$id] ?? null;
        if ($q !== null) {
            $this->questions[$id] = new JobQuestion($q->id, $q->jobId, $q->runNumber, $q->messenger, $q->chatId, $q->threadId, $messageId, $q->text, $q->then, $q->runAfter, $q->deadline, $q->status, $q->answeredBy, $q->answer, $q->createdAt, $q->profile, $q->tabs);
        }
    }

    public function find(int $id): ?JobQuestion {
        return $this->questions[$id] ?? null;
    }

    public function openFor(int $jobId): ?JobQuestion {
        foreach ($this->questions as $q) {
            if ($q->jobId === $jobId && $q->open()) {
                return $q;
            }
        }
        return null;
    }

    public function openAt(string $chatId, string $threadId): array {
        return array_values(array_filter($this->questions, static fn(JobQuestion $q): bool => $q->open() && $q->chatId === $chatId && $q->threadId === $threadId));
    }

    public function due(DateTimeImmutable $now): array {
        return array_values(array_filter($this->questions, static fn(JobQuestion $q): bool => $q->open() && $q->deadline !== null && $q->deadline <= $now));
    }

    public function close(int $id, string $status, ?int $answeredBy = null, string $answer = ''): bool {
        $q = $this->questions[$id] ?? null;
        if ($q === null || !$q->open()) {
            return false;
        }
        $this->questions[$id] = new JobQuestion($q->id, $q->jobId, $q->runNumber, $q->messenger, $q->chatId, $q->threadId, $q->messageId, $q->text, $q->then, $q->runAfter, $q->deadline, $status, $answeredBy, $answer, $q->createdAt, $q->profile, $q->tabs);
        return true;
    }
}
