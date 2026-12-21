<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Grants;

use Amp\Cancellation;
use Amp\CompositeCancellation;
use Amp\Process\Process;
use Amp\TimeoutCancellation;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function Amp\async;
use function Amp\ByteStream\buffer;

/**
 * The hash of a file of a branch of a remote repository, asked by the application itself: git in a fresh folder of
 * the application, no settings of anyone (no system or global config, no hooks), only https and SSH, the answer
 * remembered a minute. Nothing of the sandbox takes part, so nothing a user of a context can change there — refs,
 * replacements, "insteadOf", the origin — moves the answer.
 *
 * spec: brief/agent-loop.md#разрешение-на-папку-скриптов
 */
final class RemoteRepo {
    private const TIMEOUT = 60;
    private const REMEMBER = 60;
    private const ANSWERS_MAX = 200;
    /** @var array<string, array{?string, float}> answer by url, branch and path, with when it was asked */
    private array $answers = [];

    public function __construct(
        private readonly string $git = '/usr/bin/git',
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /** @param list<string> $keys private keys to try for an SSH address */
    public function blob(string $url, string $branch, string $rel, array $keys, Cancellation $cancellation): ?string {
        $id = $url . "\n" . $branch . "\n" . $rel;
        $now = microtime(true);
        if (isset($this->answers[$id]) && $now - $this->answers[$id][1] < self::REMEMBER) {
            return $this->answers[$id][0];
        }
        $found = null;
        foreach ($keys === [] ? [null] : $keys as $key) {
            $found = $this->ask($url, $branch, $rel, $key, $cancellation);
            if ($found !== null) {
                break;
            }
        }
        if (count($this->answers) >= self::ANSWERS_MAX) {
            $this->answers = [];
        }
        $this->answers[$id] = [$found, $now];
        return $found;
    }

    private function ask(string $url, string $branch, string $rel, ?string $key, Cancellation $cancellation): ?string {
        $dir = sys_get_temp_dir() . '/mercurius-folder-' . bin2hex(random_bytes(8));
        if (!@mkdir($dir, 0700)) {
            return null;
        }
        try {
            $env = [
                'GIT_CONFIG_NOSYSTEM' => '1',
                'GIT_CONFIG_GLOBAL' => '/dev/null',
                'GIT_TERMINAL_PROMPT' => '0',
                'GIT_ALLOW_PROTOCOL' => 'https:ssh',
                'HOME' => $dir,
                'PATH' => '/usr/local/bin:/usr/bin:/bin',
            ];
            $ssh = 'ssh -o BatchMode=yes -o StrictHostKeyChecking=accept-new -o UserKnownHostsFile=' . $dir . '/known_hosts';
            if ($key !== null) {
                file_put_contents($dir . '/key', $key);
                chmod($dir . '/key', 0600);
                $ssh .= ' -o IdentitiesOnly=yes -i ' . $dir . '/key';
            }
            $env['GIT_SSH_COMMAND'] = $ssh;
            $within = new CompositeCancellation($cancellation, new TimeoutCancellation(self::TIMEOUT));
            $safe = ['-c', 'core.fsmonitor=false', '-c', 'core.hooksPath=/dev/null', '-c', 'protocol.file.allow=never', '-c', 'http.followRedirects=false'];
            if ($this->run([$this->git, 'init', '-q', '--bare', $dir . '/repo'], $dir, $env, $within) === null) {
                return null;
            }
            if ($this->run([$this->git, ...$safe, '-C', $dir . '/repo', 'fetch', '-q', '--no-tags', '--depth=1', '--', $url, 'refs/heads/' . $branch], $dir, $env, $within) === null) {
                return null;
            }
            // the tree of the tip the remote gave: git checked every object it took against its hash
            $entry = $this->run([$this->git, ...$safe, '-C', $dir . '/repo', 'ls-tree', '-z', 'FETCH_HEAD', '--', $rel], $dir, $env, $within);
            if ($entry === null || preg_match('/^100(644|755) blob ([0-9a-f]{40}|[0-9a-f]{64})\t/', $entry, $b) !== 1) {
                return null;
            }
            return $b[2];
        } catch (Throwable $e) {
            $this->logger->notice('Remote repository not read for a folder grant', ['error' => $e::class]);
            return null;
        } finally {
            self::remove($dir);
        }
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env
     */
    private function run(array $command, string $cwd, array $env, Cancellation $cancellation): ?string {
        $process = Process::start($command, $cwd, $env);
        $reading = async(static fn() => buffer($process->getStderr()));
        $out = buffer($process->getStdout());
        try {
            $code = $process->join($cancellation);
        } catch (Throwable) {
            $process->kill();
            return null;
        }
        $reading->await();
        return $code === 0 ? $out : null;
    }

    private static function remove(string $path): void {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $names = scandir($path);
        foreach ($names === false ? [] : $names as $name) {
            if ($name !== '.' && $name !== '..') {
                self::remove($path . '/' . $name);
            }
        }
        @rmdir($path);
    }
}
