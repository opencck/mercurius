<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Grants;

use Amp\Cancellation;
use Closure;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Sandbox\SandboxEnv;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Repository\SshKeyRepository;
use Throwable;

use function Mercurius\I18n\t;

/**
 * A grant for the scripts of a folder of a repository: it names the address and the branch of the remote repository,
 * and it lets a script run while the file is what that branch holds. An edit that came through the repository needs
 * no card; an edit made in the sandbox past it does.
 *
 * Where a script lies is read in the sandbox, for the card and the key: the address and the branch there belong to
 * the user of the context and may be anything, so the owner sees them on the card, and the check never trusts them —
 * it asks the remote at the address the grant names, from the application, and compares the hash of the file.
 *
 * spec: brief/agent-loop.md#разрешение-на-папку-скриптов
 * No counterpart in the references: hermes keys an approval by the command pattern, not by the origin of a file.
 */
final class RepoFolders {
    public const KEY = 'folder:';
    private const LOCATE_TIMEOUT = 20;
    private const KEY_MAX = 16_384;
    private const KEYS_TRIED = 3;
    private const FIELD = '/^[^\s\x00-\x1f#]{1,300}$/uD';

    /**
     * @param Closure(string, string, string, list<string>, Cancellation): ?string $remote the hash of a file of a branch of
     *        a remote repository (url, branch, path in it, private keys to try), or null — not there or not reached
     */
    public function __construct(
        private readonly Sandbox $sandbox,
        private readonly SandboxEnv $env,
        private readonly Closure $remote,
        private readonly ?SshKeyRepository $keys = null,
    ) {}

    /**
     * The repository of a file of the folder: the address and branch it follows and the path of the file in it. Null —
     * not in a repository, no remote, or a path that is not plain.
     *
     * @return array{url: string, branch: string, rel: string, path: string}|null
     */
    public function locate(int $holder, SandboxLimits $limits, string $path, string $callId, Cancellation $cancellation): ?array {
        $path = self::plain($path);
        if ($path === null) {
            return null;
        }
        $dir = dirname($path);
        $git = '/usr/bin/git -c core.fsmonitor=false -c core.hooksPath=/dev/null';
        // the upstream of the branch if it has one, else the branch and origin
        $command = 'cd ' . self::quote($dir === '.' ? '.' : $dir) . ' && '
            . 'u=$(' . $git . ' rev-parse --abbrev-ref --symbolic-full-name "@{u}" 2>/dev/null); '
            . 'if [ -n "$u" ]; then r=${u%%/*}; b=${u#*/}; else r=origin; b=$(' . $git . ' symbolic-ref -q --short HEAD); fi; '
            . 'printf "U\t%s\nB\t%s\nP\t%s\n" "$(' . $git . ' config --get "remote.$r.url")" "$b" "$(' . $git . ' rev-parse --show-prefix)"';
        try {
            $outcome = $this->env->execEnv($holder, $limits, $callId, $command, '.', self::LOCATE_TIMEOUT, ['GIT_CONFIG_NOSYSTEM' => '1', 'GIT_CONFIG_GLOBAL' => '/dev/null'], $cancellation);
        } catch (Throwable) {
            return null;
        }
        if ($outcome->exitCode !== 0) {
            return null;
        }
        $found = [];
        foreach (explode("\n", $outcome->stdout) as $line) {
            $parts = explode("\t", rtrim($line, "\r"), 2);
            if (count($parts) === 2) {
                $found[$parts[0]] = $parts[1];
            }
        }
        $url = $found['U'] ?? '';
        $branch = $found['B'] ?? '';
        $rel = self::plain(($found['P'] ?? '') . basename($path));
        if ($rel === null || !self::url($url) || preg_match(self::FIELD, $branch) !== 1 || str_contains($branch, '..')) {
            return null;
        }
        return ['url' => $url, 'branch' => $branch, 'rel' => $rel, 'path' => $path];
    }

    /**
     * The key of the grant: the address, the branch and the folder of the script in the repository.
     *
     * @param array{url: string, branch: string, rel: string, path: string} $folder
     */
    public static function key(array $folder): string {
        return self::KEY . $folder['url'] . '#' . $folder['branch'] . ':' . self::dirOf($folder['rel']);
    }

    /** @param array{url: string, branch: string, rel: string, path: string} $folder */
    public static function label(array $folder): string {
        return sprintf(t('agent.grants.folder'), self::dirOf($folder['rel']), $folder['url'], $folder['branch']);
    }

