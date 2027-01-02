<?php

declare(strict_types=1);

namespace OpenCCK\Sandbox;

use Amp\DeferredCancellation;
use Amp\Http\HttpStatus;
use Amp\Http\Server\Request as HttpRequest;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SensitiveParameter;
use Throwable;

use function Mercurius\I18n\t;

/**
 * The executor's HTTP API. POST /v1/<operation> with a JSON body and a bearer token; GET /health without one.
 * Refusals keep their text for the model; anything unexpected becomes a generic error, the class goes to the log.
 *
 * spec: brief/agent-loop.md#исполнитель — executor behind a token, only the sandbox network
 */
final class ExecutorServer implements RequestHandler {
    /** folders the archive of the working folders leaves out, by name at any depth */
    /**
     * the libraries of an installed MCP (its home is p8xxxxx, installs start at 800000): PHP's vendor too, which a
     * member's own project keeps; the next start builds them again
     *
     * spec: brief/operations.md#экспорт-и-импорт-агента
     */
    public const ARCHIVE_SKIPPED_MCP = ['./p8?????/releases/*/vendor'];
    private const ARCHIVE_SKIPPED = ['node_modules', '__pycache__', '.venv', 'venv', 'site-packages', '.cache', '.npm', '.tox', '.nox', '.pytest_cache', '.mypy_cache', '.ruff_cache'];

    /**
     * the versions of Node a holder installed, by place and not by name: a folder of that name deeper in a project is
     * the project's own; the file with the version stays, `node-install` brings the version back
     *
     * spec: brief/agent-loop.md#версии-nodejs
     */
    private const ARCHIVE_SKIPPED_HERE = ['/.node', '/p*/.node', '/p*/projects/*/.node'];

    /** a file of 25 MB in base64 with its JSON: files the agent receives and sends go through here */
    private const MAX_BODY = 40 * 1024 * 1024;

    /** @var array<string, DeferredCancellation> running exec calls by call id */
    private array $running = [];

    public function __construct(
        #[SensitiveParameter] private readonly string $token,
        private readonly Workspace $workspace,
        private readonly Runner $runner,
        private readonly FileStore $files,
        private readonly LoggerInterface $logger = new NullLogger(),
        /** long-lived processes; null — the streaming API is off */
        private readonly ?Streams $streams = null,
        /** forwards of machine ports; null — off */
        private readonly ?Forwards $forwards = null,
        /** daemons of the contexts; null — off */
        private readonly ?Daemons $daemons = null,
        /** the entrance of daemons; null — off */
        private readonly ?DaemonEntrance $entrance = null,
        /** commands known by a key: in the background, and answers nobody took; null — off */
        private readonly ?KeptCommands $kept = null,
    ) {}

