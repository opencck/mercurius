<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Domain;

use OpenCCK\Test\Support\AccountLinkStoreContract;
use OpenCCK\Test\Support\InMemoryAccountLinkRepository;

final class InMemoryAccountLinkStoreTest extends AccountLinkStoreContract {
    protected function setUp(): void {
        parent::setUp();
        $this->links = new InMemoryAccountLinkRepository();
        $this->first = 1;
        $this->second = 2;
        $this->salt = 'x';
    }
}
