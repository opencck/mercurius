<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Amp\Cancellation;
use Amp\Sync\LocalKeyedMutex;
use Closure;
use OpenCCK\App\Agent\Sandbox\Checkpoints;
use OpenCCK\App\Agent\Sandbox\GitDeed;
use OpenCCK\App\Agent\Sandbox\GitReading;
use OpenCCK\App\Agent\Sandbox\SandboxEnv;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Git\CommitAuthor;
use OpenCCK\Domain\Git\GitAccess;
use OpenCCK\Domain\Repository\GitPersonRepository;
use OpenCCK\Domain\Repository\SshKeyRepository;
use Psr\Log\LoggerInterface;

/**
 * git a person changes from the client app: the index, a file taken back, a commit, remote repositories. Only who may
 * change the files of the context does it, and on a machine only its member; what cannot be undone needs `agreed`, and
 * the server holds the deed to what the person saw — the commit, the address, the branch. Files are taken from the state
 * git tells now, never by a folder: a place of secrets is not swept in with the rest.
 *
 * spec: brief/client-app.md#действия-git-и-удалённые-репозитории
 */
final class SourceDeeds {
    private const SECONDS = 90;
    /** a deed that talks to a remote repository */
    private const NET_SECONDS = 150;
    /** the user of a token when none is named */
    private const TOKEN_USER = 'x-access-token';
    /** the settings of the agent itself are no access of a person */
    private const SETTING = 'setting.';

    private readonly LocalKeyedMutex $one;

    /**
     * @param Closure(Member, string): bool $changes whether a member may change the files of a context
     * @param Closure(string, string): void $changed told the source and the context after a deed
     */
    public function __construct(
        private readonly FileExplorer $explorer,
        private readonly SourceGit $git,
        private readonly SandboxEnv $sandbox,
        private readonly Vault $vault,
        private readonly ?SshKeyRepository $keys,
        private readonly GitPersonRepository $people,
        private readonly Closure $changes,
        private readonly Closure $changed,
        private readonly LoggerInterface $logger,
    ) {
        $this->one = new LocalKeyedMutex();
    }

    /** @return array{name: string, mail: string} empty — not set */
    public function author(Member $m): array {
        $author = $this->people->author($m->id);
        return ['name' => $author->name ?? '', 'mail' => $author->mail ?? ''];
    }

    /**
     * Two empty words take it away.
     *
     * @return array{name: string, mail: string}
     * @throws AppChatError
     */
    public function setAuthor(Member $m, string $name, string $mail): array {
        $author = CommitAuthor::of($name, $mail);
        if ($author === null && trim($name . $mail) !== '') {
            throw new AppChatError(AppChatError::TITLE);
        }
        $this->people->saveAuthor($m->id, $author);
        return $this->author($m);
    }

    /**
     * Puts files into the index or takes them out. `$paths` — files or folders of the repository, null — everything
     * changed. A place of secrets goes in only when it is asked for by its own name, after a question.
     *
     * @param list<string>|null $paths
     * @return array{state: string, text: string, skipped: list<string>} `asks` — the person must agree to a place of secrets
     * @throws AppChatError
     */
    public function index(Member $m, string $source, string $repo, bool $in, ?array $paths, bool $agreed, Cancellation $cancellation): array {
        $context = $this->may($m, $source, $in ? 'git.stage' : 'git.unstage');
        $lock = $this->one->acquire($source . "\0" . $repo);
        try {
            $files = $this->chosen($m, $source, $repo, $paths, $in ? 'work' : 'index', true, $cancellation);
            $skipped = [];
            $taken = [];
            if ($in) {
                // the folder of a machine may itself lie in a place of secrets
                $all = $this->explorer->secretIn($m, $source, 'a');
                foreach ($files as $path) {
                    $whole = self::whole($repo, $path);
                    if (!$all && !FileExplorer::secret($whole)) {
                        $taken[] = $path;
                        continue;
                    }
                    if (!in_array($path, $paths ?? [], true)) {
                        $skipped[] = $path;
                        continue;
                    }
                    if ($this->explorer->waits($m, $source, $whole, $agreed)) {
                        return ['state' => 'asks', 'text' => '', 'skipped' => [$path]];
                    }
                    $taken[] = $path;
                }
            }
            $done = $this->onFiles($m, $source, $context, $repo, $in ? 'stage' : 'unstage', $in ? $taken : $files, [], static fn(array $some): string => $in ? GitDeed::stage($repo, $some) : GitDeed::unstage($repo, $some), $cancellation);
            return $done + ['skipped' => array_slice($skipped, 0, 100)];
        } finally {
            $lock->release();
        }
    }

