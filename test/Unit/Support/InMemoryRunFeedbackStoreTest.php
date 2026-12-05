<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Support;

use OpenCCK\Test\Support\InMemoryRunFeedbackRepository;
use OpenCCK\Test\Support\RunFeedbackStoreContract;

final class InMemoryRunFeedbackStoreTest extends RunFeedbackStoreContract {
    protected function setUp(): void {
        parent::setUp();
        $this->feedback = new InMemoryRunFeedbackRepository();
        $this->runs = [1, 2];
        $this->people = [10, 11];
    }
}
