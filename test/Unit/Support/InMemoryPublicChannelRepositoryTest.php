<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Support;

use OpenCCK\Test\Support\PublicChannelRepositoryContract;
use OpenCCK\Test\Support\InMemoryPublicChannelRepository;

final class InMemoryPublicChannelRepositoryTest extends PublicChannelRepositoryContract {
    protected function setUp(): void {
        parent::setUp();
        $this->publicChannels = new InMemoryPublicChannelRepository();
    }
}
