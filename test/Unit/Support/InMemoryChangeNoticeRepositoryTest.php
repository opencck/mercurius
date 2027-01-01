<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Support;

use OpenCCK\Test\Support\ChangeNoticeStoreContract;
use OpenCCK\Test\Support\InMemoryChangeNoticeRepository;

final class InMemoryChangeNoticeRepositoryTest extends ChangeNoticeStoreContract {
    protected function setUp(): void {
        parent::setUp();
        $this->notices = new InMemoryChangeNoticeRepository();
    }
}
