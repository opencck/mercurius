<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Sandbox;

/**
 * What a person does to a repository from the client app: the fixed set, and what git answers taken apart. There is no
 * free line of arguments. The repository is as untrusted as in a read (`GitReading`): no hook, filter or signature
 * starts. A file with a filter (LFS) is refused: without the filter another content would go into the commit, with it a
 * program would start — such work goes through the agent.
 *
 * What talks to a remote repository does it from a clean bare folder that borrows the objects of the asked one: git that
 * holds the access never reads the settings of the repository, so no proxy, address or program in them reaches it.
 *
 * spec: brief/client-app.md#действия-git-и-удалённые-репозитории
 * ref: references/hermes-agent/apps/desktop/electron/git-review-ops.ts@e96221fa:L475-L549 — stage, unstage, revert and
 *      commit for a person; отступление: пустой индекс не означает «закоммитить всё», `push` — отдельное действие с вопросом
 */
final class GitDeed {
    public const DONE = 'done';
    /** there is nothing to do */
    public const NOTHING = 'nothing';
    /** the branches went apart: a merge is made by the agent */
    public const DIVERGED = 'diverged';
    /** the other side has commits this one does not */
    public const REJECTED = 'rejected';
    /** the address did not let in */
    public const DENIED = 'denied';
    /** another git works in the repository */
    public const BUSY = 'busy';
    /** files with a filter */
    public const FILTERS = 'filters';
    /** it is not what was shown any more */
    public const CHANGED = 'changed';
    /** what is there now could not be kept: nothing was taken back */
    public const UNKEPT = 'unkept';
    /** nobody said whose name stands in a commit */
    public const AUTHOR = 'author';
    public const FAILED = 'failed';

    /** bytes of paths in one command: an argument of a process has a bound */
    public const PATHS_BYTES = 60_000;
    public const MESSAGE_MAX = 16_384;
    /** the access of one command: a header for the address, or a command of ssh with its passphrase */
    public const AUTH = 'MERCURIUS_GIT_AUTH';
    public const AUTH_FOR = 'MERCURIUS_GIT_AUTH_FOR';
    public const SSH = 'MERCURIUS_GIT_SSH';
    private const TEXT_MAX = 2000;
    private const NET_SECONDS = 110;
    /** seconds a deed has before git is asked to stop: killed, it would leave its lock and half a folder behind */
    private const DEED_SECONDS = 75;
    private const EXCHANGE_SECONDS = 145;
    /** ssh with a key asks for nothing else: the passphrase would answer any question, that of the other side too */
    public const KEY_ONLY = '-o PreferredAuthentications=publickey -o PasswordAuthentication=no -o KbdInteractiveAuthentication=no';

