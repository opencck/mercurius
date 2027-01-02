<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use OpenCCK\Test\Support\InMemoryResultFileRepository;
use OpenCCK\Test\Support\ResultFileRepositoryContract;

final class InMemoryResultFileRepositoryTest extends ResultFileRepositoryContract {
    protected function setUp(): void {
        parent::setUp();
        $this->files = new InMemoryResultFileRepository();
    }
}
