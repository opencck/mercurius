<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

/**
 * Folders of a test in the temporary directory of the system: each is removed with all it holds once the test is over,
 * passed or not.
 */
trait TempDirs {
    /** @var list<string> */
    private array $tempDirs = [];

    /** A path that does not exist yet: the test makes the folder itself, the way its case needs it. */
    private function tempDir(string $prefix): string {
        return $this->tempDirs[] = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . '-' . bin2hex(random_bytes(6));
    }

    /** @after */
    protected function removeTempDirs(): void {
        foreach ($this->tempDirs as $dir) {
            self::removeTree($dir);
        }
        $this->tempDirs = [];
    }

    private static function removeTree(string $path): void {
        if (is_link($path) || is_file($path)) {
            // what Git wrote is read-only on Windows: it goes only once it may be written
            @chmod($path, 0666);
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $names = scandir($path);
        foreach ($names === false ? [] : $names as $name) {
            if ($name !== '.' && $name !== '..') {
                self::removeTree($path . DIRECTORY_SEPARATOR . $name);
            }
        }
        @rmdir($path);
    }
}
