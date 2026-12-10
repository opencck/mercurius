<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Domain;

use OpenCCK\Test\Support\AppChatRepositoryContract;
use OpenCCK\Test\Support\InMemoryAppChatRepository;

final class AppChatRepositoryTest extends AppChatRepositoryContract {
    private int $next = 0;

    protected function setUp(): void {
        parent::setUp();
        $this->chats = new InMemoryAppChatRepository();
    }

    protected function member(): int {
        return ++$this->next;
    }

    protected function project(): int {
        return ++$this->next;
    }
}
