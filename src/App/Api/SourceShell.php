<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

/**
 * The commands the explorer reads a folder of the sandbox with, and what they print taken apart. A command starts in the
 * root of the source and says everything itself: what is outside the root it does not name. Values end with a NUL, for
 * a name of a file is any bytes but a NUL and a slash. A path given here has passed `AppProjects::path`.
 *
 * spec: brief/client-app.md#протокол-обозревателя
 * ref: references/hermes-agent/hermes_cli/web_routers/files.py@e96221fa:L1148-L1168 (fs_list) — one level of a folder, an
 *      error of a folder is its answer; отступление: several folders at once, with a bound and what is past it, and a
 *      link is told apart from a folder
 */
final class SourceShell {
    /** entries of one folder */
    public const ENTRIES_MAX = 1000;
    /** entries past ENTRIES_MAX are counted up to here */
    private const COUNTED_MAX = 100_000;
    /** bytes of the beginning of a file its kind is told by */
    public const HEAD = 8192;
    public const FOUND_MAX = 200;
    /** seconds a search goes: what is found by then is the answer */
    public const FIND_SECONDS = 10;

    /** A word of the shell; unlike escapeshellarg the same on every system and in every locale. */
    public static function word(string $text): string {
        return "'" . str_replace("'", "'\\''", $text) . "'";
    }

    private static function at(string $path): string {
        return self::word($path === '' ? '.' : './' . $path);
    }

    /**
     * One level of several folders. The folder is entered first and read from inside, so what was checked is what is read.
     *
     * @param list<string> $paths
     */
    public static function list(array $paths): string {
        $see = sprintf(
            <<<'SH'
                h=$(pwd -P); shopt -s nullglob dotglob; export LC_ALL=C
                see() (
                  cd -P -- "$1" 2>/dev/null || { printf 'x\0'; exit; }
                  d=$(pwd -P)
                  case "$d/" in "${h%%/}"/*) ;; *) printf 'x\0'; exit;; esac
                  [ -r . ] || { printf 'x\0'; exit; }
                  if [ -e .git ]; then printf 'r\0'; else printf 'd\0'; fi
                  find . -mindepth 1 -maxdepth 1 ! -name .git -printf '%%y\t%%f\t%%s\t%%T@\0' 2>/dev/null | sort -z | head -z -n %1$d
                  printf 'n%%s\0' "$(find . -mindepth 1 -maxdepth 1 ! -name .git -printf x 2>/dev/null | head -c %2$d | wc -c)"
                  for g in */.git; do printf 'g%%s\0' "${g%%/.git}"; done
                  printf '\0'
                )

                SH,
            self::ENTRIES_MAX,
            self::COUNTED_MAX,
        );
        return $see . implode("\n", array_map(static fn(string $p): string => 'see ' . self::at($p), $paths));
    }

    /**
     * @return list<array{repo: bool, count: int, items: list<array{name: string, kind: 'file'|'folder'|'link', size: int, modified: int, repo: bool}>}|null>
     *         by the folders asked, null — not a folder of the source; shorter than asked when the output was cut
     */
    public static function listed(string $out): array {
        $folders = [];
        $repo = null;
        $values = [];
        foreach (explode("\0", $out) as $value) {
            if ($repo === null) {
                if ($value === 'x') {
                    $folders[] = null;
                } elseif ($value === 'r' || $value === 'd') {
                    $repo = $value === 'r';
                    $values = [];
                }
            } elseif ($value !== '') {
                $values[] = $value;
            } else {
                $folders[] = self::folder($repo, $values);
                $repo = null;
            }
        }
        return $folders;
    }

