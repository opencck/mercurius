<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Sandbox;

use Amp\Cancellation;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Sandbox\Workspace;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Snapshots of the repositories of a working folder, taken as its user before the first change of a run: a hidden ref in
 * the repository itself with the tree of the working folder, made through an index of its own. Branches, the index and
 * the files stay as they are, and an ordinary push does not take it. Listed, compared and restored by the checkpoint
 * tool. A project's folder without any repository gets one first; elsewhere a folder without git has no snapshots.
 *
 * spec: brief/scheduler.md#снимки-в-настоящем-репозитории
 * ref: references/hermes-agent/tools/checkpoint_manager.py@e96221fa:L1-L48 — a snapshot once per turn before
 *      file-mutating operations, rollback; отступление: не теневое хранилище, а скрытая ссылка в настоящем репозитории
 * ref: references/hermes-agent/tools/checkpoint_manager.py@e96221fa:L100-L170 (DEFAULT_EXCLUDES) — what is left out
 */
final class Checkpoints {
    /** What does not go into a snapshot unless the repository keeps it itself. */
    private const EXCLUDES = [
        '.checkpoints/', '.mercurius/results/', 'inbox/', '.media/', 'node_modules/', 'vendor/', 'dist/', 'build/', 'target/', 'out/', '.next/', '.nuxt/',
        '__pycache__/', '*.pyc', '*.pyo', '.cache/', '.pytest_cache/', '.mypy_cache/', '.ruff_cache/', '.local/', '.npm/',
        '.venv/', 'venv/', '.hg/', '.svn/',
        '*.so', '*.so.*', '*.dylib', '*.dll', '*.o', '*.a', '*.jar', '*.class', '*.exe', '*.obj',
        '*.iso', '*.mp4', '*.mov', '*.mkv', '*.webm', '*.zip', '*.tar', '*.gz', '*.tgz', '*.7z', '*.rar',
        '.env', '.env.*', '.ssh/', '.gnupg/', '.aws/', '.netrc', '.git-credentials', '.DS_Store', 'Thumbs.db', '*.log',
    ];
    /**
     * A new file above this is not part of a snapshot; a repository the application made itself is cleaned of what no
     * snapshot holds once it is above the cap.
     *
     * ref: references/hermes-agent/tools/checkpoint_manager.py@e96221fa:L909-L929 (max_file_size_mb = 10,
     *      max_total_size_mb = 500) — the same two limits
     */
    public const MAX_FILE_KB = 10 * 1024;
    public const MAX_STORE_KB = 500 * 1024;
    private const SECONDS = 60;
    /**
     * Snapshots kept in a repository; older ones go after a new one is taken.
     *
     * ref: references/hermes-agent/tools/checkpoint_manager.py@e96221fa:L909-L927 (max_snapshots = 20)
     */
    public const KEEP = 20;
    /** repositories of one folder that are snapshotted, the nearest to its root first */
    private const REPOS = 10;
    /** runs remembered as snapshotted, the oldest forgotten first */
    private const REMEMBER = 500;

    /** @var array<int, true> */
    private array $taken = [];

