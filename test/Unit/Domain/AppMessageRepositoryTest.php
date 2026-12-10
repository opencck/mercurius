<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Domain;

use OpenCCK\Test\Support\AppMessageRepositoryContract;
use OpenCCK\Test\Support\InMemoryAppMessageRepository;

final class AppMessageRepositoryTest extends AppMessageRepositoryContract {
    protected function setUp(): void {
        parent::setUp();
        $this->messages = new InMemoryAppMessageRepository();
    }
}
