<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use OpenCCK\Domain\Agent\SentFile;

/** spec: brief/internet.md#приём */
interface SentFileRepository {
    public function save(SentFile $file): void;

    public function find(string $chatId, string $messageId): ?SentFile;

    /** Forgets what was sent longer than $days days ago. */
    public function expire(int $days): void;
}