    /** @param list<string> $paths files, each one asked for by itself */
    public static function stage(string $repo, array $paths): string {
        return self::start($repo) . self::files($paths) . <<<'SH'
            unfiltered "${f[@]}"; a=(); r=()
            for p in "${f[@]}"; do
              # a folder where a file was, or no folder where one was: what is there now was not asked for
              if through "$p" || { [ -d "$p" ] && [ ! -L "$p" ] && [ ! -e "$p/.git" ]; }; then r+=("$p"); else a+=("$p"); fi
            done
            [ ${#r[@]} = 0 ] || ch rm -q -f --cached --ignore-unmatch -- "${r[@]}" 2>&1 || exit 1
            [ ${#a[@]} = 0 ] || ch add -A -- "${a[@]}" 2>&1 || exit 1
            SH;
    }

    /** @param list<string> $paths */
    public static function unstage(string $repo, array $paths): string {
        return self::start($repo) . self::files($paths) . <<<'SH'
            if g rev-parse -q --verify HEAD >/dev/null; then ch reset -q HEAD -- "${f[@]}" 2>&1 || exit 1
            else ch rm -q -f --cached --ignore-unmatch -- "${f[@]}" 2>&1 || exit 1; fi
            SH;
    }

    /**
     * Files as they are in the index (`index`) or in the last commit (`head`). A file the commit does not have only leaves
     * the index. git makes way for a file by whatever it takes: a folder with something in it, or a file where a folder was,
     * was not asked for and stops it. `$before` — the commands that keep what is there now; without them done nothing is restored.
     *
     * @param list<string> $paths
     */
    public static function restore(string $repo, array $paths, bool $head, string $before): string {
        return self::start($repo) . self::files($paths) . <<<'SH'
            unfiltered "${f[@]}"
            for p in "${f[@]}"; do
              ! through "$p" || exit 9
              [ ! -d "$p" ] || [ -L "$p" ] || [ -e "$p/.git" ] || [ -z "$(ls -A -- "$p")" ] || exit 9
            done

            SH . $before . "\n" . ($head ? <<<'SH'
            g rev-parse -q --verify HEAD >/dev/null || exit 4
            a=(); r=()
            for p in "${f[@]}"; do if g cat-file -e "HEAD:$p" 2>/dev/null; then a+=("$p"); else r+=("$p"); fi; done
            [ ${#r[@]} = 0 ] || ch reset -q HEAD -- "${r[@]}" 2>&1 || exit 1
            [ ${#a[@]} = 0 ] || ch restore --source=HEAD --staged --worktree --no-recurse-submodules -- "${a[@]}" 2>&1 || exit 1
            SH : 'ch restore --worktree --no-recurse-submodules -- "${f[@]}" 2>&1 || exit 1');
    }

    /**
     * What is in the index becomes a commit of `$name`. The person saw: `$head` — the commit, '' — none yet; `$branch`, '' —
     * none; `$staged` — the print of the index.
     */
    public static function commit(string $repo, string $message, string $name, string $mail, string $head, string $branch, string $staged): string {
        $person = '';
        foreach (['AUTHOR', 'COMMITTER'] as $as) {
            $person .= sprintf('GIT_%s_NAME=%s GIT_%s_EMAIL=%s ', $as, GitReading::word($name), $as, GitReading::word($mail));
        }
        return self::start($repo) . 'h0=$(g rev-parse -q --verify HEAD); [ "$h0" = ' . GitReading::word($head) . ' ] && [ "$(g symbolic-ref -q --short HEAD)" = ' . GitReading::word($branch) . ' ] && [ "$(mark)" = ' . GitReading::word($staged) . " ] || exit 9\n"
            . '[ -e "$gd/MERGE_HEAD" ] || ! g diff --cached --quiet --no-ext-diff --no-textconv --ignore-submodules=dirty 2>/dev/null || exit 5' . "\n"
            . 'printf %s ' . GitReading::word($message) . ' | ' . $person . 'ch -c core.logAllRefUpdates=true commit -q --no-verify --no-gpg-sign --cleanup=whitespace -F - 2>&1 || exit 1';
    }

    /** The remote repositories: a name, an address and whether it pushes elsewhere, by NUL. */
    public static function remotes(string $repo): string {
        return self::start($repo) . <<<'SH'
            g remote | head -n 50 | while IFS= read -r n; do printf '%s\0%s\0' "$n" "$(g config --get "remote.$n.url" | head -c 2000)"; done
            SH;
    }

    /** Adds a remote repository or changes the address of one. */
    public static function point(string $repo, string $name, string $url): string {
        [$n, $u] = [GitReading::word($name), GitReading::word($url)];
        return self::start($repo) . "if g config --get-regexp " . GitReading::word('^remote\.' . preg_quote($name) . '\.') . " >/dev/null; then\n"
            . "g config --replace-all remote.$n.url $u 2>&1 && { g config --unset-all remote.$n.pushurl; true; } || exit 1\nelse g remote add -- $n $u 2>&1 || exit 1; fi";
    }

    public static function forget(string $repo, string $name): string {
        return self::start($repo) . 'g remote remove ' . GitReading::word($name) . ' 2>&1 || exit 1';
    }

    /** What the remote repository has, into `refs/remotes/<name>/`; `$merge` — and the current branch goes on to it. */
    public static function fetch(string $repo, string $name, string $url, bool $merge): string {
        $to = 'refs/remotes/' . $name . '/';
        return self::start($repo, self::EXCHANGE_SECONDS) . self::same($name, $url) . self::clean() . 'net fetch -q --no-tags --no-recurse-submodules --no-write-fetch-head ' . GitReading::word($url)
            . " '+refs/heads/*:refs/new/*' '+refs/tags/*:refs/newtags/*' > \"\$t/out\" 2>&1 || { head -c 4000 \"\$t/out\"; exit 1; }\n"
            . 'into() { GIT_ALLOW_PROTOCOL=file ch -c "url.$t/n.insteadOf=$t/n" fetch -q --no-tags --no-recurse-submodules --no-write-fetch-head "$@" 2>&1; }' . "\n"
            . 'into --prune "$t/n" ' . GitReading::word('+refs/new/*:' . $to . '*') . " || exit 1\n"
            // a tag that is here already stays as it is
            . "into \"\$t/n\" 'refs/newtags/*:refs/tags/*' >/dev/null\n"
            . ($merge ? 'b=$(g symbolic-ref -q --short HEAD) || exit 4; u=$(g config --get "branch.$b.merge"); u=${u#refs/heads/}; [ "$(g config --get "branch.$b.remote")" = ' . GitReading::word($name) . ' ] && [ -n "$u" ] || u=$b' . "\n"
                . 'to=$(g rev-parse -q --verify ' . GitReading::word($to) . '"$u^{commit}") || exit 4; at=$(g rev-parse -q --verify HEAD)' . "\n" . <<<'SH'
                    [ -n "$at" ] || at=$(g hash-object -t tree /dev/null)
                    if g rev-parse -q --verify HEAD >/dev/null; then
                      g merge-base --is-ancestor "$to" HEAD && exit 5
                      g merge-base --is-ancestor HEAD "$to" || exit 10
                    fi
                    plain "$to"
                    ch -c core.logAllRefUpdates=true merge -q --ff-only --no-overwrite-ignore --no-verify-signatures "$to" 2>&1 || exit 1
                    SH : '');
    }

    /**
     * The commit `$head` of the branch becomes the branch of the same name there; never by force. The commit and the
     * address are those the person saw.
     */
    public static function push(string $repo, string $name, string $url, string $branch, string $head): string {
        $ref = 'refs/heads/' . $branch;
        return self::start($repo, self::EXCHANGE_SECONDS) . self::same($name, $url) . '[ "$(g rev-parse -q --verify ' . GitReading::word($ref) . ')" = ' . GitReading::word($head) . " ] || exit 9\n"
            . 'plain ' . GitReading::word($head) . "\n" . self::clean()
            . 'net push -q --porcelain ' . GitReading::word($url) . ' ' . GitReading::word($head . ':' . $ref) . " > \"\$t/out\" 2>&1 || { head -c 4000 \"\$t/out\"; exit 1; }\n"
            . 'g update-ref ' . GitReading::word('refs/remotes/' . $name . '/' . $branch) . ' ' . GitReading::word($head) . "\n"
            . 'k=' . GitReading::word('branch.' . $branch) . '; [ -n "$(g config --get "$k.merge")" ] || { g config "$k.remote" ' . GitReading::word($name) . ' && g config "$k.merge" ' . GitReading::word($ref) . '; }; true';
    }

    /** What a command ended with; the text of git is for a failure the app has no word for. */
    public static function state(int $code, string $out): string {
        return match (true) {
            $code === 0 => self::DONE,
            $code === 5 => self::NOTHING,
            $code === 6 => self::FILTERS,
            $code === 8 => self::UNKEPT,
            $code === 9 => self::CHANGED,
            $code === 10 => self::DIVERGED,
            $code === 11 => self::AUTHOR,
            $code === 7, str_contains($out, "index.lock': File exists") => self::BUSY,
            preg_match('/\[rejected\]|non-fast-forward|\(fetch first\)/', $out) === 1 => self::REJECTED,
            preg_match('/Authentication failed|could not read (Username|Password)|Permission denied|terminal prompts disabled|requested URL returned error: (401|403)|Repository not found|repository .* not found/i', $out) === 1 => self::DENIED,
            default => self::FAILED,
        };
    }

    /** The last lines git printed, without the names of the temporary folder. */
    public static function text(string $out): string {
        $out = (string) preg_replace(['~/tmp/tmp\.\w+/n~', '/[^\P{C}\n\t]/u'], ['', ''], mb_scrub($out));
        return trim(mb_strcut($out, max(0, strlen($out) - self::TEXT_MAX)));
    }

    /**
     * @return list<array{name: string, url: string, usable: bool}> addresses without what lets in; `usable` — the app goes there
     */
    public static function toldRemotes(string $out): array {
        $items = [];
        foreach (array_chunk(explode("\0", $out), 2) as $pair) {
            if (count($pair) === 2 && self::name($pair[0])) {
                $items[] = ['name' => $pair[0], 'url' => self::shownUrl(trim($pair[1])), 'usable' => self::url($pair[1])];
            }
        }
        return $items;
    }

    /** A name of a remote repository the app takes. */
    public static function name(string $name): bool {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D', $name) === 1 && !str_contains($name, '..') && !str_ends_with($name, '.lock') && !str_ends_with($name, '.');
    }

    /** A name of a branch by the rules of git, without what a shell or a refspec could take for something else. */
    public static function branch(string $name): bool {
        return strlen($name) <= 200 && preg_match('/^[^\x00-\x20\x7f~^:?*\[\\\\-][^\x00-\x20\x7f~^:?*\[\\\\]*$/D', $name) === 1 && mb_check_encoding($name, 'UTF-8')
            && preg_match('~^/|(^|/)\.|\.\.|//|@\{|/$|\.$|\.lock(/|$)~', $name) !== 1 && $name !== '@' && $name !== 'HEAD';
    }

    /** `https://host/path`, `ssh://user@host/path` or `user@host:path`; nothing that lets in, no program, no file. */
    public static function url(string $url): bool {
        if (strlen($url) > 1000 || preg_match('/^[\x21-\x7e]+$/D', $url) !== 1) {
            return false;
        }
        $host = '[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?';
        return preg_match('~^https://' . $host . '(:\d{1,5})?/[^?#\\\\]+$~D', $url) === 1
            || preg_match('~^ssh://([A-Za-z0-9_][A-Za-z0-9._-]{0,63}@)?' . $host . '(:\d{1,5})?/[^?#\\\\]+$~D', $url) === 1
            || preg_match('~^[A-Za-z0-9_][A-Za-z0-9._-]{0,63}@' . $host . ':[^:\\\\-][^\\\\]*$~D', $url) === 1;
    }

    /** `https://host[:port]` or `ssh://host` the access to an address is kept by. */
    public static function origin(string $url): string {
        if (preg_match('~^https://([^/]+)~', $url, $m) === 1) {
            return 'https://' . strtolower($m[1]);
        }
        return preg_match('~^(?:ssh://)?(?:[^@/]+@)?([^:/]+)~', $url, $m) === 1 ? 'ssh://' . strtolower($m[1]) : '';
    }

    private static function shownUrl(string $url): string {
        return mb_substr((string) preg_replace(['~^([a-z][a-z0-9+.-]*://)[^/@]*@(?=.)~i', '/\p{C}/u'], ['$1', ''], str_starts_with(strtolower($url), 'ssh://') ? (string) preg_replace('~^(ssh://[^/:@]*):[^/@]*@~i', '$1@', $url) : mb_scrub($url)), 0, 1000);
    }

    /** @param list<string> $paths */
    private static function files(array $paths): string {
        return 'f=(' . implode(' ', array_map(GitReading::word(...), $paths)) . ")\n";
    }

    /** The address is the one that was shown: another may have written it since. */
    private static function same(string $name, string $url): string {
        return '[ "$(g config --get ' . GitReading::word('remote.' . $name . '.url') . ')" = ' . GitReading::word($url) . " ] || exit 9\n";
    }

    /**
     * Into the repository. What lets in is taken out of the environment first: git in the repository does not see it.
     * `ch` — git that changes something, with its time; `through <file>` — a link or a file stands where a folder was;
     * `unfiltered <file>…`, `plain <commit>` — end the command when a file, or anything in a commit, has a filter.
     */
    private static function start(string $repo, int $seconds = self::DEED_SECONDS): string {
        return sprintf("auth=\$%s for=\$%s ssh=\$%s pass=\$MERCURIUS_KEY_PASSPHRASE; unset %1\$s %2\$s %3\$s MERCURIUS_KEY_PASSPHRASE\n", self::AUTH, self::AUTH_FOR, self::SSH)
            . GitReading::prelude() . 'enter ' . GitReading::word($repo) . " || exit 3\nend=\$((SECONDS + $seconds))\n" . <<<'SH'
            ch() { local limit="timeout -s TERM $((end > SECONDS ? end - SECONDS : 1))"; g "$@"; }
            through() {
              local d=$1
              while [ "$d" != "${d%/*}" ]; do d=${d%/*}; [ -d "$d" ] && [ ! -L "$d" ] || { [ ! -e "$d" ] && [ ! -L "$d" ]; } || return 0; done
              return 1
            }
            [ ! -e "$gd/index.lock" ] || exit 7
            unfiltered() {
              local p a v
              while IFS= read -r -d '' p && IFS= read -r -d '' a && IFS= read -r -d '' v; do
                case "$v" in unspecified|unset) ;; *) exit 6;; esac
              done < <(g check-attr -z filter -- "$@" 2>/dev/null)
            }
            plain() {
              local p
              while IFS= read -r -d '' p; do
                case "/$p" in */.gitattributes) ;; *) continue;; esac
                ! g cat-file blob "$1:$p" 2>/dev/null | grep -q 'filter=' || exit 6
              done < <(g ls-tree -r -z --name-only "$1" 2>/dev/null)
            }

            SH;
    }

    /** `net` — git in a clean folder with the objects of the repository, by the access of this one command. */
    private static function clean(): string {
        return sprintf(<<<'SH'
            t=$(mktemp -d) || exit 1; trap 'rm -rf -- "$t"' EXIT
            c=$(realpath -- "$(g rev-parse --path-format=absolute --git-common-dir)") || exit 1
            g init -q --bare --template= --object-format="$(g rev-parse --show-object-format)" "$t/n" && mkdir -p "$t/n/objects/info" && printf '%%s/objects\n' "$c" > "$t/n/objects/info/alternates" || exit 1
            [ ! -f "$c/shallow" ] || cp -- "$c/shallow" "$t/n/shallow"
            g for-each-ref --format='%%(objectname)' refs/heads refs/remotes refs/tags | sort -u | head -n 2000 | sed 's|.*|create refs/old/& &|' | g --git-dir="$t/n" update-ref --stdin 2>/dev/null
            net() (
              cd -- "$t/n" || exit 1
              n=0
              if [ -n "$auth" ]; then export GIT_CONFIG_KEY_0="http.$for/.extraheader" GIT_CONFIG_VALUE_0="Authorization: basic $auth"; n=1; fi
              export GIT_CONFIG_COUNT=$n GIT_ALLOW_PROTOCOL=https:ssh GIT_SSH_COMMAND="${ssh:-ssh -o BatchMode=yes -o StrictHostKeyChecking=accept-new}"
              if [ -n "$pass" ]; then export MERCURIUS_KEY_PASSPHRASE="$pass"; fi
              timeout %d git -c credential.helper= -c core.askPass= -c http.followRedirects=false -c http.lowSpeedLimit=100 -c http.lowSpeedTime=30 -c gc.auto=0 -c maintenance.auto=false --git-dir=. "$@"
            )

            SH, self::NET_SECONDS);
    }
}
