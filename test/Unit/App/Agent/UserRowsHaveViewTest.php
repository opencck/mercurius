<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use PHPUnit\Framework\TestCase;

/**
 * Every message the application writes as the user's says what it is: without that it is read by its text.
 *
 * spec: brief/agent-loop.md#вид-сообщения-для-модели
 */
final class UserRowsHaveViewTest extends TestCase {
    public function testEveryUserRowIsWrittenWithAView(): void {
        $root = dirname(__DIR__, 4);
        $without = [];
        $calls = 0;
        foreach (['src', 'bootstrap'] as $folder) {
            /** @var mixed $file */
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                preg_match_all('~->appendUser(\((?:[^()]++|(?1))*\))~', (string) file_get_contents($file->getPathname()), $found);
                foreach ($found[1] as $call) {
                    $calls++;
                    if (!str_contains($call, 'MessageView') && !str_contains($call, '$view')) {
                        $without[] = $file->getFilename();
                    }
                }
            }
        }

        self::assertGreaterThan(10, $calls);
        self::assertSame([], $without);
    }
}
