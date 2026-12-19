<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Domain;

use OpenCCK\Test\Support\AppWindowRepositoryContract;
use OpenCCK\Test\Support\InMemoryAppWindowRepository;

final class AppWindowRepositoryTest extends AppWindowRepositoryContract {
    protected function setUp(): void {
        parent::setUp();
        $this->windows = new InMemoryAppWindowRepository();
    }
}
