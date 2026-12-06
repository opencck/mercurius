<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Card buttons are routed by the two letters before the first colon of their data: two classes with the same letters
 * share one key of the router map, and the later one silently takes the presses of the other.
 */
final class CallbackPrefixTest extends TestCase {
    public function testCardPrefixesAreUnique(): void {
        $owners = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            if (preg_match("/const PREFIX = '([a-z]{2})';/", $code, $m) === 1) {
                $owners[$m[1]][] = $file->getBasename('.php');
            }
        }
        self::assertNotEmpty($owners);
        $clashes = array_filter($owners, static fn(array $classes): bool => count($classes) > 1);
        self::assertSame([], $clashes, 'card prefixes used by more than one class');
    }
}