    /**
     * @param list<non-empty-string> $values
     * @return array{repo: bool, count: int, items: list<array{name: string, kind: 'file'|'folder'|'link', size: int, modified: int, repo: bool}>}
     */
    private static function folder(bool $repo, array $values): array {
        $count = 0;
        $repos = [];
        foreach ($values as $value) {
            // no kind of `find` begins with these two
            if ($value[0] === 'n') {
                $count = (int) substr($value, 1);
            } elseif ($value[0] === 'g') {
                $repos[substr($value, 1)] = true;
            }
        }
        $items = [];
        foreach ($values as $value) {
            $parts = explode("\t", $value);
            if (count($parts) === 4 && $value[0] !== 'g' && self::shown($parts[1])) {
                $kind = self::kind($parts[0]);
                $items[] = ['name' => $parts[1], 'kind' => $kind, 'size' => max(0, (int) $parts[2]), 'modified' => (int) $parts[3], 'repo' => $kind === 'folder' && isset($repos[$parts[1]])];
            }
        }
        return ['repo' => $repo, 'count' => $count, 'items' => $items];
    }

    /** What a file is: where it really lies, its size and time, and its beginning. */
    public static function about(string $path): string {
        return sprintf(
            <<<'SH'
                h=$(pwd -P); f=$(readlink -f -- %1$s && printf .) || exit 3
                f=${f%%$'\n'.}
                [ -f "$f" ] && [ -r "$f" ] || exit 3
                case "$f" in "${h%%/}"/*) ;; *) exit 3;; esac
                printf '%%s\0' "${f#"${h%%/}"/}"
                stat -c '%%s %%Y' -- "$f" || exit 3
                head -c %2$d -- "$f"
                SH,
            self::at($path),
            self::HEAD,
        );
    }

    /** @return array{real: string, size: int, modified: int, head: string}|null `real` — from the root, links resolved */
    public static function told(string $out): ?array {
        $real = strstr($out, "\0", true);
        if ($real === false || $real === '') {
            return null;
        }
        $rest = explode("\n", substr($out, strlen($real) + 1), 2);
        if (count($rest) !== 2 || preg_match('/^(\d{1,18}) (-?\d{1,12})$/D', $rest[0], $m) !== 1) {
            return null;
        }
        return ['real' => $real, 'size' => (int) $m[1], 'modified' => (int) $m[2], 'head' => $rest[1]];
    }

    /** Names with the text in them, any case, from the root down; a text with a slash is looked for in the path. */
    public static function find(string $query): string {
        $text = '*' . (string) preg_replace('/[*?\[\\\\]/', '\\\\$0', $query) . '*';
        return sprintf(
            'export LC_ALL=C.UTF-8; timeout %d find . -mindepth 1 -maxdepth %d -name .git -prune -o %s %s -printf %s 2>/dev/null | head -z -n %d; printf %s "${PIPESTATUS[0]}"',
            self::FIND_SECONDS,
            AppProjects::DEPTH_MAX,
            str_contains($query, '/') ? '-ipath' : '-iname',
            self::word($text),
            self::word('%y\t%P\0'),
            self::FOUND_MAX + 1,
            self::word('\0%s'),
        );
    }

    /** @return array{items: list<array{path: string, kind: 'file'|'folder'|'link'}>, more: bool} */
    public static function found(string $out): array {
        $values = explode("\0", $out);
        $late = array_pop($values) === '124';
        $items = [];
        foreach ($values as $value) {
            [$type, $path] = explode("\t", $value, 2) + [1 => ''];
            if ($path !== '' && AppProjects::path($path) !== null) {
                $items[] = ['path' => $path, 'kind' => self::kind($type)];
            }
        }
        return ['items' => array_slice($items, 0, self::FOUND_MAX), 'more' => $late || count($items) > self::FOUND_MAX];
    }

    /** A name the protocol can carry back: text, without control characters and a backslash. */
    private static function shown(string $name): bool {
        return $name !== '' && AppProjects::path($name) !== null;
    }

    /** @return 'file'|'folder'|'link' */
    private static function kind(string $type): string {
        return match ($type) {
            'd' => 'folder',
            'l' => 'link',
            default => 'file',
        };
    }
}
