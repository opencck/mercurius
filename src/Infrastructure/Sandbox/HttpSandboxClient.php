<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Sandbox;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\HttpException;
use Amp\Http\Client\Request;
use Amp\NullCancellation;
use Amp\TimeoutCancellation;
use JsonException;
use OpenCCK\App\Agent\Sandbox\CommandOutcome;
use OpenCCK\App\Agent\Sandbox\CommandState;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\Domain\Agent\SandboxLimits;
use SensitiveParameter;

use function Amp\ByteStream\buffer;

use function Mercurius\I18n\t;

/**
 * Talks to the sandbox executor over the sandbox network with a bearer token. Cancelling an exec also asks the
 * executor to kill the command.
 *
 * spec: brief/agent-loop.md#исполнитель — executor behind a token
 */
final class HttpSandboxClient implements Sandbox, \OpenCCK\App\Agent\Sandbox\SandboxStreams, \OpenCCK\App\Agent\Sandbox\SandboxEnv, \OpenCCK\App\Agent\Sandbox\SandboxUsage, \OpenCCK\App\Agent\Sandbox\SandboxMemory, \OpenCCK\App\Agent\Sandbox\StreamsFiles, \OpenCCK\App\Agent\Sandbox\LooksInSandbox, \OpenCCK\App\Agent\Sandbox\ForwardsPorts, \OpenCCK\App\Agent\Sandbox\RunsDaemons, \OpenCCK\App\Agent\Sandbox\KeepsCommands {
    private const FILE_TIMEOUT = 60;
    private const EXTRA_SECONDS = 10;
    /** the archive of all working folders: an hour, up to 8 GB */
    private const ARCHIVE_TIMEOUT = 3600;
    private const ARCHIVE_BYTES = 8 * 1024 * 1024 * 1024;

    public function __construct(
        private readonly DelegateHttpClient $http,
        private readonly string $url,
        #[SensitiveParameter] private readonly string $token,
        /** the queue of commands above the number one folder may run at once; null — the executor refuses them */
        private readonly ?CommandSlots $slots = null,
    ) {}

    public function exec(int $memberId, SandboxLimits $limits, string $callId, string $command, string $cwd, int $timeoutSeconds, Cancellation $cancellation): CommandOutcome {
        return $this->execEnv($memberId, $limits, $callId, $command, $cwd, $timeoutSeconds, [], $cancellation);
    }

    public function execEnv(int $memberId, SandboxLimits $limits, string $callId, string $command, string $cwd, int $timeoutSeconds, #[SensitiveParameter] array $env, Cancellation $cancellation): CommandOutcome {
        return $this->commanded($memberId, $limits, $callId, $timeoutSeconds, ['command' => $command, 'cwd' => $cwd, 'timeout' => $timeoutSeconds] + ($env === [] ? [] : ['env' => (object) $env]), $cancellation);
    }

    public function execKept(int $holder, SandboxLimits $limits, string $callId, string $key, string $command, string $cwd, int $timeoutSeconds, #[SensitiveParameter] array $env, bool $detach, int $lifeSeconds, Cancellation $cancellation): CommandOutcome {
        $fields = ['command' => $command, 'cwd' => $cwd, 'timeout' => $timeoutSeconds, 'keep' => $key, 'detach' => $detach ? 1 : 0, 'life' => $lifeSeconds] + ($env === [] ? [] : ['env' => (object) $env]);
        return $this->commanded($holder, $limits, $callId, $timeoutSeconds, $fields, $cancellation);
    }

    public function commandState(int $holder, SandboxLimits $limits, string $key, int $wait, int $bytes, bool $adopt, Cancellation $cancellation): CommandState {
        $wait = max(0, min(25, $wait));
        $body = $this->call('command_state', $holder, $limits, ['key' => $key, 'wait' => $wait, 'bytes' => $bytes, 'adopt' => $adopt ? 1 : 0], $wait + self::EXTRA_SECONDS, $cancellation);
        return new CommandState(self::string($body, 'state'), self::int($body, 'since'), self::string($body, 'reason'), self::int($body, 'exit_code'), self::string($body, 'stdout'), self::string($body, 'stderr'), self::int($body, 'duration_ms'), ($body['over_quota'] ?? false) === true);
    }