    public function handleRequest(HttpRequest $request): Response {
        $path = $request->getUri()->getPath();
        if ($path === '/health') {
            return self::json(HttpStatus::OK, ['ok' => true, 'host_files' => $this->hostFiles()]);
        }
        // Members' commands share this network namespace and connect over loopback; the core never does.
        $peer = $request->getClient()->getRemoteAddress()->toString();
        if (str_starts_with($peer, '127.') || str_starts_with($peer, '[::1]')) {
            return self::json(HttpStatus::FORBIDDEN, ['ok' => false, 'error' => t('sandbox.executor_server.net_dostupa')]);
        }
        if ($request->getMethod() === 'POST' && ($path === '/archive' || $path === '/unarchive')) {
            if (!hash_equals('Bearer ' . $this->token, $request->getHeader('authorization') ?? '')) {
                return self::json(HttpStatus::UNAUTHORIZED, ['ok' => false, 'error' => t('sandbox.executor_server.net_dostupa')]);
            }
            return $path === '/archive' ? $this->archive() : $this->unarchive($request);
        }
        if ($request->getMethod() === 'POST' && ($path === '/stream/fetch' || $path === '/stream/put')) {
            if (!hash_equals('Bearer ' . $this->token, $request->getHeader('authorization') ?? '')) {
                return self::json(HttpStatus::UNAUTHORIZED, ['ok' => false, 'error' => t('sandbox.executor_server.net_dostupa')]);
            }
            try {
                return $path === '/stream/fetch' ? $this->streamFetch($request) : $this->streamPut($request);
            } catch (SandboxError $e) {
                return self::json($e->status, ['ok' => false, 'error' => $e->getMessage()]);
            } catch (Throwable $e) {
                $this->logger->error('Executor failed', ['error' => $e::class]);
                return self::json(HttpStatus::INTERNAL_SERVER_ERROR, ['ok' => false, 'error' => t('sandbox.executor_server.vnutrennyaya_oshibka_pesochnitsy')]);
            }
        }
        if ($request->getMethod() !== 'POST' || !str_starts_with($path, '/v1/')) {
            return self::json(HttpStatus::NOT_FOUND, ['ok' => false, 'error' => t('sandbox.executor_server.net_takoy_operatsii')]);
        }
        if (!hash_equals('Bearer ' . $this->token, $request->getHeader('authorization') ?? '')) {
            return self::json(HttpStatus::UNAUTHORIZED, ['ok' => false, 'error' => t('sandbox.executor_server.net_dostupa')]);
        }

        try {
            $request->getBody()->increaseSizeLimit(self::MAX_BODY);
            $parsed = Request::parse(substr($path, 4), $request->getBody()->buffer());
            return self::json(HttpStatus::OK, ['ok' => true] + $this->dispatch($parsed));
        } catch (SandboxError $e) {
            return self::json($e->status, ['ok' => false, 'error' => $e->getMessage()]);
        } catch (Throwable $e) {
            $this->logger->error('Executor failed', ['error' => $e::class]);
            return self::json(HttpStatus::INTERNAL_SERVER_ERROR, ['ok' => false, 'error' => t('sandbox.executor_server.vnutrennyaya_oshibka_pesochnitsy')]);
        }
    }

    /**
     * The working folders of all members as tar.gz, a stream: for the archive of the agent. Read as root, the
     * ownership of every file kept; dependencies and caches stay out, they are installed again.
     *
     * ref: references/hermes-agent/hermes_cli/backup.py@e96221fa:L79-L97 (_EXCLUDED_DIRS) — the same dependency and cache
     *      folders; .git is kept here, a member's repository may hold work not pushed anywhere
     *
     * spec: brief/operations.md#экспорт-и-импорт-агента — the working folders go into the archive through the executor
     */
    private function archive(): Response {
        $excluded = array_map(static fn(string $name): string => '--exclude=' . $name, [...self::ARCHIVE_SKIPPED, ...self::ARCHIVE_SKIPPED_MCP]);
        // found here and named exactly: a `*` of tar would match any depth
        foreach (self::ARCHIVE_SKIPPED_HERE as $place) {
            $found = glob($this->workspace->root . $place);
            foreach ($found === false ? [] : $found as $path) {
                $excluded[] = '--exclude=.' . substr($path, strlen($this->workspace->root));
            }
        }
        $process = \Amp\Process\Process::start(['tar', '--numeric-owner', ...$excluded, '-czf', '-', '-C', $this->workspace->root, '.']);
        \Amp\async(static function () use ($process): void {
            \Amp\ByteStream\buffer($process->getStderr());
            $process->join();
        })->ignore();
        return new Response(HttpStatus::OK, ['content-type' => 'application/gzip'], $process->getStdout());
    }

