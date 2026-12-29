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
    /** commits in one answer */
    public const PAGE = 100;
    /** files told of one commit, bytes of its message */
    public const FILES_MAX = 5000;
    private const MESSAGE_MAX = 16_384;
    private const PARENTS_MAX = 50;
    /** branches and tags in one answer */
    public const BRANCHES_MAX = 300;
    /** runs of lines with one commit */
    public const RUNS_MAX = 20_000;
    /** the last second a date of the client app may have: a commit names any */
    private const TIME_MAX = 8_640_000_000_000;
    /** what is told of a commit: hash, parents, author, address, time, marks, the first line */
    private const FIELDS = '%H%x00%P%x00%an%x00%ae%x00%at%x00%D%x00%s';
    /** marks are branches, tags and HEAD: a snapshot is none; names are those of the commit, not of a .mailmap */
    private const MARKS = "--decorate=full --decorate-refs=HEAD --decorate-refs='refs/heads/*' --decorate-refs='refs/tags/*' --decorate-refs='refs/remotes/*' --no-mailmap --no-show-signature --no-notes";
    /** nothing of the repository draws the changes */
    private const PLAIN = '--no-color --no-ext-diff --no-textconv';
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
        'core.alternateRefsCommand=true', 'diff.external=', 'log.showSignature=false', 'commit.gpgSign=false', 'submodule.recurse=false', 'color.ui=false', 'gc.auto=0', 'maintenance.auto=false',
    ];

    /**
     * What every command starts with: `$h` — the root, `g` — git without programs, `enter <folder>` — goes into a
     * repository, false when it is none, is broken, lies outside or is reached through a link: the path asked for is the one
     * judged as a place of secrets; `$gd` — its git folder; `mark` — a print of what is in the index and not in the commit.
     */
    public static function prelude(): string {
        $settings = implode(' ', array_map(static fn(string $s): string => "-c '$s'", self::SETTINGS));
        return <<<SH
            h=\$(pwd -P); limit=; for v in "\${!GIT_@}"; do unset "\$v"; done
            export PATH=/usr/local/bin:/usr/bin:/bin LC_ALL=C.UTF-8 GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null GIT_ATTR_NOSYSTEM=1 GIT_OPTIONAL_LOCKS=0 \\
              GIT_LITERAL_PATHSPECS=1 GIT_TERMINAL_PROMPT=0 GIT_NO_LAZY_FETCH=1 GIT_ALLOW_PROTOCOL=none GIT_NO_REPLACE_OBJECTS=1
            g() { \$limit git {$settings} "\$@"; }
            mark() { g diff --cached --raw -z --no-renames --no-abbrev --no-ext-diff --no-textconv --ignore-submodules=dirty 2>/dev/null | sha256sum | cut -c 1-64; }
            inside() { case "\$1/" in "\${h%/}"/*) ;; *) return 1;; esac; }
            enter() {
              [ "\$1" != . ] || set -- ''
              cd -P -- "\$h/\$1" 2>/dev/null || return 1
              local at c k v n=0; at=\$(pwd -P); [ "\$at" = "\${h%/}\${1:+/\$1}" ] && [ -e .git ] || return 1
              [ "\$(g rev-parse --show-toplevel 2>/dev/null)" = "\$at" ] || return 1
              gd=\$(realpath -- "\$(g rev-parse --absolute-git-dir 2>/dev/null)" 2>/dev/null) && inside "\$gd" || return 1
              c=\$(realpath -- "\$(g rev-parse --path-format=absolute --git-common-dir 2>/dev/null)" 2>/dev/null) && inside "\$c" || return 1
              while IFS= read -r -d '' k; do
                # a hook may be a setting too: core.hooksPath is not about those
                case "\$k" in hook.*.*) k=\${k%.*}.enabled v=false;; hook.*) continue;; *.clean|*.smudge|*.process) v=;; *.required) v=false;; *) continue;; esac
                export "GIT_CONFIG_KEY_\$n=\$k" "GIT_CONFIG_VALUE_\$n=\$v"; n=\$((n + 1)); [ \$n -le 200 ] || return 1
              done < <(g config --name-only -z --get-regexp '^(filter|hook)\\.' 2>/dev/null)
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
            "enter %s || exit 3\ng for-each-ref --format='%%(refname:lstrip=3)%%09%%(creatordate:unix)%%09%%(contents:subject)' %s 2>/dev/null | sort -rn | head -n 20; printf '\\0# index %%s\\0' \"\$(mark)\"\n"
            . "timeout %d git %s status --porcelain=v2 -z --branch --untracked-files=all --ignored=matching --ignore-submodules=dirty --find-renames 2>/dev/null | head -z -n %d; printf 'end%%s\\0' \"\${PIPESTATUS[0]}\"",
            self::word($repo),
            self::SNAPSHOTS,
            self::SECONDS,
            implode(' ', array_map(static fn(string $s): string => "-c '$s'", self::SETTINGS)),
            self::ENTRIES_MAX + 1,
        );
    }

    /**
     * @return array{branch: string, head: string, upstream: string, ahead: int, behind: int, more: bool, ignored: list<string>, staged: string,
     *     snapshots: list<array{id: int, at: int, reason: string}>,
     *     items: list<array{path: string, index: ?string, work: ?string, from?: string}>}|null null — git did not answer;
     *     `staged` — the print a commit is asked for with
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
        $told = ['branch' => '', 'head' => '', 'upstream' => '', 'ahead' => 0, 'behind' => 0, 'staged' => ''];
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
            if (preg_match('/^# index ([0-9a-f]{64})$/D', $value, $m) === 1) {
                $told['staged'] = $m[1];
                continue;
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
     * against HEAD, `head` — the working folder against HEAD, a number — against that snapshot, a hash — against that
     * commit, or that commit against the commit `$revision`, `parent` — what the commit `$revision` changed. `$from` — the name the file had on the old side: it counts
     * only while git takes the two for one file. A path that means more than the file asked for, a folder first of all, is
     * no file: what lies in it was not judged as a place of secrets.
     *
     * spec: brief/client-app.md#места-секретов-в-обозревателе
     */
    public static function diff(string $repo, string $path, string $base, string $revision = '', string $from = ''): string {
        $against = match ($base) {
            'index' => '',
            'staged' => '--cached "$head"',
            'head' => '"$head"',
            'parent' => '"$p" "$c"',
            default => self::snapshot($base) !== null ? '' : ($revision === '' ? '"$c"' : '"$b" "$c"'),
        };
        $prepare = self::snapshot($base) === null ? '' : 'ref=' . self::SNAPSHOTS . $base . '; g rev-parse -q --verify "$ref" >/dev/null || exit 4; t=$(mktemp -d) || exit 4; '
            . 'trap \'rm -rf -- "$t"\' EXIT; export GIT_INDEX_FILE=$t/index; g read-tree "$ref" || exit 4' . "\n";
        if ($base === 'parent' || str_contains($against, '$c')) {
            $prepare = self::asked($revision === '' ? $base : $revision);
        }
        if (str_contains($against, '$b')) {
            $prepare .= 'b=$(g rev-parse -q --verify ' . self::word($base . '^{commit}') . ") || exit 4\n";
        }
        return self::prelude() . 'enter ' . self::word($repo) . " || exit 3\n" . $prepare
            // before the first commit everything is new: the empty tree stands for HEAD
            . "head=\$(g rev-parse -q --verify HEAD) || head=\$(g hash-object -t tree /dev/null)\n"
            . 'd() { timeout ' . self::SECONDS . ' git ' . implode(' ', array_map(static fn(string $s): string => "-c '$s'", self::SETTINGS))
            . ' diff ' . self::PLAIN . ' ' . ($from === '' ? '--no-renames' : '-M -l400') . ' --no-relative --submodule=short --ignore-submodules=dirty --src-prefix=a/ --dst-prefix=b/ -U3 --inter-hunk-context=0 "$@" '
            . $against . ' -- "${f[@]}" ' . self::word($path) . " 2>/dev/null; }\n"
            . 'f=(' . ($from === '' ? '' : self::word($from)) . "); n=0\n"
            . 'while IFS= read -r -d \'\' x; do [ "$x" = ' . self::word($path) . ' ]' . ($from === '' ? '' : ' || [ "$x" = ' . self::word($from) . ' ]') . " || exit 4; n=\$((n + 1)); done < <(d --name-only -z)\n"
            . "[ \$n -le 1 ] || f=()\n"
            . 'd | head -c ' . (self::TEXT_MAX + 1);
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

    /** `$c` — a commit by its hash, `$p` — its first parent, or nothing before the first one. */
    private static function asked(string $hash): string {
        return 'c=$(g rev-parse -q --verify ' . self::word($hash . '^{commit}') . ") || exit 4\n"
            . "p=\$(g rev-parse -q --verify \"\$c^1\") || p=\$(g hash-object -t tree /dev/null)\n";
    }

    /**
     * A page of commits from HEAD down, the newest first. `$from` — the hash the first page began with: a commit made since
     * then moves nothing; `$path` — only those that changed it, a file with the names it had before; `$query` — a part of
     * the message or of the author (`$by`), or the beginning of a hash. git skips by the commits it walks, not by those it
     * shows, and may skip the change of the name itself: under a path the list is told from its beginning and `toldLog`
     * leaves out the first ones. `$all` — down from every branch and tag; `$without` — not what this commit has behind it.
     *
     * spec: brief/client-app.md#панель-истории
     */
    public static function log(string $repo, string $path, string $from, int $skip, string $query, string $by, bool $all = false, string $without = ''): string {
        $git = 'timeout ' . self::SECONDS . ' git ' . implode(' ', array_map(static fn(string $s): string => "-c '$s'", self::SETTINGS));
        $only = $query === '' ? '' : ' -i --fixed-strings ' . self::word(($by === 'author' ? '--author=' : '--grep=') . $query);
        return self::prelude() . 'enter ' . self::word($repo) . " || exit 3\n"
            . 'f=$(g rev-parse -q --verify ' . self::word(($from === '' ? 'HEAD' : $from) . '^{commit}') . ') || ' . ($from === '' ? "{ printf 'from\\0end0\\0'; exit 0; }" : 'exit 4') . "\n"
            . "printf 'from%s\\0' \"\$f\"; s=(\"\$f\" " . ($path === '' ? "--skip=$skip -n " . (self::PAGE + 1) : '-n ' . ($skip + self::PAGE + 1)) . "$only); n=()\n"
            . ($all ? "s+=(HEAD --branches --remotes --tags)\n" : '')
            . ($without === '' ? '' : 'w=$(g rev-parse -q --verify ' . self::word($without . '^{commit}') . ") || exit 4; s+=(\"^\$w\")\n")
            // a commit asked for by its hash is found whatever else the list is of
            . (preg_match('/^[0-9a-f]{7,64}$/D', $query) === 1 ? 'c=$(g rev-parse -q --verify ' . self::word($query . '^{commit}') . " 2>/dev/null) && s=(" . ($path === '' ? "\"\$c\" -n 1 --skip=$skip" : '"$c^!"') . ")\n" : '')
            . ($path === '' ? '' : '[ -d ' . self::word($path) . " ] || n=(--follow --name-only)\n")
            . $git . ' log -z --format=' . self::word(self::FIELDS) . ' ' . self::MARKS . ' ' . self::PLAIN . ' "${s[@]}" "${n[@]}"' . ($path === '' ? '' : ' -- ' . self::word($path))
            . " 2>/dev/null | head -c 4000000; printf 'end%s\\0' \"\${PIPESTATUS[0]}\"";
    }

    /**
     * @param int $before how many of the first ones were told already
     * @return array{from: string, more: bool, late: bool, items: list<array{hash: string, parents: list<string>, author: string, mail: string, at: int,
     *     refs: list<array{kind: 'head'|'branch'|'remote'|'tag', name: string}>, subject: string, path?: string}>}|null `late` — git did not get to the end;
     *     null — it did not answer
     */
    public static function toldLog(string $out, int $before = 0): ?array {
        $values = explode("\0", $out);
        $from = substr(array_shift($values), 4);
        $items = [];
        /** @var array<int, string> $paths */
        $paths = [];
        $code = null;
        while (($value = array_shift($values)) !== null) {
            if (preg_match('/^end(\d+)$/D', $value, $m) === 1) {
                $code = (int) $m[1];
                break;
            }
            if (str_starts_with($value, "\n")) {
                $path = substr($value, 1);
                if (self::shown($path)) {
                    $paths[count($items) - 1] ??= $path;
                }
                continue;
            }
            $one = self::told([$value, ...array_splice($values, 0, 6)]);
            if ($one !== null) {
                $items[] = $one;
            }
        }
        // the time or the room ran out (141 — the pipe was closed on git): the last one may be told by half
        $late = $code === null || $code === 124 || $code === 141;
        if ($late) {
            array_pop($items);
        } elseif ($code !== 0) {
            return null;
        }
        $told = [];
        foreach (array_slice($items, $before, self::PAGE, true) as $i => $one) {
            $told[] = isset($paths[$i]) ? $one + ['path' => $paths[$i]] : $one;
        }
        return ['from' => $from, 'more' => $late || count($items) > $before + self::PAGE, 'late' => $late, 'items' => $told];
    }

    /** One commit: what is told of it in the list, its message, the files it changed against its first parent. */
    public static function show(string $repo, string $hash): string {
        $git = 'timeout ' . self::SECONDS . ' git ' . implode(' ', array_map(static fn(string $s): string => "-c '$s'", self::SETTINGS));
        return self::prelude() . 'enter ' . self::word($repo) . " || exit 3\n" . self::asked($hash)
            . 'g log -z -n 1 --no-walk --format=' . self::word(self::FIELDS) . ' ' . self::MARKS . " \"\$c\"\n"
            . 'g log -n 1 --no-walk --format=%B --no-mailmap "$c" | head -c ' . (self::MESSAGE_MAX + 1) . "; printf '\\0'\n"
            . $git . ' diff-tree -r -z -M -l400 --raw --numstat --no-commit-id ' . self::PLAIN . ' --ignore-submodules=dirty "$p" "$c" 2>/dev/null | head -c 4000000';
    }

    /**
     * @return array{hash: string, parents: list<string>, author: string, mail: string, at: int, refs: list<array{kind: 'head'|'branch'|'remote'|'tag', name: string}>,
     *     subject: string, message: string, cut: bool, more: bool, files: list<array{path: string, state: string, from?: string, added: ?int, removed: ?int}>}|null
     */
    public static function toldCommit(string $out): ?array {
        $values = explode("\0", $out);
        $one = self::told(array_splice($values, 0, 7));
        if ($one === null) {
            return null;
        }
        $message = (string) array_shift($values);
        return $one + [
            'message' => trim((string) preg_replace('/[^\P{C}\n\t]+/u', '', mb_scrub(substr($message, 0, self::MESSAGE_MAX)))),
            'cut' => strlen($message) > self::MESSAGE_MAX,
        ] + self::toldFiles($values, strlen($out) > 4_000_000);
    }

    /**
     * @param list<string> $values what `diff-tree` printed
     * @return array{more: bool, files: list<array{path: string, state: string, from?: string, added: ?int, removed: ?int}>}
     */
    private static function toldFiles(array $values, bool $cut): array {
        $files = [];
        $counts = [];
        while (($value = array_shift($values)) !== null) {
            if (preg_match('/^:\d+ \d+ [0-9a-f]+ [0-9a-f]+ ([A-Z])\d*$/D', $value, $m) === 1) {
                $from = $m[1] === 'R' || $m[1] === 'C' ? (string) array_shift($values) : '';
                $path = (string) array_shift($values);
                if (self::shown($path)) {
                    $files[] = ['path' => $path, 'state' => self::state($m[1]) ?? 'modified'] + ($from !== '' && self::shown($from) ? ['from' => $from] : []);
                }
            } elseif (preg_match('/^(\d+|-)\t(\d+|-)\t(.*)$/sD', $value, $m) === 1) {
                if ($m[3] === '') {
                    array_shift($values);
                    $m[3] = (string) array_shift($values);
                }
                $counts[$m[3]] = [$m[1] === '-' ? null : (int) $m[1], $m[2] === '-' ? null : (int) $m[2]];
            }
        }
        return [
            'more' => $cut || count($files) > self::FILES_MAX,
            'files' => array_map(static fn(array $f): array => $f + ['added' => $counts[$f['path']][0] ?? null, 'removed' => $counts[$f['path']][1] ?? null], array_slice($files, 0, self::FILES_MAX)),
        ];
    }

    /**
     * @param list<string> $values as FIELDS
     * @return array{hash: string, parents: list<string>, author: string, mail: string, at: int, refs: list<array{kind: 'head'|'branch'|'remote'|'tag', name: string}>, subject: string}|null
     */
    private static function told(array $values): ?array {
        if (count($values) !== 7 || $values[0] === 'HEAD' || !self::commit($values[0])) {
            return null;
        }
        $refs = [];
        foreach (explode(', ', $values[5]) as $ref) {
            $head = str_starts_with($ref, 'HEAD -> ');
            $name = preg_replace('/^(?:HEAD -> |tag: )/', '', $ref) ?? '';
            foreach (['refs/heads/' => 'branch', 'refs/tags/' => 'tag', 'refs/remotes/' => 'remote'] as $under => $kind) {
                if (str_starts_with($name, $under) && count($refs) < 20) {
                    $refs[] = ['kind' => $head ? 'head' : $kind, 'name' => self::line(substr($name, strlen($under)), 200)];
                }
            }
        }
        return [
            'hash' => $values[0], 'parents' => array_slice(array_values(array_filter(explode(' ', $values[1]), self::commit(...))), 0, self::PARENTS_MAX),
            'author' => self::line($values[2], 200), 'mail' => self::line($values[3], 200), 'at' => max(0, min(self::TIME_MAX, (int) $values[4])), 'refs' => $refs, 'subject' => self::line($values[6], 300),
        ];
    }

    /**
     * Branches and tags, the latest first. A name is only shown: what is asked for next is a hash. A tag stands for its
     * commit.
     *
     * spec: brief/client-app.md#ветки-и-сравнение
     */
    public static function branches(string $repo): string {
        return self::prelude() . 'enter ' . self::word($repo) . " || exit 3\n"
            . "g for-each-ref --sort=-creatordate --count=" . (self::BRANCHES_MAX + 1)
            . " --format='%(refname)%00%(if)%(*objectname)%(then)%(*objectname)%00%(*objecttype)%00%(*committerdate:unix)%00%(*contents:subject)%(else)%(objectname)%00%(objecttype)%00%(committerdate:unix)%00%(contents:subject)%(end)%00%(HEAD)%00'"
            . " refs/heads refs/remotes refs/tags 2>/dev/null | head -c 1000000; printf 'end%s\\0' \"\${PIPESTATUS[0]}\"";
    }

    /** @return array{more: bool, items: list<array{kind: 'branch'|'remote'|'tag', name: string, hash: string, at: int, subject: string, head: bool}>}|null */
    public static function toldBranches(string $out): ?array {
        $items = [];
        $code = null;
        $count = 0;
        $values = explode("\0", $out);
        for ($i = 0; $i < count($values); $i += 6) {
            $name = ltrim($values[$i], "\n");
            if (preg_match('/^end(\d+)$/D', $name, $m) === 1) {
                $code = (int) $m[1];
                break;
            }
            $count++;
            foreach (['refs/heads/' => 'branch', 'refs/remotes/' => 'remote', 'refs/tags/' => 'tag'] as $under => $kind) {
                // origin/HEAD is another name of a branch that is told itself
                if (str_starts_with($name, $under) && ($values[$i + 2] ?? '') === 'commit' && isset($values[$i + 5]) && self::commit($values[$i + 1]) && !($kind === 'remote' && str_ends_with($name, '/HEAD'))) {
                    $items[] = [
                        'kind' => $kind, 'name' => self::line(substr($name, strlen($under)), 200), 'hash' => $values[$i + 1],
                        'at' => max(0, min(self::TIME_MAX, (int) $values[$i + 3])), 'subject' => self::line($values[$i + 4], 200), 'head' => $values[$i + 5] === '*',
                    ];
                }
            }
        }
        $cut = $code === null || $code === 141 || $code === 124;
        return $cut || $code === 0 ? ['more' => $cut || $count > self::BRANCHES_MAX, 'items' => array_slice($items, 0, self::BRANCHES_MAX)] : null;
    }

    /** What came to `$to` since it went its own way from `$from`: the commit both have, how many each has alone, the files. */
    public static function compare(string $repo, string $from, string $to): string {
        $git = 'timeout ' . self::SECONDS . ' git ' . implode(' ', array_map(static fn(string $s): string => "-c '$s'", self::SETTINGS));
        return self::prelude() . 'enter ' . self::word($repo) . " || exit 3\n"
            . 'a=$(g rev-parse -q --verify ' . self::word($from . '^{commit}') . ') && c=$(g rev-parse -q --verify ' . self::word($to . '^{commit}') . ") || exit 4\n"
            . "p=\$(limit='timeout " . self::SECONDS . "'; g merge-base \"\$a\" \"\$c\" 2>/dev/null) || [ \$? = 1 ] || exit 4\n"
            . "printf '%s\\0%s\\0' \"\$p\" \"\$(limit='timeout " . self::SECONDS . "'; g rev-list --left-right --count \"\$a...\$c\" 2>/dev/null)\"\n"
            . $git . ' diff-tree -r -z -M -l400 --raw --numstat --no-commit-id ' . self::PLAIN . ' --ignore-submodules=dirty "${p:-$a}" "$c" 2>/dev/null | head -c 4000000';
    }

    /** @return array{base: ?string, ahead: ?int, behind: ?int, more: bool, files: list<array{path: string, state: string, from?: string, added: ?int, removed: ?int}>}|null `base` null — they have no commit in common */
    public static function toldCompare(string $out): ?array {
        $values = explode("\0", $out);
        [$base, $counts] = [$values[0], $values[1] ?? ''];
        if ($base !== '' && !self::commit($base)) {
            return null;
        }
        $known = preg_match('/^(\d+)\t(\d+)$/D', $counts, $m) === 1;
        return ['base' => $base === '' ? null : $base, 'ahead' => $known ? (int) $m[2] : null, 'behind' => $known ? (int) $m[1] : null] + self::toldFiles(array_slice($values, 2), strlen($out) > 4_000_000);
    }

    /**
     * Who wrote each line of a file as it lies in the working folder. A list of commits to pass over and a list of names
     * may be files anywhere: both settings are off.
     *
     * spec: brief/client-app.md#авторы-строк
     */
    public static function blame(string $repo, string $path): string {
        $git = 'timeout ' . self::SECONDS . ' git ' . implode(' ', array_map(static fn(string $s): string => "-c '$s'", [...self::SETTINGS, 'blame.ignoreRevsFile=', 'mailmap.file=/dev/null', 'mailmap.blob=']));
        $file = self::word($path);
        return self::prelude() . 'enter ' . self::word($repo) . " || exit 3\n"
            . "[ -f $file ] && [ ! -L $file ] && [ \"\$(realpath -- $file)\" = \"\$(pwd -P)/\"$file ] && [ \"\$(stat -c %s -- $file)\" -le " . self::TEXT_MAX . " ] || exit 4\n"
            . "g ls-files --error-unmatch -- $file >/dev/null 2>&1 || exit 4\n"
            . $git . " blame --incremental --no-textconv -- $file 2>/dev/null | head -c 4000000; printf 'end%s\\n' \"\${PIPESTATUS[0]}\"";
    }

    /**
     * @return array{late: bool, commits: list<array{hash: string, author: string, mail: string, at: int, subject: string}>, lines: list<array{int, int, int}>}|null
     *         a run of lines: the first one from 1, how many, which commit; -1 — it is not in a commit yet
     */
    public static function toldBlame(string $out): ?array {
        /** @var array<int, array{hash: string, author: string, mail: string, at: int, subject: string}> $commits */
        $commits = [];
        /** @var array<string, int> $known */
        $known = [];
        $lines = [];
        $code = null;
        $hash = '';
        foreach (explode("\n", $out) as $row) {
            if (preg_match('/^end(\d+)$/D', $row, $m) === 1) {
                $code = (int) $m[1];
                break;
            }
            if (preg_match('/^([0-9a-f]{40}|[0-9a-f]{64}) \d+ ([1-9]\d{0,8}) ([1-9]\d{0,8})$/D', $row, $m) === 1) {
                $hash = $m[1];
                $new = trim($hash, '0') === '';
                if (!$new && !isset($known[$hash])) {
                    $known[$hash] = count($commits);
                    $commits[] = ['hash' => $hash, 'author' => '', 'mail' => '', 'at' => 0, 'subject' => ''];
                }
                $lines[] = [(int) $m[2], (int) $m[3], $new ? -1 : $known[$hash]];
                continue;
            }
            [$word, $text] = explode(' ', $row, 2) + [1 => ''];
            $at = $known[$hash] ?? null;
            if ($at === null) {
                continue;
            }
            $commits[$at] = match ($word) {
                'author' => array_merge($commits[$at], ['author' => self::line($text, 200)]),
                'author-mail' => array_merge($commits[$at], ['mail' => self::line(trim($text, '<>'), 200)]),
                'author-time' => array_merge($commits[$at], ['at' => max(0, min(self::TIME_MAX, (int) $text))]),
                'summary' => array_merge($commits[$at], ['subject' => self::line($text, 300)]),
                default => $commits[$at],
            };
        }
        $late = $code === null || $code === 124 || $code === 141;
        if (!$late && $code !== 0) {
            return null;
        }
        $late = $late || count($lines) > self::RUNS_MAX;
        $lines = array_slice($lines, 0, self::RUNS_MAX);
        sort($lines);
        return ['late' => $late, 'commits' => array_values($commits), 'lines' => $lines];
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