    public function commandsEnded(int $wait, Cancellation $cancellation): array {
        $wait = max(0, min(25, $wait));
        $body = $this->call('command_ended', 0, new SandboxLimits(1, 1, 1, 0, 1), ['wait' => $wait], $wait + self::EXTRA_SECONDS, $cancellation);
        $found = [];
        /** @var mixed $rows */
        $rows = $body['commands'] ?? null;
        /** @var mixed $row */
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && isset($row['holder'], $row['key']) && is_int($row['holder']) && is_string($row['key'])) {
                $found[] = ['holder' => $row['holder'], 'key' => $row['key']];
            }
        }
        return $found;
    }

    public function commandStop(int $holder, SandboxLimits $limits, string $key, Cancellation $cancellation): bool {
        // the executor gives the command its ten seconds to end
        return ($this->call('command_stop', $holder, $limits, ['key' => $key], 3 * self::EXTRA_SECONDS, $cancellation)['stopped'] ?? false) === true;
    }

    public function commandForget(int $holder, SandboxLimits $limits, string $key, Cancellation $cancellation): void {
        $this->call('command_forget', $holder, $limits, ['key' => $key], self::EXTRA_SECONDS, $cancellation);
    }

    /**
     * @param array<string, mixed> $fields
     * @throws SandboxFailure
     */
    private function commanded(int $memberId, SandboxLimits $limits, string $callId, int $timeoutSeconds, #[SensitiveParameter] array $fields, Cancellation $cancellation): CommandOutcome {
        $this->slots?->acquire($memberId, $limits->concurrentCommands, $cancellation);
        try {
            return $this->inPlace($memberId, $limits, $callId, $timeoutSeconds, $fields, $cancellation);
        } finally {
            $this->slots?->release($memberId);
        }
    }

    /**
     * @param array<string, mixed> $fields
     * @throws SandboxFailure
     */
    private function inPlace(int $memberId, SandboxLimits $limits, string $callId, int $timeoutSeconds, #[SensitiveParameter] array $fields, Cancellation $cancellation): CommandOutcome {
        try {
            $body = $this->call('exec', $memberId, $limits, $fields, $timeoutSeconds + self::EXTRA_SECONDS, $cancellation, $callId);
        } catch (CancelledException $e) {
            // spec: brief/agent-loop.md#устойчивость — a restart of the application leaves a command known by its key running
            if ($cancellation->isRequested() && !(isset($fields['keep']) && self::byShutdown($e))) {
                try {
                    $this->call('cancel', $memberId, $limits, [], self::EXTRA_SECONDS, new NullCancellation(), $callId);
                } catch (SandboxFailure) {
                    // The command may already be gone; the run is being cancelled either way.
                }
            }
            throw $e;
        }
        /** @var mixed $folder */
        $folder = $body['folder'] ?? null;
        return new CommandOutcome(
            self::int($body, 'exit_code'),
            self::string($body, 'stdout'),
            self::string($body, 'stderr'),
            ($body['timed_out'] ?? false) === true,
            ($body['over_quota'] ?? false) === true,
            self::int($body, 'duration_ms'),
            ($body['detached'] ?? false) === true,
            is_string($folder) ? $folder : null,
            ($body['folder_out'] ?? false) === true,
            ($body['folder_gone'] ?? false) === true,
        );
    }

    private static function byShutdown(\Throwable $e): bool {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof \OpenCCK\App\Agent\ShutdownException) {
                return true;
            }
        }
        return false;
    }

    public function read(int $memberId, SandboxLimits $limits, string $path, int $startLine, int $maxLines, Cancellation $cancellation): array {
        $body = $this->call('read', $memberId, $limits, ['path' => $path, 'start_line' => $startLine, 'max_lines' => $maxLines], self::FILE_TIMEOUT, $cancellation);
        return ['text' => self::string($body, 'text'), 'totalLines' => self::int($body, 'totalLines'), 'startLine' => self::int($body, 'startLine')];
    }

    public function write(int $memberId, SandboxLimits $limits, string $path, string $content, Cancellation $cancellation): void {
        $this->call('write', $memberId, $limits, ['path' => $path, 'content' => $content], self::FILE_TIMEOUT, $cancellation);
    }

    public function replace(int $memberId, SandboxLimits $limits, string $path, string $old, string $new, Cancellation $cancellation): void {
        $this->call('replace', $memberId, $limits, ['path' => $path, 'old' => $old, 'new' => $new], self::FILE_TIMEOUT, $cancellation);
    }

    public function edit(int $memberId, SandboxLimits $limits, string $path, array $edits, Cancellation $cancellation): array {
        $body = $this->call('edit', $memberId, $limits, ['path' => $path, 'edits' => array_map(static fn(\OpenCCK\TextEdit\Edit $e): array => $e->toArray(), $edits)], self::FILE_TIMEOUT, $cancellation);
        $spots = [];
        /** @var mixed $told */
        $told = $body['spots'] ?? null;
        /** @var mixed $spot */
        foreach (is_array($told) ? $told : [] as $spot) {
            if (is_array($spot)) {
                /** @var mixed $line */
                $line = $spot['line'] ?? null;
                /** @var mixed $count */
                $count = $spot['count'] ?? null;
                /** @var mixed $how */
                $how = $spot['how'] ?? null;
                if (is_int($line) && is_int($count) && is_string($how)) {
                    $spots[] = ['line' => $line, 'count' => $count, 'how' => $how];
                }
            }
        }
        return ['spots' => $spots, 'changed' => ($body['changed'] ?? null) === true];
    }

    public function look(int $holder, SandboxLimits $limits, string $command, string $cwd, int $timeoutSeconds, int $maxBytes, Cancellation $cancellation): array {
        $body = $this->call('look', $holder, $limits, ['command' => $command, 'cwd' => $cwd, 'timeout' => $timeoutSeconds, 'max_bytes' => $maxBytes], $timeoutSeconds + self::EXTRA_SECONDS, $cancellation);
        $out = base64_decode(self::string($body, 'out'), true);
        if ($out === false) {
            throw new SandboxFailure(t('sandbox.http_sandbox_client.pesochnitsa_vernula_neponyatnyy_otvet'));
        }
        return ['exitCode' => self::int($body, 'exit_code'), 'out' => $out, 'cut' => ($body['cut'] ?? false) === true, 'timedOut' => ($body['timed_out'] ?? false) === true];
    }

    public function open(int $holder, SandboxLimits $limits, string $path, int $maxBytes, Cancellation $cancellation): array {
        try {
            $response = $this->http->request($this->streamFetchRequest($holder, $limits, $path, $maxBytes), $cancellation);
            if ($response->getStatus() !== 200) {
                throw new SandboxFailure(self::error(buffer($response->getBody(), $cancellation)));
            }
        } catch (HttpException) {
            throw new SandboxFailure(t('sandbox.http_sandbox_client.pesochnitsa_nedostupna'), SandboxFailure::UNREACHABLE);
        }
        return [$response->getBody(), max(0, (int) ($response->getHeader('content-length') ?? '0'))];
    }

    public function usage(int $memberId, SandboxLimits $limits, Cancellation $cancellation): int {
        $body = $this->call('usage', $memberId, $limits, [], self::FILE_TIMEOUT, $cancellation);
        /** @var mixed $bytes */
        $bytes = $body['bytes'] ?? 0;
        return is_int($bytes) && $bytes > 0 ? $bytes : 0;
    }

    public function memory(int $holder, SandboxLimits $limits, Cancellation $cancellation): ?array {
        /** @var mixed $memory */
        $memory = $this->call('usage', $holder, $limits, [], self::FILE_TIMEOUT, $cancellation)['memory'] ?? null;
        /** @var mixed $used */
        $used = is_array($memory) ? $memory['used'] ?? null : null;
        /** @var mixed $limit */
        $limit = is_array($memory) ? $memory['limit'] ?? null : null;
        return is_int($used) ? ['used' => $used, 'limit' => is_int($limit) ? $limit : null] : null;
    }

    public function list(int $memberId, SandboxLimits $limits, string $path, int $depth, Cancellation $cancellation): array {
        $body = $this->call('list', $memberId, $limits, ['path' => $path, 'depth' => $depth], self::FILE_TIMEOUT, $cancellation);
        $list = isset($body['entries']) && is_array($body['entries']) ? $body['entries'] : [];
        $entries = [];
        foreach (array_keys($list) as $index) {
            $entry = self::entry($list[$index]);
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }
        return $entries;
    }

    /**
     * spec: brief/agent-loop.md#файлы-между-ядром-песочницей-и-чатом — a made file goes as it is, by the stream: base64 inside JSON took the
     * executor past its memory on a video of tens of MB, and it fell
     */
    public function put(int $memberId, SandboxLimits $limits, string $path, string $bytes, Cancellation $cancellation): void {
        $this->streamPut($memberId, $limits, $path, \Amp\Http\Client\BufferedContent::fromString($bytes, 'application/octet-stream'), $cancellation);
    }

    /**
     * spec: brief/agent-loop.md#файлы-между-ядром-песочницей-и-чатом — a file is read by the stream: the executor keeps no copy of it in memory, the
     * bytes are gathered here
     */
    public function fetch(int $memberId, SandboxLimits $limits, string $path, int $maxBytes, Cancellation $cancellation): string {
        $request = $this->streamFetchRequest($memberId, $limits, $path, $maxBytes);
        try {
            $response = $this->http->request($request, $cancellation);
            $bytes = buffer($response->getBody(), $cancellation);
        } catch (HttpException) {
            throw new SandboxFailure(t('sandbox.http_sandbox_client.pesochnitsa_nedostupna'), SandboxFailure::UNREACHABLE);
        }
        if ($response->getStatus() !== 200) {
            throw new SandboxFailure(self::error($bytes));
        }
        return $bytes;
    }

    private function streamFetchRequest(int $memberId, SandboxLimits $limits, string $path, int $maxBytes): Request {
        $request = new Request($this->url . '/stream/fetch', 'POST', json_encode(self::payload($memberId, $limits, ['path' => $path, 'max_bytes' => $maxBytes]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $request->setHeader('authorization', 'Bearer ' . $this->token);
        $request->setHeader('content-type', 'application/json');
        $request->setTransferTimeout(self::STREAM_TIMEOUT);
        $request->setInactivityTimeout(self::FILE_TIMEOUT);
        // an answer of an error is a short JSON; the file itself is not larger than asked
        $request->setBodySizeLimit(max($maxBytes, 65536));
        return $request;
    }

    public function spawn(int $memberId, SandboxLimits $limits, string $command, #[SensitiveParameter] array $env, Cancellation $cancellation): string {
        $body = $this->call('spawn', $memberId, $limits, ['command' => $command, 'env' => (object) $env], self::FILE_TIMEOUT, $cancellation);
        $session = self::string($body, 'session');
        if ($session === '') {
            throw new SandboxFailure(t('sandbox.http_sandbox_client.pesochnitsa_vernula_neponyatnyy_otvet'));
        }
        return $session;
    }

    public function send(int $memberId, SandboxLimits $limits, string $session, string $data, Cancellation $cancellation): void {
        $this->call('send', $memberId, $limits, ['session' => $session, 'data' => $data], self::FILE_TIMEOUT, $cancellation);
    }

    public function receive(int $memberId, SandboxLimits $limits, string $session, int $wait, Cancellation $cancellation): array {
        $wait = max(0, min(25, $wait));
        $body = $this->call('receive', $memberId, $limits, ['session' => $session, 'wait' => $wait], $wait + self::EXTRA_SECONDS, $cancellation);
        /** @var mixed $exit */
        $exit = $body['exit_code'] ?? null;
        return [
            'stdout' => self::string($body, 'stdout'),
            'exited' => ($body['exited'] ?? false) === true,
            'exitCode' => is_int($exit) ? $exit : null,
            'stderr' => self::string($body, 'stderr'),
        ];
    }

    public function close(int $memberId, SandboxLimits $limits, string $session): void {
        try {
            $this->call('close', $memberId, $limits, ['session' => $session], self::EXTRA_SECONDS, new NullCancellation());
        } catch (SandboxFailure) {
            // already gone
        }
    }

    /** spec: brief/agent-loop.md#службы-песочницы */
    public function daemonStart(int $holder, SandboxLimits $limits, string $name, string $command, string $cwd, #[SensitiveParameter] array $env, int $logBytes, int $memoryBytes, array $ports, Cancellation $cancellation): int {
        $body = $this->call('daemon_start', $holder, $limits, ['name' => $name, 'command' => $command, 'cwd' => $cwd, 'env' => (object) $env, 'log_bytes' => $logBytes, 'memory_bytes' => $memoryBytes, 'ports' => implode(',', $ports)], self::FILE_TIMEOUT, $cancellation);
        /** @var mixed $pid */
        $pid = $body['pid'] ?? null;
        return is_int($pid) ? $pid : throw new SandboxFailure(t('sandbox.http_sandbox_client.pesochnitsa_vernula_neponyatnyy_otvet'));
    }

    public function daemonStop(int $holder, SandboxLimits $limits, string $name, Cancellation $cancellation): bool {
        return ($this->call('daemon_stop', $holder, $limits, ['name' => $name], self::EXTRA_SECONDS, $cancellation)['stopped'] ?? false) === true;
    }

    public function daemonList(?int $holder, SandboxLimits $limits, Cancellation $cancellation): array {
        $body = $this->call('daemon_list', $holder ?? 0, $limits, ['all' => $holder === null ? 1 : 0], self::FILE_TIMEOUT, $cancellation);
        $found = [];
        /** @var mixed $rows */
        $rows = $body['daemons'] ?? null;
        /** @var mixed $row */
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            /** @var mixed $h */
            $h = $row['holder'] ?? null;
            /** @var mixed $name */
            $name = $row['name'] ?? null;
            /** @var mixed $pid */
            $pid = $row['pid'] ?? null;
            /** @var mixed $running */
            $running = $row['running'] ?? null;
            /** @var mixed $started */
            $started = $row['started'] ?? null;
            /** @var mixed $code */
            $code = $row['exit_code'] ?? null;
            /** @var mixed $state */
            $state = $row['port_state'] ?? null;
            if (!is_int($h) || !is_string($name) || !is_int($pid) || !is_bool($running) || !is_int($started)) {
                continue;
            }
            $found[] = ['holder' => $h, 'name' => $name, 'pid' => $pid, 'running' => $running, 'exit_code' => is_int($code) ? $code : null, 'started' => $started, 'port_state' => is_string($state) ? $state : 'none'];
        }
        return $found;
    }

    public function daemonCalls(int $wait, Cancellation $cancellation): array {
        $body = $this->call('daemon_calls', 0, new SandboxLimits(1, 1, 1, 0, 1), ['wait' => $wait], $wait + self::EXTRA_SECONDS, $cancellation);
        /** @var mixed $rows */
        $rows = $body['calls'] ?? null;
        $found = [];
        /** @var mixed $row */
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            /** @var mixed $id */
            $id = $row['id'] ?? null;
            /** @var mixed $holder */
            $holder = $row['holder'] ?? null;
            /** @var mixed $name */
            $name = $row['name'] ?? null;
            /** @var mixed $method */
            $method = $row['method'] ?? null;
            /** @var mixed $params */
            $params = $row['params'] ?? null;
            if (is_string($id) && is_int($holder) && is_string($name) && is_string($method) && is_array($params)) {
                /** @var array<string, mixed> $params */
                $found[] = ['id' => $id, 'holder' => $holder, 'name' => $name, 'method' => $method, 'params' => $params];
            }
        }
        return $found;
    }

    public function daemonAnswer(string $call, array $answer, Cancellation $cancellation): void {
        $this->call('daemon_answer', 0, new SandboxLimits(1, 1, 1, 0, 1), ['call' => $call, 'answer' => json_encode($answer, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)], self::FILE_TIMEOUT, $cancellation);
    }

    public function daemonLog(int $holder, SandboxLimits $limits, string $name, int $bytes, Cancellation $cancellation): string {
        /** @var mixed $text */
        $text = $this->call('daemon_log', $holder, $limits, ['name' => $name, 'bytes' => $bytes], self::FILE_TIMEOUT, $cancellation)['text'] ?? '';
        return is_string($text) ? $text : '';
    }

    public function forwardOpen(int $memberId, SandboxLimits $limits, string $name, string $host, int $port, int $ttlSeconds, #[SensitiveParameter] array $door, Cancellation $cancellation): array {
        $body = $this->call('forward_open', $memberId, $limits, [
            'name' => $name,
            'host' => $host,
            'port' => $port,
            'ttl' => $ttlSeconds,
            'door_host' => $door['host'],
            'door_port' => $door['port'],
            'door_login' => $door['login'],
            'door_password' => $door['password'],
        ], self::EXTRA_SECONDS, $cancellation);
        $id = self::string($body, 'id');
        $socket = self::string($body, 'socket');
        if ($id === '' || $socket === '') {
            throw new SandboxFailure(t('sandbox.http_sandbox_client.pesochnitsa_vernula_neponyatnyy_otvet'));
        }
        return ['id' => $id, 'socket' => $socket];
    }

    public function forwardClose(int $memberId, SandboxLimits $limits, string $id): bool {
        try {
            $body = $this->call('forward_close', $memberId, $limits, ['forward' => $id], self::EXTRA_SECONDS, new NullCancellation());
        } catch (SandboxFailure) {
            return false;
        }
        return ($body['closed'] ?? false) === true;
    }

    public function closeAll(int $memberId, SandboxLimits $limits): void {
        try {
            $this->call('close_all', $memberId, $limits, [], self::EXTRA_SECONDS, new NullCancellation());
        } catch (SandboxFailure) {
            // nothing to close, or an executor before this operation: the idle ones die by themselves
        }
    }
    /**
     * The working folders of all members as tar.gz into $file, streamed: for the archive of the agent.
     *
     * spec: brief/operations.md#экспорт-и-импорт-агента — the working folders go into the archive through the executor
     * @throws SandboxFailure
     */
    public function archive(string $file, Cancellation $cancellation): void {
        $request = new Request($this->url . '/archive', 'POST');
        $request->setHeader('authorization', 'Bearer ' . $this->token);
        $request->setTransferTimeout(self::ARCHIVE_TIMEOUT);
        $request->setInactivityTimeout(self::FILE_TIMEOUT);
        $request->setBodySizeLimit(self::ARCHIVE_BYTES);
        $out = \Amp\File\openFile($file, 'w');
        try {
            $response = $this->http->request($request, $cancellation);
            if ($response->getStatus() !== 200) {
                throw new SandboxFailure(self::error(buffer($response->getBody())));
            }
            \Amp\ByteStream\pipe($response->getBody(), $out, $cancellation);
        } catch (HttpException) {
            throw new SandboxFailure(t('sandbox.http_sandbox_client.pesochnitsa_nedostupna'), SandboxFailure::UNREACHABLE);
        } finally {
            $out->close();
        }
    }

    /**
     * The working folders back from a tar.gz of archive(), unpacked over the workspace by the executor.
     *
     * spec: brief/operations.md#экспорт-и-импорт-агента — a full import brings the working folders back
     * @throws SandboxFailure
     */
    public function unarchive(string $file, Cancellation $cancellation): void {
        $request = new Request($this->url . '/unarchive', 'POST', \Amp\Http\Client\StreamedContent::fromFile($file));
        $request->setHeader('authorization', 'Bearer ' . $this->token);
        $request->setHeader('content-type', 'application/gzip');
        $request->setTransferTimeout(self::ARCHIVE_TIMEOUT);
        $request->setInactivityTimeout(self::ARCHIVE_TIMEOUT);
        try {
            $response = $this->http->request($request, $cancellation);
            $text = buffer($response->getBody());
        } catch (HttpException) {
            throw new SandboxFailure(t('sandbox.http_sandbox_client.pesochnitsa_nedostupna'), SandboxFailure::UNREACHABLE);
        }
        if ($response->getStatus() !== 200) {
            throw new SandboxFailure(self::error($text));
        }
    }

    /** The executor's error text of a JSON answer, or a general one. */
    private static function error(string $text): string {
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($text, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $decoded = null;
        }
        /** @var mixed $error */
        $error = is_array($decoded) ? ($decoded['error'] ?? null) : null;
        return is_string($error) && $error !== '' ? $error : t('sandbox.http_sandbox_client.pesochnitsa_nedostupna');
    }

    /** a file of any size goes through a stream; an hour is enough for gigabytes inside the host */
    private const STREAM_TIMEOUT = 3600;

    public function fetchTo(int $memberId, SandboxLimits $limits, string $path, int $maxBytes, string $localFile, Cancellation $cancellation): int {
        $request = $this->streamFetchRequest($memberId, $limits, $path, $maxBytes);
        $out = \Amp\File\openFile($localFile, 'w');
        try {
            $response = $this->http->request($request, $cancellation);
            if ($response->getStatus() !== 200) {
                throw new SandboxFailure(self::error(buffer($response->getBody())));
            }
            \Amp\ByteStream\pipe($response->getBody(), $out, $cancellation);
        } catch (HttpException) {
            throw new SandboxFailure(t('sandbox.http_sandbox_client.pesochnitsa_nedostupna'), SandboxFailure::UNREACHABLE);
        } finally {
            $out->close();
        }
        $size = filesize($localFile);
        return $size === false ? 0 : $size;
    }

    public function putFrom(int $memberId, SandboxLimits $limits, string $path, string $localFile, Cancellation $cancellation): void {
        $this->streamPut($memberId, $limits, $path, \Amp\Http\Client\StreamedContent::fromFile($localFile), $cancellation);
    }

    private function streamPut(int $memberId, SandboxLimits $limits, string $path, \Amp\Http\Client\HttpContent $content, Cancellation $cancellation): void {
        $request = new Request($this->url . '/stream/put', 'POST', $content);
        $request->setHeader('authorization', 'Bearer ' . $this->token);
        $request->setHeader('content-type', 'application/octet-stream');
        $request->setHeader('x-sandbox-call', json_encode(self::payload($memberId, $limits, ['path' => $path]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $request->setTransferTimeout(self::STREAM_TIMEOUT);
        $request->setInactivityTimeout(self::FILE_TIMEOUT);
        try {
            $response = $this->http->request($request, $cancellation);
            $text = buffer($response->getBody());
        } catch (HttpException) {
            throw new SandboxFailure(t('sandbox.http_sandbox_client.pesochnitsa_nedostupna'), SandboxFailure::UNREACHABLE);
        }
        if ($response->getStatus() !== 200) {
            throw new SandboxFailure(self::error($text));
        }
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private static function payload(int $memberId, SandboxLimits $limits, array $fields, string $callId = ''): array {
        return ['member_id' => $memberId, 'call_id' => $callId, 'limits' => [
            'disk_bytes' => $limits->diskBytes,
            'processes' => $limits->processes,
            'cpu_seconds' => $limits->cpuSeconds,
            'memory_bytes' => $limits->memoryBytes,
            'concurrent_commands' => $limits->concurrentCommands,
        ]] + $fields;
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     * @throws SandboxFailure
     * @throws CancelledException when $cancellation is requested
     */
    private function call(string $operation, int $memberId, SandboxLimits $limits, array $fields, int $timeoutSeconds, Cancellation $cancellation, string $callId = ''): array {
        $payload = self::payload($memberId, $limits, $fields, $callId);
        $request = new Request($this->url . '/v1/' . $operation, 'POST', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        $request->setHeader('authorization', 'Bearer ' . $this->token);
        $request->setHeader('content-type', 'application/json');
        $request->setTransferTimeout($timeoutSeconds);
        $request->setInactivityTimeout($timeoutSeconds);
        // a fetched file of 25 MB in base64 with its JSON
        $request->setBodySizeLimit(40 * 1024 * 1024);

        try {
            $response = $this->http->request($request, new CompositeCancellation($cancellation, new TimeoutCancellation($timeoutSeconds + 1)));
            $text = buffer($response->getBody());
        } catch (CancelledException $e) {
            if ($cancellation->isRequested()) {
                throw $e;
            }
            throw new SandboxFailure(t('sandbox.http_sandbox_client.pesochnitsa_ne_otvetila_vovremya'));
        } catch (HttpException) {
            throw new SandboxFailure(t('sandbox.http_sandbox_client.pesochnitsa_nedostupna'), SandboxFailure::UNREACHABLE);
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new SandboxFailure(t('sandbox.http_sandbox_client.pesochnitsa_vernula_neponyatnyy_otvet'));
        }
        if (!is_array($decoded)) {
            throw new SandboxFailure(t('sandbox.http_sandbox_client.pesochnitsa_vernula_neponyatnyy_otvet'));
        }
        $body = array_combine(array_map('strval', array_keys($decoded)), array_values($decoded));
        if (($body['ok'] ?? false) !== true) {
            $error = self::string($body, 'error');
            throw new SandboxFailure($error !== '' ? $error : t('sandbox.http_sandbox_client.pesochnitsa_otkazala'));
        }
        return $body;
    }

    /** @param array<string, mixed> $body */
    private static function int(array $body, string $key): int {
        return isset($body[$key]) && is_int($body[$key]) ? $body[$key] : 0;
    }

    /** @param array<string, mixed> $body */
    private static function string(array $body, string $key): string {
        return isset($body[$key]) && is_string($body[$key]) ? $body[$key] : '';
    }

    /** @return array{path: string, type: string, size: int, modified?: int}|null */
    private static function entry(mixed $entry): ?array {
        if (!is_array($entry) || !isset($entry['path'], $entry['type'], $entry['size'])) {
            return null;
        }
        if (!is_string($entry['path']) || !is_string($entry['type']) || !is_int($entry['size'])) {
            return null;
        }
        $out = ['path' => $entry['path'], 'type' => $entry['type'], 'size' => $entry['size']];
        // an executor of an older build gives no time
        if (isset($entry['modified']) && is_int($entry['modified'])) {
            $out['modified'] = $entry['modified'];
        }
        return $out;
    }
}
