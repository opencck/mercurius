<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Sandbox;

/**
 * The questions the core asks git about a repository of a folder, and what git prints taken apart. A repository is
 * untrusted data: its settings, hooks and attributes may name programs, and reading must start none of them. Every
 * command here begins with the same prelude, which turns them off, and enters a repository by `enter`, which takes only
 * one that lies in the folder whole. A command starts in the root of the folder; a path given here has passed
 * `AppProjects::path`.
 *
 * spec: brief/client-app.md#чтение-git-в-песочнице
 * ref: references/hermes-agent/apps/desktop/electron/git-review-ops.ts@e96221fa — status and diff of a repository for a
 *      person; отступление: наш репозиторий недоверенный, поэтому его программы гасятся до первого запроса
 */
final class GitReading {
    /** repositories told of one folder */
    public const REPOS_MAX = 50;
    /** folders down from the root a repository is looked for */
    public const DEPTH = 3;
    /** records of a state: what changed goes first, what is left out by .gitignore last */
    public const ENTRIES_MAX = 5000;
    /** bytes of a text or of its changes for the screen */
    public const TEXT_MAX = 524_288;
    /** seconds one question goes */
    private const SECONDS = 20;
    /** refs of the snapshots: under no branch, tag or remote */
    public const SNAPSHOTS = 'refs/mercurius/snapshots/';
    /** the file in the git folder of a repository the application made itself */
    public const CREATED = 'mercurius-created';
    /** the mark in a folder: no repository is made here */
    public const NONE = '.mercurius/no-git';

    /**
     * Settings that would start a program or change what git prints, off for every command. A folder may hold files of two
     * users, of a project and of its owner, so git does not ask whose the repository is: nothing of it is trusted anyway.
     */
    private const SETTINGS = [
        'safe.directory=*',
        'core.fsmonitor=false', 'core.hooksPath=/dev/null', 'core.pager=cat', 'core.untrackedCache=false', 'core.logAllRefUpdates=false',
        'diff.external=', 'log.showSignature=false', 'commit.gpgSign=false', 'submodule.recurse=false', 'color.ui=false', 'gc.auto=0', 'maintenance.auto=false',
    ];