    /**
     * The working folders back from a tar.gz of archive(): unpacked over /workspace with their owners.
     *
     * spec: brief/operations.md#экспорт-и-импорт-агента — a full import brings the working folders back
     */
    private function unarchive(HttpRequest $request): Response {
        $request->getBody()->increaseSizeLimit(8 * 1024 * 1024 * 1024);
        $process = \Amp\Process\Process::start(['tar', '--numeric-owner', '-xzf', '-', '-C', $this->workspace->root]);
        try {
            \Amp\ByteStream\pipe($request->getBody(), $process->getStdin());
            $process->getStdin()->close();
            $error = \Amp\ByteStream\buffer($process->getStderr());
            $code = $process->join();
        } catch (Throwable $e) {
            $process->kill();
            $this->logger->error('Workspace not unpacked', ['error' => $e::class]);
            return self::json(HttpStatus::INTERNAL_SERVER_ERROR, ['ok' => false, 'error' => t('sandbox.executor_server.vnutrennyaya_oshibka_pesochnitsy')]);
        }
        return $code === 0
            ? self::json(HttpStatus::OK, ['ok' => true])
            : self::json(HttpStatus::INTERNAL_SERVER_ERROR, ['ok' => false, 'error' => mb_substr(trim($error), 0, 500)]);
    }

    /**
     * A file of a folder as the body of the answer, read as it is sent: the call is JSON as in /v1/fetch, the answer is
     * the bytes with their length.
     *
     * spec: brief/channels.md#личные-сообщения-участникам — files of any size, the limit is the messenger's
     */
    private function streamFetch(HttpRequest $request): Response {
        $call = Request::parse('fetch', $request->getBody()->buffer());
        [$process, $size] = $this->files->openRead($call->memberId, $call->limits, $call->string('path'), $call->int('max_bytes', 1, 1, PHP_INT_MAX));
        \Amp\async(static function () use ($process): void {
            \Amp\ByteStream\buffer($process->getStderr());
            $process->join();
        })->ignore();
        return new Response(HttpStatus::OK, ['content-type' => 'application/octet-stream', 'content-length' => (string) $size], $process->getStdout());
    }

    /**
     * A file into a folder from the body of the call: what and where in the header x-sandbox-call (JSON as in
     * /v1/write), the bytes in the body with their length.
     */
    private function streamPut(HttpRequest $request): Response {
        $call = Request::parse('write', $request->getHeader('x-sandbox-call') ?? '');
        $size = (int) ($request->getHeader('content-length') ?? '-1');
        if ($size < 0) {
            throw new SandboxError(t('sandbox.files.stream_no_length'), 400);
        }
        $request->getBody()->increaseSizeLimit($size);
        $this->files->writeFrom($call->memberId, $call->limits, $call->string('path'), $request->getBody(), $size);
        return self::json(HttpStatus::OK, ['ok' => true]);
    }

    /**
     * The output is bytes, not text: names of files are any bytes.
     *
     * spec: brief/agent-loop.md#чтение-папки-для-человека
     *
     * @return array<string, mixed>
     * @throws SandboxError
     */
    private function look(Request $request): array {
        $seen = $this->files->look(
            $request->memberId,
            $request->limits,
            $request->string('command'),
            $request->string('cwd', '.'),
            max(1, $request->int('timeout', 30, 1, 60)),
            max(1, $request->int('max_bytes', Files::LOOK_MAX, 1, Files::LOOK_MAX)),
        );
        return ['exit_code' => $seen['exitCode'], 'out' => base64_encode($seen['out']), 'cut' => $seen['cut'], 'timed_out' => $seen['timedOut']];
    }

