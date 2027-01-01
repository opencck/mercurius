<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Agent\ChangeNotice;
use OpenCCK\Domain\Repository\ChangeNoticeRepository;

final class InMemoryChangeNoticeRepository implements ChangeNoticeRepository {
    /** @var array<string, ChangeNotice> */
    public array $notices = [];

    public function find(int $conversationId, int $memberId, string $kind): ?ChangeNotice {
        return $this->notices[$conversationId . ':' . $memberId . ':' . $kind] ?? null;
    }

    public function save(int $conversationId, int $memberId, ChangeNotice $notice): void {
        $this->notices[$conversationId . ':' . $memberId . ':' . $notice->kind] = $notice;
    }
}