    /**
     * Takes files back to the index or to the last commit. In the sandbox a snapshot is made first, else nothing is done.
     *
     * @param list<string> $paths
     * @return array{state: string, text: string}
     * @throws AppChatError
     */
    public function restore(Member $m, string $source, string $repo, array $paths, bool $head, bool $agreed, Cancellation $cancellation): array {
        $context = $this->may($m, $source, 'git.restore');
        self::agreed($agreed);
        $lock = $this->one->acquire($source . "\0" . $repo);
        try {
            $files = $this->chosen($m, $source, $repo, $paths, $head ? 'any' : 'work', false, $cancellation);
            $before = Checkpoints::before('before restore in the app');
            return $this->onFiles($m, $source, $context, $repo, 'restore', $files, ['to' => $head ? 'head' : 'index'], static function (array $some) use ($repo, $head, &$before): string {
                $command = GitDeed::restore($repo, $some, $head, $before);
                // one snapshot stands for all the parts
                $before = '';
                return $command;
            }, $cancellation);
        } finally {
            $lock->release();
        }
    }

    /**
     * A commit of what is in the index, by the member's name; on a machine — by the name of its own settings. The commit
     * before it, the branch and the print of the index are those the member saw.
     *
     * @return array{state: string, text: string} `author` — the member has not said whose name stands in a commit
     * @throws AppChatError
     */
    public function commit(Member $m, string $source, string $repo, string $message, string $head, string $branch, string $staged, bool $agreed, Cancellation $cancellation): array {
        $context = $this->may($m, $source, 'git.commit');
        self::agreed($agreed);
        if (trim($message) === '' || strlen($message) > GitDeed::MESSAGE_MAX || !mb_check_encoding($message, 'UTF-8') || str_contains($message, "\0")) {
            throw new AppChatError(AppChatError::TITLE);
        }
        if (($head !== '' && ($head === 'HEAD' || !GitReading::commit($head))) || ($branch !== '' && !GitDeed::branch($branch)) || preg_match('/^[0-9a-f]{64}$/D', $staged) !== 1) {
            throw new AppChatError(AppChatError::PATH);
        }
        $author = $this->people->author($m->id);
        if ($author === null && !FileExplorer::ofMachine($source)) {
            return ['state' => GitDeed::AUTHOR, 'text' => ''];
        }
        $command = $author === null ? '' : GitDeed::commit(self::repo($repo), $message, $author->name, $author->mail, $head, $branch, $staged);
        // a machine has a name of its own; without one the name of the member goes
        $fields = ['message' => $message, 'head' => $head, 'branch' => $branch, 'staged' => $staged] + ($author === null ? [] : ['author' => $author->name, 'mail' => $author->mail]);
        return $this->alone($m, $source, $context, $repo, 'commit', $fields, $command, $cancellation);
    }

    /**
     * @return array{items: list<array{name: string, url: string, usable: bool, origin: string, access: array{kind: string, name: string, user: string}|null}>, own: bool}
     *         `usable` — an address the app goes to; `own` — the machine gets in by its own settings
     * @throws AppChatError
     */
    public function remotes(Member $m, string $source, string $repo, Cancellation $cancellation): array {
        $context = $this->may($m, $source, 'git.remotes');
        $told = $this->run($m, $source, $context, self::repo($repo), 'remotes', [], GitDeed::remotes(self::repo($repo)), [], self::SECONDS, $cancellation);
        $accesses = [];
        foreach ($this->people->accesses($m->id, $context) as $a) {
            $accesses[$a->origin] = ['kind' => $a->kind, 'name' => $a->name, 'user' => $a->username];
        }
        $items = [];
        foreach (GitDeed::toldRemotes($told['out']) as $remote) {
            $usable = $remote['usable'];
            $origin = $usable ? GitDeed::origin($remote['url']) : '';
            $items[] = $remote + ['origin' => $origin, 'access' => $accesses[$origin] ?? null];
        }
        return ['items' => $items, 'own' => FileExplorer::ofMachine($source)];
    }