    public function __construct(
        private readonly Sandbox $sandbox,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /** A snapshot before the first change of the run; later calls of the same run do nothing. Never throws. */
    public function ensure(int $holder, SandboxLimits $limits, int $runId, Cancellation $cancellation): void {
        if (isset($this->taken[$runId])) {
            return;
        }
        $this->taken[$runId] = true;
        if (count($this->taken) > self::REMEMBER) {
            unset($this->taken[array_key_first($this->taken)]);
        }
        try {
            $this->take($holder, $limits, 'before run ' . $runId, $cancellation);
        } catch (Throwable $e) {
            $this->logger->notice('Checkpoint was not taken', ['run' => $runId, 'error' => $e::class]);
        }
    }

    /** Snapshots every repository of the folder; stdout has a line `<number> <repository>` for each. */
    public function take(int $holder, SandboxLimits $limits, string $reason, Cancellation $cancellation): CommandOutcome {
        $make = Workspace::isProject($holder) ? '[ -n "$repos" ] || [ -e ' . GitReading::NONE . ' ] || { ( ' . FolderGit::made() . " ) >/dev/null 2>&1 && repos=.; }\n" : '';
        return $this->exec(
            $holder,
            $limits,
            self::snap() . 'repos=$(' . GitReading::walk(!Workspace::isProject($holder)) . ' | head -z -n ' . self::REPOS . " | tr '\\0' '\\n' | sed 's|^\$|.|')\n" . $make
            . 'printf \'%s\n\' "$repos" | while IFS= read -r p; do [ -n "$p" ] && ( enter "$p" && n=$(snap ' . GitReading::word(self::reason($reason)) . ') && printf \'%s %s\n\' "$n" "$p" ); done; true',
            $cancellation,
        );
    }

    /** The snapshots of every repository: a line `repo: <path>` and under it `<number> <time> <reason>`, newest first. */
    public function list(int $holder, SandboxLimits $limits, Cancellation $cancellation): CommandOutcome {
        return $this->exec(
            $holder,
            $limits,
            GitReading::walk(!Workspace::isProject($holder)) . ' | head -z -n ' . self::REPOS . ' | while IFS= read -r -d \'\' p; do ( enter "$p" || exit; l=$(g for-each-ref --format=\'%(refname:lstrip=3) %(creatordate:iso) %(contents:subject)\' '
            . GitReading::SNAPSHOTS . ' | sort -rn | head -n ' . self::KEEP . '); [ -n "$l" ] && printf \'repo: %s\n%s\n\' "${p:-.}" "$l" ); done; true',
            $cancellation,
        );
    }

    /** What the working folder of a repository has other than in a snapshot. */
    public function diff(int $holder, SandboxLimits $limits, string $repo, int $id, Cancellation $cancellation): CommandOutcome {
        return $this->exec(
            $holder,
            $limits,
            self::snap() . self::at($repo, $id) . 'now=$(tree) || exit 4; g diff-tree -r --stat --no-renames --no-ext-diff --no-textconv "$ref" "$now" | tail -n 50',
            $cancellation,
        );
    }

    /**
     * Takes what is there now first, so the restore itself can be undone; then the files of the snapshot. The index of
     * the repository is not touched, and a file the snapshot does not have stays.
     */
    public function restore(int $holder, SandboxLimits $limits, string $repo, int $id, ?string $path, Cancellation $cancellation): CommandOutcome {
        return $this->exec(
            $holder,
            $limits,
            self::snap() . self::at($repo, $id) . 'c=$(g rev-parse "$ref"); snap ' . GitReading::word('before restore of ' . $id) . ' >/dev/null || exit 4; '
            . 'g restore --overlay --worktree --no-recurse-submodules --source="$c" -- ' . GitReading::word($path ?? '.') . ' 2>&1',
            $cancellation,
        );
    }

    /** The commands that keep the entered repository as it is now, or end with 8: for a deed that takes something back. */
    public static function before(string $reason): string {
        return self::snap() . 'snap ' . GitReading::word(self::reason($reason)) . ' >/dev/null || exit 8';
    }

    /** A path inside a repository: relative, without `..`, not the git folder. */
    public static function validPath(string $path): bool {
        return $path !== '' && !str_starts_with($path, '/') && !str_contains($path, '\\') && !str_contains($path, "\0")
            && array_intersect(['..', '.git'], explode('/', strtolower($path))) === [];
    }

    private static function reason(string $reason): string {
        return (string) preg_replace('~[^\w .:-]~u', '', $reason);
    }

    /** Goes into a repository and names a snapshot of it: `$ref`. */
    private static function at(string $repo, int $id): string {
        return 'enter ' . GitReading::word($repo) . ' || { echo "no such repository"; exit 3; }; ref=' . GitReading::SNAPSHOTS . $id
            . '; g rev-parse -q --verify "$ref" >/dev/null || { echo "no such snapshot"; exit 3; }' . "\n";
    }

    /**
     * `tree` — the tree of the working folder, written through a copy of the index: the time marks in it spare reading what
     * has not changed. `snap <reason>` — a snapshot of it, its number printed; a tree like the last one makes none.
     */
    public static function snap(): string {
        $excludes = implode("\n", self::EXCLUDES);
        $refs = GitReading::SNAPSHOTS;
        $keep = self::KEEP;
        $file = self::MAX_FILE_KB;
        $store = self::MAX_STORE_KB;
        $created = GitReading::CREATED;
        return <<<SH
            tree() (
              t=\$(mktemp -d) || exit 1; trap 'rm -rf -- "\$t"' EXIT
              [ -f "\$gd/index" ] && { cp -p -- "\$gd/index" "\$t/index" || exit 1; }
              {
                cat <<'LIST'
            {$excludes}
            LIST
                # a new file too big, and a repository inside: git would write the first and refuse the second without a commit
                find . -mindepth 1 \\( -name .git -o -name node_modules \\) -prune -o -type f -size +{$file}k ! -name \$'*\\n*' -printf '/%P\\n' 2>/dev/null | sed 's/[][*?\\\\]/\\\\&/g'
                find . \\( -path ./.git -o -name node_modules \\) -prune -o -name .git ! -path \$'*\\n*' -printf '/%h/\\n' -prune 2>/dev/null | sed -e 's|^/\\./|/|' -e 's/[][*?\\\\]/\\\\&/g'
              } > "\$t/exclude"
              export GIT_INDEX_FILE=\$t/index
              g -c core.excludesFile="\$t/exclude" add -A --ignore-errors . >/dev/null 2>&1
              g write-tree 2>/dev/null
            )
            numbers() { g for-each-ref --format='%(refname:lstrip=3)' {$refs} | grep -xE '[1-9][0-9]{0,8}' | sort -n; }
            snap() {
              local new last n c old
              new=\$(tree) && [ -n "\$new" ] || return 1
              last=\$(numbers | tail -n 1)
              if [ -n "\$last" ] && [ "\$(g rev-parse "{$refs}\$last^{tree}")" = "\$new" ]; then echo "\$last"; return 0; fi
              n=\$((\${last:-0} + 1))
              c=\$(GIT_AUTHOR_NAME=mercurius GIT_AUTHOR_EMAIL=checkpoint@mercurius GIT_COMMITTER_NAME=mercurius GIT_COMMITTER_EMAIL=checkpoint@mercurius g commit-tree "\$new" -m "\$1") || return 1
              g update-ref "{$refs}\$n" "\$c" '' || return 1
              for old in \$(numbers | head -n -{$keep}); do g update-ref -d "{$refs}\$old"; done
              if [ -f "\$gd/{$created}" ] && [ "\$(du -sk -- "\$gd/objects" | cut -f1)" -gt {$store} ] && ! g config --get-all gc.recentObjectsHook >/dev/null; then
                for old in \$(numbers | head -n -5); do g update-ref -d "{$refs}\$old"; done
                g prune --expire=1.hour.ago >/dev/null 2>&1
              fi
              echo "\$n"
            }

            SH;
    }

    private function exec(int $holder, SandboxLimits $limits, string $command, Cancellation $cancellation): CommandOutcome {
        return $this->sandbox->exec($holder, $limits, 'checkpoint-' . bin2hex(random_bytes(4)), GitReading::prelude() . $command, '.', self::SECONDS, $cancellation);
    }
}
