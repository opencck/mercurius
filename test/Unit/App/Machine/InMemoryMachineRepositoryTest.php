<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\MachineRepositoryContract;

final class InMemoryMachineRepositoryTest extends MachineRepositoryContract {
    protected function setUp(): void {
        parent::setUp();
        $this->machines = new InMemoryMachineRepository();
        $this->first = 1;
        $this->second = 2;
        $this->project = 10;
        $this->salt = '';
    }
}
