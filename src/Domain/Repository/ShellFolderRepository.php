<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use OpenCCK\Domain\Agent\ShellKey;

/** spec: brief/connections.md#текущий-каталог-оболочки */
interface ShellFolderRepository {
    /** @return array{folder: string, base: string}|null base — the default folder when it was kept */
    public function find(ShellKey $key): ?array;

    public function save(ShellKey $key, string $folder, string $base): void;

    public function drop(ShellKey $key): void;

    /** Those nobody used for so long. */
    public function prune(int $days): void;
}
