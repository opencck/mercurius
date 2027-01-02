<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Sandbox;

use Amp\Cancellation;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Sandbox\Workspace;

/**
 * The repository of a project's folder made by the application: snapshots need one. It is marked as made here, and only
 * such a repository can be taken away again; the folder then keeps a mark that none is made. Taking away what holds
 * commits or the address of a remote asks first, with what would be lost.
 *
 * spec: brief/scheduler.md#репозиторий-папки-проекта
 */
final class FolderGit {
    public const DONE = 'done';
    /** there is a repository, or none was made here */
    public const NOT_HERE = 'not_here';
    public const ASKS = 'asks';
    private const SECONDS = 60;
    /** what a new repository does not follow: files of people, dependencies, caches, secrets */
    private const EXCLUDES = ['.checkpoints/', '.mercurius/no-git', '.mercurius/results/', 'inbox/', '.media/', 'node_modules/', '.cache/', '.local/', '.npm/', '.venv/', '__pycache__/', '.env', '.env.*', '.ssh/', '.gnupg/', '.aws/', '.netrc', '.git-credentials'];

    public function __construct(private readonly Sandbox $sandbox) {}

    /** The commands that make a repository in the folder they start in; they fail when anything is called .git there. */
    public static function made(): string {
        return 'cd -P -- "$h" && [ ! -e .git ] && [ ! -L .git ] && g -c init.defaultBranch=main init -q --template= . && mkdir -p .git/info && printf \'%s\n\' '
            . implode(' ', array_map(GitReading::word(...), self::EXCLUDES)) . ' > .git/info/exclude && : > .git/' . GitReading::CREATED;
    }

    /**
     * @return self::DONE|self::NOT_HERE
     * @throws SandboxFailure
     */
    public function create(int $holder, SandboxLimits $limits, Cancellation $cancellation): string {
        return $this->exec($holder, $limits, self::made() . ' && rm -f -- ' . GitReading::NONE, $cancellation)->exitCode === 0 ? self::DONE : self::NOT_HERE;
    }

    /**
     * @return array{state: self::DONE|self::NOT_HERE|self::ASKS, commits: ?int, remotes: int} commits null — they could not be counted
     * @throws SandboxFailure
     */
    public function drop(int $holder, SandboxLimits $limits, bool $agreed, Cancellation $cancellation): array {
        $out = $this->exec($holder, $limits, sprintf(
            <<<'SH'
                cd -P -- "$h" && [ -d .git ] && [ ! -L .git ] && [ -f .git/%1$s ] || exit 4
                c=; r=0; if enter ''; then c=$(g rev-list --count --branches --tags --remotes $(g rev-parse -q --verify HEAD) $(g rev-parse -q --verify refs/stash)); r=$(g remote | wc -l); fi
                cd -P -- "$h" || exit 4
                if [ %2$d = 0 ] && { [ "$c" != 0 ] || [ "$r" != 0 ]; }; then printf '%%s %%s' "${c:--}" "$r"; exit 5; fi
                mkdir -p .mercurius && : > %3$s && rm -rf -- ./.git
                SH,
            GitReading::CREATED,
            $agreed ? 1 : 0,
            GitReading::NONE,
        ), $cancellation);
        if ($out->exitCode === 5) {
            $told = explode(' ', trim($out->stdout));
            return ['state' => self::ASKS, 'commits' => ctype_digit($told[0]) ? (int) $told[0] : null, 'remotes' => (int) ($told[1] ?? 0)];
        }
        return ['state' => $out->exitCode === 0 ? self::DONE : self::NOT_HERE, 'commits' => 0, 'remotes' => 0];
    }

    /** @throws SandboxFailure */
    private function exec(int $holder, SandboxLimits $limits, string $command, Cancellation $cancellation): CommandOutcome {
        if (!Workspace::isProject($holder)) {
            return new CommandOutcome(4, '', '', false, false, 0);
        }
        return $this->sandbox->exec($holder, $limits, 'folder-git-' . bin2hex(random_bytes(4)), GitReading::prelude() . $command, '.', self::SECONDS, $cancellation);
    }
}
