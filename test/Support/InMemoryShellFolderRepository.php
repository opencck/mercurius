<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Agent\ShellKey;
use OpenCCK\Domain\Repository\ShellFolderRepository;

final class InMemoryShellFolderRepository implements ShellFolderRepository {
    /** @var array<string, array{folder: string, base: string}> */
    public array $rows = [];

    public function find(ShellKey $key): ?array {
        return $this->rows[self::of($key)] ?? null;
    }

    public function save(ShellKey $key, string $folder, string $base): void {
        $this->rows[self::of($key)] = ['folder' => $folder, 'base' => $base];
    }

    public function drop(ShellKey $key): void {
        unset($this->rows[self::of($key)]);
    }

    public function prune(int $days): void {}

    private static function of(ShellKey $key): string {
        return implode('|', [$key->conversationId, $key->memberId, $key->target, $key->holder, $key->shell]);
    }
}
