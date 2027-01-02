<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use OpenCCK\App\Agent\Step\FileChange;

/** What came of a command on a machine. */
final class MachineOutcome {
    /** @param list<FileChange> $changes files the command changed in its folder */
    public function __construct(
        public readonly bool $ok,
        /** for the model, already masked */
        public readonly string $text,
        public readonly array $changes = [],
        /** the folder it ended in; null — the machine did not say. spec: brief/connections.md#текущий-каталог-оболочки */
        public readonly ?string $folder = null,
        public readonly bool $folderOut = false,
        /** it did not run: the folder it was to start in is not there or not allowed any more */
        public readonly bool $noFolder = false,
        /** it goes on after its call. spec: brief/connections.md#фоновая-команда-на-машине */
        public readonly bool $running = false,
    ) {}
}