    /**
     * @return array{state: string, text: string}
     * @throws AppChatError
     */
    public function setRemote(Member $m, string $source, string $repo, string $name, string $url, Cancellation $cancellation): array {
        $context = $this->may($m, $source, 'git.remote.set');
        if (!GitDeed::name($name) || !GitDeed::url($url)) {
            throw new AppChatError(AppChatError::PATH);
        }
        return $this->alone($m, $source, $context, $repo, 'remote.set', ['name' => $name, 'url' => $url], GitDeed::point(self::repo($repo), $name, $url), $cancellation);
    }

    /**
     * @return array{state: string, text: string}
     * @throws AppChatError
     */
    public function dropRemote(Member $m, string $source, string $repo, string $name, bool $agreed, Cancellation $cancellation): array {
        $context = $this->may($m, $source, 'git.remote.drop');
        self::agreed($agreed);
        if (!GitDeed::name($name)) {
            throw new AppChatError(AppChatError::PATH);
        }
        return $this->alone($m, $source, $context, $repo, 'remote.drop', ['name' => $name], GitDeed::forget(self::repo($repo), $name), $cancellation);
    }

    /**
     * What the member may get in by here: names only.
     *
     * @return array{secrets: list<string>, keys: list<string>}
     * @throws AppChatError
     */
    public function accesses(Member $m, string $source): array {
        $this->may($m, $source, 'git.accesses');
        if (FileExplorer::ofMachine($source)) {
            return ['secrets' => [], 'keys' => []];
        }
        [, $holder] = $this->explorer->place($m, $source, 'git.accesses');
        $secrets = array_filter(array_column($this->vault->names($m), 'name'), static fn(string $n): bool => !str_starts_with(strtolower($n), self::SETTING));
        return ['secrets' => array_values($secrets), 'keys' => array_map(static fn(\OpenCCK\Domain\Ssh\SshKey $k): string => $k->name, $this->keys?->of($holder) ?? [])];
    }

    /**
     * By what the member gets into the address of a remote repository; an empty name — by nothing.
     *
     * @return array{state: string}
     * @throws AppChatError
     */
    public function setAccess(Member $m, string $source, string $url, string $kind, string $name, string $user): array {
        $context = $this->may($m, $source, 'git.access');
        [, $holder] = $this->explorer->place($m, $source, 'git.access');
        if (!GitDeed::url($url)) {
            throw new AppChatError(AppChatError::PATH);
        }
        $origin = GitDeed::origin($url);
        if ($name === '') {
            $this->people->dropAccess($m->id, $context, $origin);
            return ['state' => GitDeed::DONE];
        }
        $https = str_starts_with($origin, 'https://');
        $good = match ($kind) {
            GitAccess::SECRET => $https && !str_starts_with(strtolower($name), self::SETTING) && $this->vault->readable($name, $m),
            GitAccess::KEY => !$https && $this->keys?->find($holder, $name) !== null,
            default => false,
        };
        if (!$good || preg_match('/^[^\s:\p{C}]{0,100}$/uD', $user) !== 1) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        /** @var GitAccess::SECRET|GitAccess::KEY $kind */
        $this->people->saveAccess($m->id, $context, new GitAccess($origin, $kind, $name, $https ? $user : ''));
        $this->logger->notice('App chose the access to a remote repository', ['member' => $m->id, 'context' => $context, 'origin' => $origin, 'kind' => $kind, 'name' => $name]);
        return ['state' => GitDeed::DONE];
    }

    /**
     * Talks to a remote repository: `fetch`, `pull` — the same and the branch goes on, `push` — the commit the person saw
     * goes to the branch of the same name at the address the person saw.
     *
     * @param 'fetch'|'pull'|'push' $op
     * @return array{state: string, text: string} `access` — the chosen secret or key is not there any more
     * @throws AppChatError
     */
    public function net(Member $m, string $source, string $repo, string $op, string $name, string $url, string $branch, string $head, bool $agreed, Cancellation $cancellation): array {
        $context = $this->may($m, $source, 'git.' . $op);
        $repo = self::repo($repo);
        if (!GitDeed::name($name) || !GitDeed::url($url)) {
            throw new AppChatError(AppChatError::PATH);
        }
        $fields = ['name' => $name, 'url' => $url];
        if ($op === 'push') {
            self::agreed($agreed);
            if (!GitDeed::branch($branch) || $head === 'HEAD' || !GitReading::commit($head)) {
                throw new AppChatError(AppChatError::PATH);
            }
            $fields += ['branch' => $branch, 'head' => $head];
        }
        $env = FileExplorer::ofMachine($source) ? [] : $this->access($m, $source, $context, $url);
        if ($env === null) {
            return ['state' => 'access', 'text' => ''];
        }
        $command = $op === 'push' ? GitDeed::push($repo, $name, $url, $branch, $head) : GitDeed::fetch($repo, $name, $url, $op === 'pull');
        return $this->alone($m, $source, $context, $repo, $op, $fields, $command, $cancellation, $env, self::NET_SECONDS);
    }

