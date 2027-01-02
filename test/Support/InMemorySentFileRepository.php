<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Agent\SentFile;
use OpenCCK\Domain\Repository\SentFileRepository;

final class InMemorySentFileRepository implements SentFileRepository {
    /** @var array<string, SentFile> */
    public array $files = [];

    public function save(SentFile $file): void {
        $this->files[$file->chatId . "\0" . $file->messageId] = $file;
    }

    public function find(string $chatId, string $messageId): ?SentFile {
        return $this->files[$chatId . "\0" . $messageId] ?? null;
    }

    /** Nothing here has a time: zero days means all of them. */
    public function expire(int $days): void {
        $this->files = $days > 0 ? $this->files : [];
    }
}
