<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Domain;

use OpenCCK\Test\Support\AppSidebarNodeRepositoryContract;
use OpenCCK\Test\Support\InMemoryAppSidebarNodeRepository;

final class AppSidebarNodeRepositoryTest extends AppSidebarNodeRepositoryContract {
    protected function setUp(): void {
        parent::setUp();
        $this->nodes = new InMemoryAppSidebarNodeRepository();
    }
}
