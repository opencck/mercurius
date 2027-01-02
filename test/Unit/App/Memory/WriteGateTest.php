<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Memory;

use PHPUnit\Framework\TestCase;

/**
 * Facts are written by the memory component only, behind its one gate: a forgotten text has no way round it.
 *
 * spec: brief/memory.md#общая-точка-записи
 */
final class WriteGateTest extends TestCase {
    public function testNothingInTheApplicationWritesAFactPastTheGate(): void {
        $root = dirname(__DIR__, 4);
        $past = [];
        foreach (['src', 'bootstrap'] as $dir) {
            /** @var \SplFileInfo $file */
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() === 'php' && preg_match('~->(?:addFact|changeFact|restoreFact)\\(~', (string) file_get_contents($file->getPathname())) === 1) {
                    $past[] = $file->getFilename();
                }
            }
        }

        self::assertSame([], $past, 'use MemoryProposals');
    }
}
