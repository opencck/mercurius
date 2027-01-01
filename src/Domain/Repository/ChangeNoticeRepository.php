<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use OpenCCK\Domain\Agent\ChangeNotice;

/** spec: brief/agent-loop.md#объявления-изменений */
interface ChangeNoticeRepository {
    public function find(int $conversationId, int $memberId, string $kind): ?ChangeNotice;

    /** Takes the place of the notice of the same kind. */
    public function save(int $conversationId, int $memberId, ChangeNotice $notice): void;
}