    /**
     * Whether the script is what the branch of the remote holds now: the hash of these bytes as git counts a file
     * against the hash the remote branch gives for that path. Keys of the folder of the run are tried for an SSH
     * address; a key under a passphrase is not.
     *
     * @param array{url: string, branch: string, rel: string, path: string} $folder
     */
    public function holds(array $folder, string $bytes, int $holder, SandboxLimits $limits, Cancellation $cancellation): bool {
        $keys = [];
        if (self::ssh($folder['url']) && $this->keys !== null) {
            foreach (array_slice($this->keys->of($holder), 0, self::KEYS_TRIED) as $key) {
                if ($key->passphraseSecret !== null) {
                    continue;
                }
                try {
                    $keys[] = $this->sandbox->fetch($holder, $limits, '.ssh/' . $key->name, self::KEY_MAX, $cancellation);
                } catch (Throwable) {
                    // a key the account lists and the folder lost: not tried
                }
            }
        }
        try {
            $remote = ($this->remote)($folder['url'], $folder['branch'], $folder['rel'], $keys, $cancellation);
        } catch (Throwable) {
            return false;
        }
        return $remote !== null && hash_equals($remote, self::blobHash($bytes));
    }

    /** A key of a folder grant, alone or of a scope ("job:5|folder:…"). */
    public static function isKey(string $key): bool {
        return str_starts_with($key, self::KEY) || str_contains($key, '|' . self::KEY);
    }

    /**
     * Whether a call prepared with its folder may use a folder grant now: the bytes that run (a browser script carries
     * them) or the file on disk, against the remote branch.
     *
     * @param array<string, mixed> $args
     */
    public function callHolds(array $args, int $holder, ?SandboxLimits $limits, Cancellation $cancellation): bool {
        $folder = self::given($args['folder'] ?? null);
        if ($folder === null || $limits === null) {
            return false;
        }
        /** @var mixed $bytes */
        $bytes = $args['source'] ?? null;
        if (!is_string($bytes)) {
            try {
                $bytes = $this->sandbox->fetch($holder, $limits, $folder['path'], 1_048_576, $cancellation);
            } catch (Throwable) {
                return false;
            }
        }
        return $this->holds($folder, $bytes, $holder, $limits, $cancellation);
    }

    /** The hash git gives a file with these bytes. */
    public static function blobHash(string $bytes): string {
        return sha1('blob ' . strlen($bytes) . "\0" . $bytes);
    }

    /**
     * Whether a folder named by a call is of the shape this class makes; a call cannot bring its own.
     *
     * @return array{url: string, branch: string, rel: string, path: string}|null
     */
    public static function given(mixed $folder): ?array {
        if (!is_array($folder)) {
            return null;
        }
        $url = $folder['url'] ?? null;
        $branch = $folder['branch'] ?? null;
        $rel = $folder['rel'] ?? null;
        $path = $folder['path'] ?? null;
        if (!is_string($url) || !is_string($branch) || !is_string($rel) || !is_string($path) || !self::url($url) || self::plain($rel) === null || self::plain($path) === null) {
            return null;
        }
        return ['url' => $url, 'branch' => $branch, 'rel' => $rel, 'path' => $path];
    }

    /** A relative path without empty parts, "." or ".."; null — not such. */
    public static function plain(string $path): ?string {
        $path = ltrim($path, '/');
        $path = str_starts_with($path, './') ? substr($path, 2) : $path;
        if ($path === '' || strlen($path) > 1024 || preg_match('/[\x00-\x1f\\\\]/', $path) === 1) {
            return null;
        }
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return null;
            }
        }
        return $path;
    }

    /** An address of a remote: https or SSH, nothing local. */
    public static function url(string $url): bool {
        return preg_match(self::FIELD, $url) === 1
            && (preg_match('~^https://[A-Za-z0-9.-]+(:\d+)?/~', $url) === 1 || self::ssh($url));
    }

    private static function ssh(string $url): bool {
        return preg_match('~^(ssh://[A-Za-z0-9._-]+@[A-Za-z0-9.-]+(:\d+)?/|[A-Za-z0-9._-]+@[A-Za-z0-9.-]+:)[^-]~', $url) === 1;
    }

    private static function dirOf(string $rel): string {
        $dir = dirname($rel);
        return $dir === '.' ? '' : $dir . '/';
    }

    private static function quote(string $value): string {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }
}