    /**
     * The environment that lets one command in; [] — none is chosen, null — what was chosen is gone.
     *
     * @return array<string, string>|null
     * @throws AppChatError
     */
    private function access(Member $m, string $source, string $context, string $url): ?array {
        $origin = GitDeed::origin($url);
        foreach ($this->people->accesses($m->id, $context) as $a) {
            if ($a->origin !== $origin) {
                continue;
            }
            if ($a->kind === GitAccess::SECRET) {
                $token = str_starts_with(strtolower($a->name), self::SETTING) ? null : $this->vault->reveal($a->name, $m);
                if ($token === null || $token === '') {
                    return null;
                }
                $basic = base64_encode(($a->username === '' ? self::TOKEN_USER : $a->username) . ':' . $token);
                SecretMasker::remember($basic);
                return [GitDeed::AUTH => $basic, GitDeed::AUTH_FOR => $origin];
            }
            $key = $this->keys?->find($this->explorer->place($m, $source, 'git.access')[1], $a->name);
            if ($key === null) {
                return null;
            }
            $pass = $key->passphraseSecret === null ? '' : $this->vault->reveal($key->passphraseSecret, $m);
            if ($pass === null) {
                return null;
            }
            $env = [GitDeed::SSH => 'ssh -F /dev/null -i "$HOME/.ssh/' . $key->name . '" -o IdentitiesOnly=yes ' . GitDeed::KEY_ONLY . ' -o StrictHostKeyChecking=accept-new -o BatchMode=' . ($pass === '' ? 'yes' : 'no')];
            return $pass === '' ? $env : $env + ['MERCURIUS_KEY_PASSPHRASE' => $pass, 'SSH_ASKPASS' => '/usr/local/bin/mercurius-askpass', 'SSH_ASKPASS_REQUIRE' => 'force'];
        }
        return [];
    }

    /**
     * Files out of the state git tells now: what is not changed is not touched. A folder stands for the changed files in it.
     *
     * @param list<string>|null $paths
     * @param 'index'|'work'|'any' $side where the change must be
     * @return list<string>
     * @throws AppChatError
     */
    private function chosen(Member $m, string $source, string $repo, ?array $paths, string $side, bool $new, Cancellation $cancellation): array {
        $asked = [];
        foreach ($paths ?? [] as $path) {
            $path = AppProjects::path($path);
            $asked[] = $path === null || $path === '' ? throw new AppChatError(AppChatError::PATH) : $path;
        }
        $files = [];
        foreach ($this->git->status($m, $source, $repo, $cancellation)['items'] as $item) {
            $path = $item['path'];
            $untracked = $item['work'] === 'untracked';
            // a repository inside is a folder of its own
            if (str_ends_with($path, '/') || ($untracked && !$new) || ($side !== 'any' && $item[$side] === null)) {
                continue;
            }
            if ($paths !== null && !in_array($path, $asked, true) && array_filter($asked, static fn(string $a): bool => str_starts_with($path, $a . '/')) === []) {
                continue;
            }
            $files[] = $path;
            // the other half of a renaming is in the index under the former name
            if (isset($item['from']) && $side !== 'work') {
                $files[] = $item['from'];
            }
        }
        return array_values(array_unique($files));
    }

