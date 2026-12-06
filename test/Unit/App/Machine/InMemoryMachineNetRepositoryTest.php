<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use OpenCCK\Test\Support\InMemoryMachineNetRepository;
use OpenCCK\Test\Support\MachineNetRepositoryContract;

final class InMemoryMachineNetRepositoryTest extends MachineNetRepositoryContract {
    protected function setUp(): void {
        parent::setUp();
        $this->net = new InMemoryMachineNetRepository();
        [$this->machine, $this->other, $this->principal] = [1, 2, 7];
    }
}
