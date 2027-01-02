<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

/**
 * What is already here of a file that comes from a machine: a transfer goes on from it after a lost link, if the machine
 * says the file is the same. For a file that goes to a machine — how much the machine said it has.
 *
 * spec: brief/connections.md#докачка
 */
final class FilePart {
    public int $got = 0;
    public int $size = 0;
    public string $sum = '';
    public ?\HashContext $hash = null;
}