    /**
     * @param list<string> $files
     * @param array<string, string> $fields
     * @param Closure(list<string>): string $command
     * @return array{state: string, text: string}
     * @throws AppChatError
     */
    private function onFiles(Member $m, string $source, string $context, string $repo, string $op, array $files, array $fields, Closure $command, Cancellation $cancellation): array {
        $repo = self::repo($repo);
        if ($files === []) {
            return ['state' => GitDeed::NOTHING, 'text' => ''];
        }
        $parts = [];
        $last = -1;
        $bytes = GitDeed::PATHS_BYTES;
        foreach ($files as $path) {
            $size = strlen(GitReading::word($path)) + 1;
            if ($bytes + $size > GitDeed::PATHS_BYTES) {
                $parts[++$last] = [];
                $bytes = 0;
            }
            $parts[$last][] = $path;
            $bytes += $size;
        }
        $done = ['state' => GitDeed::DONE, 'text' => ''];
        try {
            foreach ($parts as $some) {
                $done = $this->told($this->run($m, $source, $context, $repo, $op, ['paths' => $some] + $fields, $command($some), [], self::SECONDS, $cancellation));
                if ($done['state'] !== GitDeed::DONE) {
                    break;
                }
            }
        } finally {
            $this->ended($m, $source, $context, $repo, $op, $done['state']);
        }
        return $done;
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, string> $env
     * @param positive-int $seconds
     * @return array{state: string, text: string}
     * @throws AppChatError
     */
    private function alone(Member $m, string $source, string $context, string $repo, string $op, array $fields, string $command, Cancellation $cancellation, #[\SensitiveParameter] array $env = [], int $seconds = self::SECONDS): array {
        $repo = self::repo($repo);
        $lock = $this->one->acquire($source . "\0" . $repo);
        $state = GitDeed::FAILED;
        try {
            $done = $this->told($this->run($m, $source, $context, $repo, $op, $fields, $command, $env, $seconds, $cancellation));
            $state = $done['state'];
            return $done;
        } finally {
            $lock->release();
            $this->ended($m, $source, $context, $repo, $op, $state, isset($fields['url']) ? ['url' => $fields['url']] : []);
        }
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, string> $env
     * @param positive-int $seconds
     * @return array{code: int, out: string}
     * @throws AppChatError
     */
    private function run(Member $m, string $source, string $context, string $repo, string $op, array $fields, string $command, #[\SensitiveParameter] array $env, int $seconds, Cancellation $cancellation): array {
        $told = $this->explorer->act($m, $source, $op, ['repo' => $repo] + $fields, (float) $seconds, $cancellation);
        if ($told === null) {
            [, $holder, $limits] = $this->explorer->place($m, $source, 'git.' . $op);
            try {
                $out = $this->sandbox->execEnv($holder, $limits, 'git-deed-' . bin2hex(random_bytes(4)), $command, '.', $seconds, $env, $cancellation);
            } catch (SandboxFailure $e) {
                $this->logger->notice('App git deed did not run', ['context' => $context, 'op' => $op, 'error' => mb_substr($e->getMessage(), 0, 200)]);
                throw new AppChatError(AppChatError::FOLDER);
            }
            $told = ['code' => $out->timedOut ? 124 : $out->exitCode, 'out' => $out->stdout];
        }
        // 3 — no repository there, 4 — no such file, branch or commit in it
        if ($told['code'] === 3 || $told['code'] === 4) {
            throw new AppChatError(AppChatError::FILE);
        }
        return $told;
    }

    /**
     * @param array{code: int, out: string} $told
     * @return array{state: string, text: string}
     */
    private function told(array $told): array {
        $state = GitDeed::state($told['code'], $told['out']);
        return ['state' => $state, 'text' => $state === GitDeed::DONE ? '' : SecretMasker::mask(GitDeed::text($told['out']))];
    }

    /** @param array<string, string> $more */
    private function ended(Member $m, string $source, string $context, string $repo, string $op, string $state, array $more = []): void {
        $this->logger->notice('App git deed', ['member' => $m->id, 'source' => $source, 'repo' => $repo, 'op' => $op, 'state' => $state] + $more);
        ($this->changed)($source, $context);
    }

    /**
     * The context of a source the member may change.
     *
     * @throws AppChatError
     */
    private function may(Member $m, string $source, string $action): string {
        $context = $this->explorer->context($m, $source, $action);
        // on a machine git goes by the name and the access of its holder: only they change anything there
        if (FileExplorer::ofMachine($source) ? $this->explorer->holds($m, $source) === false : !($this->changes)($m, $context)) {
            $this->logger->notice('App git deed refused', ['member' => $m->id, 'source' => mb_substr(mb_scrub($source), 0, 60), 'action' => $action]);
            throw new AppChatError(AppChatError::FORBIDDEN);
        }
        return $context;
    }

    /** @throws AppChatError */
    private static function agreed(bool $agreed): void {
        if (!$agreed) {
            throw new AppChatError(AppChatError::FORBIDDEN);
        }
    }

    /** @throws AppChatError */
    private static function repo(string $repo): string {
        return AppProjects::path($repo) ?? throw new AppChatError(AppChatError::PATH);
    }

    private static function whole(string $repo, string $path): string {
        return $repo === '' ? $path : $repo . '/' . $path;
    }
}
