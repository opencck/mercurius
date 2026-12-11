<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Domain;

use OpenCCK\Test\Support\AppChatMarkRepositoryContract;
use OpenCCK\Test\Support\InMemoryAppChatMarkRepository;

final class AppChatMarkRepositoryTest extends AppChatMarkRepositoryContract {
    protected function setUp(): void {
        parent::setUp();
        $this->marks = new InMemoryAppChatMarkRepository();
    }
}