    /**
     * What every command starts with: `$h` — the root, `g` — git without programs, `enter <folder>` — goes into a
     * repository, false when it is none, is broken, lies outside or is reached through a link: the path asked for is the one
     * judged as a place of secrets; `$gd` — its git folder.
     */
    public static function prelude(): string {
        $settings = implode(' ', array_map(static fn(string $s): string => "-c '$s'", self::SETTINGS));
        return <<<SH
            h=\$(pwd -P); for v in "\${!GIT_@}"; do unset "\$v"; done
            export PATH=/usr/local/bin:/usr/bin:/bin LC_ALL=C.UTF-8 GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null GIT_ATTR_NOSYSTEM=1 GIT_OPTIONAL_LOCKS=0 \\
              GIT_LITERAL_PATHSPECS=1 GIT_TERMINAL_PROMPT=0 GIT_NO_LAZY_FETCH=1 GIT_ALLOW_PROTOCOL=none GIT_NO_REPLACE_OBJECTS=1
            g() { git {$settings} "\$@"; }
            inside() { case "\$1/" in "\${h%/}"/*) ;; *) return 1;; esac; }
            enter() {
              [ "\$1" != . ] || set -- ''
              cd -P -- "\$h/\$1" 2>/dev/null || return 1
              local at c k v n=0; at=\$(pwd -P); [ "\$at" = "\${h%/}\${1:+/\$1}" ] && [ -e .git ] || return 1
              [ "\$(g rev-parse --show-toplevel 2>/dev/null)" = "\$at" ] || return 1
              gd=\$(realpath -- "\$(g rev-parse --absolute-git-dir 2>/dev/null)" 2>/dev/null) && inside "\$gd" || return 1
              c=\$(realpath -- "\$(g rev-parse --path-format=absolute --git-common-dir 2>/dev/null)" 2>/dev/null) && inside "\$c" || return 1
              while IFS= read -r -d '' k; do
                case "\$k" in *.clean|*.smudge|*.process) v=;; *.required) v=false;; *) continue;; esac
                export "GIT_CONFIG_KEY_\$n=\$k" "GIT_CONFIG_VALUE_\$n=\$v"; n=\$((n + 1)); [ \$n -le 200 ] || return 1
              done < <(g config --name-only -z --get-regexp '^filter\\.' 2>/dev/null)
              export GIT_CONFIG_COUNT=\$n
            }

            SH;
    }

    /** A word of the shell. */
    public static function word(string $text): string {
        return "'" . str_replace("'", "'\\''", $text) . "'";
    }

    /**
     * Folders with a `.git`, the nearest first; whether they are repositories `enter` tells. `$own` — without the folders
     * of projects in a member's.
     */
    public static function walk(bool $own = false): string {
        return sprintf(
            "timeout 5 find . -mindepth 1 -maxdepth %d \\( " . ($own ? '-path ./projects -o ' : '') . "-name node_modules -o -name vendor -o -name .cache -o -name .local -o -name .npm -o -name .venv \\) -prune"
            . " -o -name .git -printf '%%d\\t%%P\\0' -prune 2>/dev/null | sort -z -n | cut -z -f 2- | sed -z -e 's|/*\\.git\$||'",
            self::DEPTH + 1,
        );
    }

    /** The repositories of a folder. */
    public static function repos(): string {
        return self::prelude() . sprintf(
            <<<'SH'
                [ -e %s ] && printf 'none\0'
                %s | head -z -n %d | while IFS= read -r -d '' p; do (
                  enter "$p" || exit
                  kind=repository; [ -f .git ] && kind=submodule; [ -f "$gd/%s" ] && kind=created
                  printf 'r%%s\t%%s\t%%s\t%%s\0' "$kind" "$(g rev-parse -q --verify --short HEAD 2>/dev/null)" "$(g symbolic-ref -q --short HEAD 2>/dev/null)" "$p"
                ); done
                SH,
            self::NONE,
            self::walk(),
            self::REPOS_MAX,
            self::CREATED,
        );
    }

    /** @return array{none: bool, items: list<array{path: string, kind: 'repository'|'submodule'|'created', branch: string, head: string}>} */
    public static function toldRepos(string $out): array {
        $items = [];
        foreach (explode("\0", $out) as $value) {
            $parts = explode("\t", $value, 4);
            if (count($parts) === 4 && self::shown($parts[3], true)) {
                $kind = match ($parts[0]) {
                    'rsubmodule' => 'submodule',
                    'rcreated' => 'created',
                    default => 'repository',
                };
                $items[] = ['path' => $parts[3], 'kind' => $kind, 'branch' => self::line($parts[2], 200), 'head' => self::line($parts[1], 40)];
            }
        }
        return ['none' => str_starts_with($out, "none\0"), 'items' => $items];
    }

    /**
     * The state of every changed file, in the index and in the working folder apart, then what is left out by
     * .gitignore: a folder left out whole is one record. git does not go into submodules: they have settings of their own.
     */
    public static function status(string $repo): string {
        return self::prelude() . sprintf(
            "enter %s || exit 3\ng for-each-ref --format='%%(refname:lstrip=3)%%09%%(creatordate:unix)%%09%%(contents:subject)' %s 2>/dev/null | sort -rn | head -n 20; printf '\\0'\n"
            . "timeout %d git %s status --porcelain=v2 -z --branch --untracked-files=all --ignored=matching --ignore-submodules=dirty --find-renames 2>/dev/null | head -z -n %d; printf 'end%%s\\0' \"\${PIPESTATUS[0]}\"",
            self::word($repo),
            self::SNAPSHOTS,
            self::SECONDS,
            implode(' ', array_map(static fn(string $s): string => "-c '$s'", self::SETTINGS)),
            self::ENTRIES_MAX + 1,
        );
    }

    /**
     * @return array{branch: string, head: string, upstream: string, ahead: int, behind: int, more: bool, ignored: list<string>,
     *     snapshots: list<array{id: int, at: int, reason: string}>,
     *     items: list<array{path: string, index: ?string, work: ?string, from?: string}>}|null null — git did not answer
     */
    public static function toldStatus(string $out): ?array {
        $parts = explode("\0", $out, 2);
        $values = explode("\0", $parts[1] ?? '');
        $snapshots = [];
        foreach (explode("\n", $parts[0]) as $row) {
            $parts = explode("\t", $row, 3);
            if (count($parts) === 3 && self::snapshot($parts[0]) !== null) {
                $snapshots[] = ['id' => (int) $parts[0], 'at' => (int) $parts[1], 'reason' => self::line($parts[2], 200)];
            }
        }
        $told = ['branch' => '', 'head' => '', 'upstream' => '', 'ahead' => 0, 'behind' => 0];
        $items = [];
        $ignored = [];
        $code = null;
        $records = 0;
        while (($value = array_shift($values)) !== null) {
            $records++;
            if (preg_match('/^end(\d+)$/D', $value, $m) === 1) {
                $code = (int) $m[1];
                break;
            }
            if (str_starts_with($value, '# branch.')) {
                [$name, $text] = explode(' ', substr($value, 9), 2) + [1 => ''];
                if ($name === 'ab' && preg_match('/^\+(\d+) -(\d+)$/D', $text, $m) === 1) {
                    [$told['ahead'], $told['behind']] = [(int) $m[1], (int) $m[2]];
                } elseif ($name === 'oid') {
                    $told['head'] = $text === '(initial)' ? '' : self::line($text, 64);
                } elseif ($name === 'head') {
                    $told['branch'] = $text === '(detached)' ? '' : self::line($text, 200);
                } elseif ($name === 'upstream') {
                    $told['upstream'] = self::line($text, 200);
                }
                continue;
            }
            [$sort, $rest] = explode(' ', $value, 2) + [1 => ''];
            $from = $sort === '2' ? (string) array_shift($values) : '';
            // how many words stand before the path
            $words = ['1' => 7, '2' => 8, 'u' => 9, '?' => 0, '!' => 0][$sort] ?? null;
            if ($words === null) {
                continue;
            }
            $parts = explode(' ', $rest, $words + 1);
            $path = $parts[$words] ?? '';
            if ($sort === '!') {
                if (self::shown(rtrim($path, '/'))) {
                    $ignored[] = $path;
                }
                continue;
            }
            // a repository inside, not a submodule, is told as a folder
            if (!self::shown(rtrim($path, '/'))) {
                continue;
            }
            $item = ['path' => $path];
            $letters = substr($rest, 0, 2);
            $item += match ($sort) {
                '?' => ['index' => null, 'work' => 'untracked'],
                'u' => ['index' => 'conflict', 'work' => 'conflict'],
                default => ['index' => self::state(substr($letters, 0, 1)), 'work' => self::state(substr($letters, 1, 1))],
            };
            $items[] = $item + ($from !== '' && self::shown($from) ? ['from' => $from] : []);
        }
        // head ends the pipe when it has enough: git then dies of it, and that is no failure
        $more = $records > self::ENTRIES_MAX || $code === null || $code === 124;
        if (!$more && $code !== 0) {
            return null;
        }
        return $told + ['more' => $more, 'ignored' => $ignored, 'snapshots' => $snapshots, 'items' => $items];
    }

    /**
     * The changes of one file as a patch. `$base`: `index` — the working folder against the index, `staged` — the index
     * against HEAD, `head` — the working folder against HEAD, a number — against that snapshot.
     */
    public static function diff(string $repo, string $path, string $base): string {
        $against = match ($base) {
            'index' => '',
            'staged' => '--cached "$head"',
            'head' => '"$head"',
            default => '',
        };
        $prepare = self::snapshot($base) === null ? '' : 'ref=' . self::SNAPSHOTS . $base . '; g rev-parse -q --verify "$ref" >/dev/null || exit 4; t=$(mktemp -d) || exit 4; '
            . 'trap \'rm -rf -- "$t"\' EXIT; export GIT_INDEX_FILE=$t/index; g read-tree "$ref" || exit 4' . "\n";
        return self::prelude() . 'enter ' . self::word($repo) . " || exit 3\n" . $prepare
            // before the first commit everything is new: the empty tree stands for HEAD
            . "head=\$(g rev-parse -q --verify HEAD) || head=\$(g hash-object -t tree /dev/null)\n"
            . 'timeout ' . self::SECONDS . ' git ' . implode(' ', array_map(static fn(string $s): string => "-c '$s'", self::SETTINGS))
            . ' diff --no-color --no-ext-diff --no-textconv --no-renames --no-relative --submodule=short --ignore-submodules=dirty --src-prefix=a/ --dst-prefix=b/ -U3 --inter-hunk-context=0 '
            . $against . ' -- ' . self::word($path) . ' 2>/dev/null | head -c ' . (self::TEXT_MAX + 1);
    }

    /**
     * @return array{state: 'same'|'added'|'deleted'|'modified', binary: bool, cut: bool, patch: string} the patch from its
     *         first `@@`; nothing in it when the file is binary or too much changed
     */
    public static function toldDiff(string $out): array {
        $at = str_starts_with($out, '@@ ') ? 0 : strpos($out, "\n@@ ");
        $head = $at === false ? $out : substr($out, 0, $at);
        $state = match (true) {
            $out === '' => 'same',
            str_contains($head, "\nnew file mode ") => 'added',
            str_contains($head, "\ndeleted file mode ") => 'deleted',
            default => 'modified',
        };
        $cut = strlen($out) > self::TEXT_MAX;
        $patch = $at === false || $cut ? '' : ltrim(substr($out, $at), "\n");
        $binary = str_contains($head, "\nBinary files ") || !mb_check_encoding($patch, 'UTF-8') || str_contains($patch, "\0");
        return ['state' => $state, 'binary' => $binary, 'cut' => $cut, 'patch' => $binary ? '' : $patch];
    }

    /** A file as it was: in the index, in HEAD, in a commit or in a snapshot. */
    public static function file(string $repo, string $path, string $revision): string {
        $of = match (true) {
            $revision === 'index' => ':0',
            self::snapshot($revision) !== null => self::SNAPSHOTS . $revision,
            default => $revision,
        };
        return self::prelude() . 'enter ' . self::word($repo) . " || exit 3\n"
            . 'o=' . self::word($of . ':' . $path) . '; [ "$(g cat-file -t "$o" 2>/dev/null)" = blob ] || exit 4; g cat-file -s "$o"; g cat-file blob "$o" 2>/dev/null | head -c ' . self::TEXT_MAX;
    }

    /** @return array{size: int, text: ?string}|null null — there was no such file; `text` null — not a text, or too long */
    public static function toldFile(string $out): ?array {
        $parts = explode("\n", $out, 2);
        if (count($parts) !== 2 || preg_match('/^\d{1,18}$/D', $parts[0]) !== 1) {
            return null;
        }
        $size = (int) $parts[0];
        return ['size' => $size, 'text' => $size > self::TEXT_MAX || str_contains($parts[1], "\0") || !mb_check_encoding($parts[1], 'UTF-8') ? null : $parts[1]];
    }

    /** The number of a snapshot; null — it is none. */
    public static function snapshot(string $text): ?int {
        return preg_match('/^[1-9]\d{0,8}$/D', $text) === 1 ? (int) $text : null;
    }

    /** A commit as it may be asked for: HEAD or a whole hash. */
    public static function commit(string $text): bool {
        return $text === 'HEAD' || preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/D', $text) === 1;
    }

    private static function state(string $letter): ?string {
        return match ($letter) {
            'M', 'T' => 'modified',
            'A' => 'added',
            'D' => 'deleted',
            'R' => 'renamed',
            'C' => 'copied',
            'U' => 'conflict',
            default => null,
        };
    }

    /** A path the protocol can carry back. */
    private static function shown(string $path, bool $root = false): bool {
        return ($root || $path !== '') && \OpenCCK\App\Api\AppProjects::path($path) === $path;
    }

    /** A text of the repository on one line: no control or invisible characters, cut to a bound. */
    public static function line(string $text, int $max): string {
        return mb_substr((string) preg_replace('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]+/u', ' ', mb_scrub($text)), 0, $max);
    }
}
