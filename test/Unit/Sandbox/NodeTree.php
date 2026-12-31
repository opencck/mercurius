<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Sandbox;

/**
 * A copy of the image's `/opt/node` in a temporary folder, with stubs for the versions, for the tests of the wrapper
 * and of `node-install`: the scripts find their root by their own place, so the copy is all they need.
 */
final class NodeTree {
    private static ?bool $bash = null;

    public static function usable(): bool {
        return self::$bash ??= self::exec(['bash', '-c', 'command -v readlink sha256sum tar sort >/dev/null && echo ok'], null, null)[1] === "ok\n";
    }

    /** @return string the folder: `node/shim` with the scripts, `home` — the home of who runs them */
    public static function make(): string {
        $tree = str_replace('\\', '/', sys_get_temp_dir()) . '/mercurius-node-' . bin2hex(random_bytes(6));
        mkdir($tree . '/node/shim', 0777, true);
        mkdir($tree . '/home', 0777, true);
        $scripts = dirname(__DIR__, 3) . '/.docker/sandbox';
        foreach (['node', 'npm', 'npx', 'corepack', 'node-which'] as $tool) {
            copy($scripts . '/node-shim.sh', $tree . '/node/shim/' . $tool);
        }
        if (is_file($scripts . '/node-install.sh')) {
            copy($scripts . '/node-install.sh', $tree . '/node/shim/node-install');
        }
        foreach (self::names($tree . '/node/shim') as $script) {
            // as in the image: `node-install` runs `node-which` by its path
            chmod($tree . '/node/shim/' . $script, 0755);
        }
        return $tree;
    }

    /** A version that only says its tool, its number and its arguments; `child` asks the `node` of its PATH elsewhere. */
    public static function version(string $dir, string $version): void {
        @mkdir($dir . '/bin', 0777, true);
        foreach (['node', 'npm', 'npx', 'corepack'] as $tool) {
            file_put_contents($dir . '/bin/' . $tool, "#!/bin/bash\nif [ \"\${1:-}\" = child ]; then cd / && exec node -v; fi\necho \"$tool $version \$*\"\n");
            chmod($dir . '/bin/' . $tool, 0755);
        }
        file_put_contents($dir . '/VERSION', $version . "\n");
    }

    /**
     * A release on the mirror of the tree (`dist`), as nodejs.org lays it out: the archive and its sums under the
     * version and under the newest of its major, and a line of the index.
     *
     * @param string|null $sum a sum to publish instead of the true one
     */
    public static function release(string $tree, string $version, ?string $sum = null, ?string $archiveName = null): void {
        $arch = trim(self::exec(['bash', '-c', 'case "$(uname -m)" in x86_64) echo x64;; aarch64|arm64) echo arm64;; *) uname -m;; esac'], null, null)[1]);
        $name = "node-v$version-linux-$arch";
        $build = $tree . '/build/' . $name;
        self::version($build, 'v' . $version);
        $major = explode('.', $version)[0];
        foreach ([$tree . "/dist/v$version", $tree . "/dist/latest-v$major.x"] as $dir) {
            @mkdir($dir, 0777, true);
            self::exec(['bash', '-c', 'tar -cJ -C "$2" "$3" > "$1"', 'x', "$dir/$name.tar.xz", $tree . '/build', $name], null, null);
            $true = (string) hash_file('sha256', "$dir/$name.tar.xz");
            file_put_contents("$dir/SHASUMS256.txt", "0000  node-v$version.tar.gz\n" . ($sum ?? $true) . '  ' . ($archiveName ?? "$name.tar.xz") . "\n");
        }
        file_put_contents($tree . '/dist/index.json', '{"version":"v' . $version . '","date":"2026-01-01","lts":false},' . "\n", FILE_APPEND);
        file_put_contents($tree . '/node/mirror', 'file://' . (str_starts_with($tree, '/') ? '' : '/') . $tree . "/dist\n");
    }

    /** Puts the Node of this machine, with the `semver` of its npm, in place of the stub `node`; false — there is none. */
    public static function realNode(string $dir): bool {
        [$code, $out] = self::exec(['bash', '-c', 'command -v node && npm root -g'], null, null);
        $lines = explode("\n", trim(str_replace('\\', '/', $out)));
        if ($code !== 0 || count($lines) !== 2 || !is_file($lines[1] . '/npm/node_modules/semver/package.json')) {
            return false;
        }
        file_put_contents($dir . '/bin/node', "#!/bin/bash\nexec \"{$lines[0]}\" \"\$@\"\n");
        self::copyDir($lines[1] . '/npm/node_modules/semver', $dir . '/lib/node_modules/npm/node_modules/semver');
        return true;
    }

    /**
     * @param array<array-key, string> $argv the script and its arguments
     * @param array<string, string> $env
     * @return array{int, string, string} the code, stdout, stderr
     */
    public static function run(string $tree, array $argv, string $cwd, array $env = []): array {
        $base = getenv();
        unset($base['MERCURIUS_NODE']);
        return self::exec(['bash', ...array_values($argv)], $cwd, ['HOME' => $tree . '/home'] + $env + $base);
    }

    public static function remove(string $dir): void {
        if (!is_dir($dir) || is_link($dir)) {
            @unlink($dir);
            return;
        }
        foreach (self::names($dir) as $name) {
            self::remove($dir . '/' . $name);
        }
        @rmdir($dir);
    }

    /** @return list<string> */
    public static function names(string $dir): array {
        $names = is_dir($dir) ? scandir($dir) : false;
        return $names === false ? [] : array_values(array_diff($names, ['.', '..']));
    }

    private static function copyDir(string $from, string $to): void {
        @mkdir($to, 0777, true);
        foreach (self::names($from) as $name) {
            is_dir($from . '/' . $name) ? self::copyDir($from . '/' . $name, $to . '/' . $name) : copy($from . '/' . $name, $to . '/' . $name);
        }
    }

    /**
     * @param list<string> $argv
     * @param array<string, string>|null $env
     * @return array{int, string, string}
     */
    private static function exec(array $argv, ?string $cwd, ?array $env): array {
        $process = @proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env);
        if (!is_resource($process)) {
            return [-1, '', ''];
        }
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        return [proc_close($process), $out, $err];
    }
}
