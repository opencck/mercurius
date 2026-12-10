<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Domain;

use OpenCCK\Test\Support\AppLayoutRepositoryContract;
use OpenCCK\Test\Support\InMemoryAppLayoutRepository;

final class AppLayoutRepositoryTest extends AppLayoutRepositoryContract {
    protected function setUp(): void {
        parent::setUp();
        $this->layouts = new InMemoryAppLayoutRepository();
    }
}
