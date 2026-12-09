<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use OpenCCK\Domain\Entity\LlmCall;

interface LlmCallRepository {
    public function record(LlmCall $call): void;
}
