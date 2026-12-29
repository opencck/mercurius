<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Support;

use OpenCCK\Test\Support\GitPersonRepositoryContract;
use OpenCCK\Test\Support\InMemoryGitPersonRepository;

final class InMemoryGitPersonRepositoryTest extends GitPersonRepositoryContract {
    protected function setUp(): void {
        parent::setUp();
        $this->people = new InMemoryGitPersonRepository();
    }
}
