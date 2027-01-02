<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Sandbox;

use OpenCCK\Sandbox\ContainerMemory;
use PHPUnit\Framework\TestCase;

/** spec: brief/agent-loop.md#ресурсы-сервера-и-песочницы */
final class ContainerMemoryTest extends TestCase {
    public function testTheCacheOfFilesIsNotUsedMemory(): void {
        $dir = sys_get_temp_dir() . '/mercurius-cgroup-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            self::assertNull((new ContainerMemory($dir))->read());
            file_put_contents($dir . '/memory.current', "5000\n");
            file_put_contents($dir . '/memory.max', "max\n");
            self::assertSame(['used' => 5000, 'limit' => null], (new ContainerMemory($dir))->read());
            file_put_contents($dir . '/memory.max', "8000\n");
            file_put_contents($dir . '/memory.stat', "anon 1000\ninactive_file 3000\nactive_file 10\n");
            self::assertSame(['used' => 2000, 'limit' => 8000], (new ContainerMemory($dir))->read());
        } finally {
            foreach (['memory.current', 'memory.max', 'memory.stat'] as $file) {
                @unlink($dir . '/' . $file);
            }
            rmdir($dir);
        }
    }
}