    /**
     * @return array<string, mixed>
     * @throws SandboxError
     */
    private function dispatch(Request $request): array {
        $id = $request->memberId;
        $limits = $request->limits;
        return match ($request->operation) {
            'exec' => $this->exec($request),
            'read' => $this->files->read($id, $limits, $request->string('path'), $request->int('start_line', 1, -1_000_000_000, PHP_INT_MAX), $request->int('max_lines', 500, 1, 2000)),
            'write' => $this->write($request),
            'replace' => $this->replace($request),
            'edit' => $this->files->edit($id, $limits, $request->string('path'), $request->edits()),
            'list' => ['entries' => $this->files->list($id, $limits, $request->string('path', '.'), $request->int('depth', 1, 1, Files::DEPTH_MAX))],
            'look' => $this->look($request),
            'usage' => ['bytes' => $this->files->usage($id), 'memory' => (new ContainerMemory())->read()],
            'fetch' => ['content' => base64_encode($this->files->fetch($id, $limits, $request->string('path'), $request->int('max_bytes', 5_000_000, 1, Files::FETCH_MAX)))],
            'cancel' => ['cancelled' => $this->cancel($request->callId)],
            // spec: brief/agent-loop.md#потоковый-api-исполнителя — the streaming API: a process lives between the calls
            'spawn' => ['session' => $this->streams()->spawn($id, $limits, $request->string('command'), $this->workspace->resolve($id, $request->string('cwd', '.')), $request->env())],
            'send' => $this->send($request),
            'receive' => $this->streams()->receive($id, $request->string('session'), max(1, $request->int('max_bytes', Streams::RECEIVE_MAX, 1, Streams::RECEIVE_MAX)), (float) $request->int('wait', 20, 0, Streams::WAIT_MAX)),
            'close' => ['closed' => $this->streams()->close($id, $request->string('session'))],
            'close_all' => ['closed' => $this->streams()->closeAll($id)],
            // spec: brief/connections.md#сеть-через-машину — a relay of the member on a socket in their folder
            'forward_open' => $this->forwards()->open($id, $limits, $request->string('name'), $request->string('host'), $request->int('port', 0, 1, 65535), $request->int('ttl', 3600, 60, Forwards::TTL_MAX), [
                'host' => $request->string('door_host'),
                'port' => $request->int('door_port', 0, 1, 65535),
                'login' => $request->string('door_login'),
                'password' => $request->string('door_password'),
            ]),
            'forward_close' => ['closed' => $this->forwards()->close($id, $request->string('forward'))],
            'forward_list' => ['forwards' => $this->forwards()->of($id)],
            // spec: brief/agent-loop.md#службы-песочницы — long-lived processes the application keeps
            'daemon_start' => $this->daemons()->start($id, $limits, $request->string('name'), $request->string('command'), $this->workspace->resolve($id, $request->string('cwd', '.')), $request->env(), $request->int('log_bytes', 1_048_576, 10_000, 100_000_000), $request->int('memory_bytes', 0, 0, PHP_INT_MAX), array_values(array_map('intval', array_filter(explode(',', $request->string('ports', '')), 'ctype_digit')))),
            'daemon_stop' => ['stopped' => $this->daemons()->stop($id, $request->string('name'))],
            'daemon_list' => ['daemons' => $this->daemons()->list($request->int('all', 0, 0, 1) === 1 ? null : $id), 'ports' => $this->daemons()->ports()],
            'daemon_log' => ['text' => $this->daemons()->tail($id, $limits, $request->string('name'), $request->int('bytes', 20_000, 1, 200_000))],
            // spec: brief/agent-loop.md#точка-входа-служб — the calls of daemons go to the application, its answers back
            'daemon_calls' => ['calls' => $this->entrance()->take((float) $request->int('wait', 20, 0, 25))],
            'daemon_answer' => ['answered' => $this->entrance()->answer($request->string('call'), self::answerOf($request->string('answer')))],
            // spec: brief/agent-loop.md#фоновые-команды — a command by the key of the application
            'command_state' => $this->kept()->state($request->string('key'), $id, $request->int('wait', 0, 0, 25), $request->int('bytes', 0, 0, 200_000), $request->int('adopt', 0, 0, 1) === 1),
            'command_ended' => ['commands' => $this->kept()->ended($request->int('wait', 20, 0, 25))],
            'command_stop' => ['stopped' => $this->kept()->stop($request->string('key'), $id)],
            'command_forget' => $this->forget($request),
            default => throw new SandboxError(t('sandbox.executor_server.net_takoy_operatsii'), 404),
        };
    }

    /** @return array<string, int|string|bool> */
    private function exec(Request $request): array {
        $cwd = $this->workspace->resolve($request->memberId, $request->string('cwd', '.'));
        $env = $request->env();
        CommandRunner::checkEnv($env);
        $deferred = new DeferredCancellation();
        if ($request->callId !== '') {
            $this->running[$request->callId] = $deferred;
        }
        $timeout = max(1, $request->int('timeout', 120, 1, 600));
        $key = $request->string('keep', '');
        try {
            if ($key !== '' && $this->kept !== null) {
                return $this->kept->run($key, $request->memberId, $request->limits, $request->string('command'), $cwd, $env, $timeout, $request->int('detach', 0, 0, 1) === 1, max(1, $request->int('life', 3600, 1, KeptCommands::LIFE_MAX)), $deferred->getCancellation());
            }
            return $this->runner->run(
                $request->memberId,
                $request->limits,
                $request->string('command'),
                $cwd,
                $timeout,
                null,
                $deferred->getCancellation(),
                $env,
            )->toArray();
        } finally {
            unset($this->running[$request->callId]);
        }
    }

    /** @throws SandboxError */
    private function kept(): KeptCommands {
        return $this->kept ?? throw new SandboxError(t('sandbox.executor_server.net_takoy_operatsii'), 404);
    }

    /**
     * @return array<string, mixed>
     * @throws SandboxError
     */
    private function forget(Request $request): array {
        $this->kept()->forget($request->string('key'), $request->memberId);
        return [];
    }

    /** @throws SandboxError */
    private function forwards(): Forwards {
        return $this->forwards ?? throw new SandboxError(t('sandbox.executor_server.net_takoy_operatsii'), 404);
    }

    /** @throws SandboxError */
    private function entrance(): DaemonEntrance {
        return $this->entrance ?? throw new SandboxError(t('sandbox.executor_server.net_takoy_operatsii'), 404);
    }

    /** @return array<string, mixed> */
    private static function answerOf(string $json): array {
        /** @var mixed $decoded */
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'error' => 'no answer'];
        }
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /** @throws SandboxError */
    private function daemons(): Daemons {
        return $this->daemons ?? throw new SandboxError(t('sandbox.executor_server.net_takoy_operatsii'), 404);
    }

    private function streams(): Streams {
        return $this->streams ?? throw new SandboxError(t('sandbox.executor_server.net_takoy_operatsii'), 404);
    }

    /** @return array<string, mixed> */
    private function send(Request $request): array {
        $this->streams()->send($request->memberId, $request->string('session'), $request->string('data'));
        return [];
    }

    private function cancel(string $callId): bool {
        $deferred = $this->running[$callId] ?? null;
        $deferred?->cancel();
        return $deferred !== null;
    }

    /** @return array<string, mixed> */
    private function write(Request $request): array {
        // a binary file (a screenshot, a file from another agent) comes in base64: JSON carries text only
        $encoded = $request->string('content_base64', '');
        $content = $encoded === '' ? $request->string('content') : base64_decode($encoded, true);
        if ($content === false) {
            throw new SandboxError(sprintf(t('sandbox.request.ne_ukazano_pole'), 'content_base64'));
        }
        $this->files->write($request->memberId, $request->limits, $request->string('path'), $content);
        return [];
    }

    /** @return array<string, mixed> */
    private function replace(Request $request): array {
        $this->files->replace($request->memberId, $request->limits, $request->string('path'), $request->string('old'), $request->string('new'));
        return [];
    }

    /** @var array{int, int}|null the count and when it was taken */
    private ?array $hostFiles = null;

    /**
     * Files of the top of the workspace that belong to a user of the host: counted at most once in ten minutes, the
     * health check is asked every few seconds.
     *
     * spec: brief/agent-loop.md#раскладка-каталогов
     */
    private function hostFiles(): int {
        if ($this->hostFiles === null || time() - $this->hostFiles[1] > 600) {
            $this->hostFiles = [$this->workspace->hostFiles(), time()];
        }
        return $this->hostFiles[0];
    }

    /** @param array<string, mixed> $body */
    private static function json(int $status, array $body): Response {
        return new Response($status, ['content-type' => 'application/json; charset=utf-8'], json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
