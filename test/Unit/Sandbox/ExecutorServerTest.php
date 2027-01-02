<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Sandbox;

use Amp\Cancellation;
use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\PHPUnit\AsyncTestCase;
use League\Uri\Http;
use LogicException;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Sandbox\CommandResult;
use OpenCCK\Sandbox\ExecutorServer;
use OpenCCK\Sandbox\FileStore;
use OpenCCK\Sandbox\Runner;
use OpenCCK\Sandbox\SandboxError;
use OpenCCK\Sandbox\Workspace;

use function Amp\async;
use function Amp\ByteStream\buffer;
use function Amp\delay;

final class ExecutorServerTest extends AsyncTestCase {
    use \OpenCCK\Test\Support\TempDirs;

    private const TOKEN = 'test-token-0123456789';
    private const LIMITS = ['disk_bytes' => 100, 'processes' => 10, 'cpu_seconds' => 5, 'memory_bytes' => 1000, 'concurrent_commands' => 1];

    /** @var list<string> */
    public array $commands = [];

    private function server(?FileStore $files = null): ExecutorServer {
        $runner = new class($this) implements Runner {
            public function __construct(private readonly ExecutorServerTest $test) {}

            public function run(int $memberId, SandboxLimits $limits, string $command, string $cwd, int $timeoutSeconds, ?string $stdin, Cancellation $cancellation, array $env = []): CommandResult {
                $this->test->commands[] = $command . ' @' . $cwd . ($env === [] ? '' : ' env:' . implode(',', array_keys($env)));
                if ($command === 'wait') {
                    while (!$cancellation->isRequested()) {
                        delay(0.01);
                    }
                    return new CommandResult(137, '', '', cancelled: true);
                }
                return new CommandResult(0, 'out', 'err', durationMs: 5);
            }
        };
        $files ??= new class implements FileStore {
            public function fetch(int $memberId, SandboxLimits $limits, string $path, int $maxBytes): string {
                return '';
            }

            public function openRead(int $memberId, SandboxLimits $limits, string $path, int $maxBytes): array {
                throw new \OpenCCK\Sandbox\SandboxError('no streams here', 404);
            }

            public function writeFrom(int $memberId, SandboxLimits $limits, string $path, \Amp\ByteStream\ReadableStream $body, int $size): void {
            }

            public function read(int $memberId, SandboxLimits $limits, string $path, int $startLine, int $maxLines): array {
                throw new SandboxError('Не удалось прочитать x: нет файла', 404);
            }

            public function write(int $memberId, SandboxLimits $limits, string $path, string $content): void {
                throw new LogicException('boom /secret/path');
            }

            public function replace(int $memberId, SandboxLimits $limits, string $path, string $old, string $new): void {}

            public function edit(int $memberId, SandboxLimits $limits, string $path, array $edits): array {
                return ['spots' => [['line' => count($edits), 'count' => 1, 'how' => $edits[0]->old . '>' . $edits[0]->new]], 'changed' => true];
            }

            public function list(int $memberId, SandboxLimits $limits, string $path, int $depth): array {
                return [];
            }

            public function look(int $memberId, SandboxLimits $limits, string $command, string $cwd, int $timeoutSeconds, int $maxBytes): array {
                return ['exitCode' => 0, 'out' => "a\xff\0" . $command . '@' . $cwd . ' ' . $timeoutSeconds . ' ' . $maxBytes, 'cut' => true, 'timedOut' => false];
            }

            public function usage(int $memberId): int {
                return 42;
            }
        };
        return new ExecutorServer(self::TOKEN, new Workspace(), $runner, $files);
    }

    /**
     * @param array<string, mixed> $body
     * @param non-empty-string $method
     */
    private function request(string $path, array $body = [], ?string $token = self::TOKEN, string $method = 'POST'): Request {
        $headers = $token === null ? [] : ['authorization' => 'Bearer ' . $token];
        return new Request(
            $this->createMock(Client::class),
            $method,
            Http::new('http://sandbox:9000' . $path),
            $headers,
            $body === [] ? '' : json_encode($body, JSON_THROW_ON_ERROR),
        );
    }


    /** @return array<string, mixed> */
    private static function json(\Amp\Http\Server\Response $response): array {
        $decoded = json_decode(buffer($response->getBody()), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return array_combine(array_map('strval', array_keys($decoded)), array_values($decoded));
    }

    /** spec: brief/agent-loop.md#точечная-правка-файла-песочницы */
    public function testAnEditGoesToTheFiles(): void {
        $body = ['member_id' => 7, 'limits' => self::LIMITS, 'path' => 'x', 'edits' => [['old' => 'a', 'new' => 'b', 'all' => false], ['old' => 'c', 'new' => 'd']]];
        $answer = $this->server()->handleRequest($this->request('/v1/edit', $body));
        self::assertSame(['spots' => [['line' => 2, 'count' => 1, 'how' => 'a>b']], 'changed' => true], array_intersect_key(self::json($answer), ['spots' => 1, 'changed' => 1]));
        self::assertSame(400, $this->server()->handleRequest($this->request('/v1/edit', ['edits' => 'x'] + $body))->getStatus());
    }

    public function testTheWorkspacesGoOutAsAnArchiveAndComeBack(): void {
        // spec: brief/operations.md#экспорт-и-импорт-агента — the working folders go into the archive and come back from it
        $from = $this->tempDir('ws-from');
        $to = $this->tempDir('ws-to');
        mkdir($from . '/p7/notes', 0777, true);
        mkdir($to);
        file_put_contents($from . '/p7/notes/a.txt', 'заметка');
        mkdir($from . '/p7/app/node_modules/x', 0777, true);
        file_put_contents($from . '/p7/app/node_modules/x/index.js', 'deps');
        mkdir($from . '/p7/.cache/pip', 0777, true);
        file_put_contents($from . '/p7/.cache/pip/w', 'cache');
        // spec: brief/agent-loop.md#версии-nodejs — the versions of a holder stay out, a folder of that name in a project goes
        foreach (['/.node', '/p7/.node', '/p7/projects/3/.node', '/p7/projects/3/src/.node', '/p7/app/.node'] as $folder) {
            mkdir($from . $folder, 0777, true);
            file_put_contents($from . $folder . '/x', 'x');
        }
        $files = $this->createMock(FileStore::class);
        $runner = $this->createMock(Runner::class);

        self::assertSame(401, (new ExecutorServer(self::TOKEN, new Workspace($from), $runner, $files))->handleRequest($this->request('/archive', [], 'wrong'))->getStatus());
        $archive = buffer((new ExecutorServer(self::TOKEN, new Workspace($from), $runner, $files))->handleRequest($this->request('/archive'))->getBody());
        self::assertStringStartsWith("\x1f\x8b", $archive, 'gzip');

        $back = new Request($this->createMock(Client::class), 'POST', Http::new('http://sandbox:9000/unarchive'), ['authorization' => 'Bearer ' . self::TOKEN], $archive);
        $answer = (new ExecutorServer(self::TOKEN, new Workspace($to), $runner, $files))->handleRequest($back);

        self::assertSame(200, $answer->getStatus(), buffer($answer->getBody()));
        self::assertSame('заметка', file_get_contents($to . '/p7/notes/a.txt'));
        self::assertDirectoryDoesNotExist($to . '/p7/app/node_modules', 'dependencies are installed again, not carried');
        self::assertDirectoryDoesNotExist($to . '/p7/.cache', 'caches are not carried');
        self::assertSame([false, false, false], array_map(is_dir(...), [$to . '/.node', $to . '/p7/.node', $to . '/p7/projects/3/.node']));
        if (PHP_OS_FAMILY === 'Windows') {
            return; // bsdtar of Windows takes `./.node` for any `.node`
        }
        self::assertSame([true, true], array_map(is_file(...), [$to . '/p7/projects/3/src/.node/x', $to . '/p7/app/.node/x']));
    }

    public function testMissingTokenIs401(): void {
        self::assertSame(401, $this->server()->handleRequest($this->request('/v1/usage', ['member_id' => 7, 'limits' => self::LIMITS], null))->getStatus());
    }

    public function testWrongTokenIs401(): void {
        self::assertSame(401, $this->server()->handleRequest($this->request('/v1/usage', ['member_id' => 7, 'limits' => self::LIMITS], 'nope'))->getStatus());
    }

    public function testExecReturnsResult(): void {
        $response = $this->server()->handleRequest($this->request('/v1/exec', ['member_id' => 7, 'limits' => self::LIMITS, 'command' => 'ls', 'cwd' => 'src', 'timeout' => 5]));

        self::assertSame(200, $response->getStatus());
        $body = self::json($response);
        self::assertTrue($body['ok']);
        self::assertSame('out', $body['stdout']);
        self::assertSame(['ls @/workspace/p7/src'], $this->commands);
    }

    public function testExecPassesEnvironmentOfTheCommand(): void {
        $response = $this->server()->handleRequest($this->request('/v1/exec', ['member_id' => 7, 'limits' => self::LIMITS, 'command' => 'git push', 'env' => ['GIT_TERMINAL_PROMPT' => '0']]));

        self::assertSame(200, $response->getStatus());
        self::assertSame(['git push @/workspace/p7 env:GIT_TERMINAL_PROMPT'], $this->commands);
    }

    public function testExecRefusesAnEnvironmentThatMovesTheShell(): void {
        $response = $this->server()->handleRequest($this->request('/v1/exec', ['member_id' => 7, 'limits' => self::LIMITS, 'command' => 'ls', 'env' => ['LD_PRELOAD' => '/tmp/x.so']]));

        self::assertSame(400, $response->getStatus());
        self::assertSame([], $this->commands);
    }

    /**
     * The start of the wrapper runs as root, and the loader reads these there.
     *
     * @dataProvider loaderVariables
     */
    public function testExecRefusesEveryVariableOfTheLoaderByName(string $name): void {
        $response = $this->server()->handleRequest($this->request('/v1/exec', ['member_id' => 7, 'limits' => self::LIMITS, 'command' => 'ls', 'env' => [$name => '/tmp/x']]));

        self::assertSame(400, $response->getStatus());
        self::assertStringContainsString($name, \Amp\ByteStream\buffer($response->getBody()));
        self::assertSame([], $this->commands);
    }

    /** @return list<array{string}> */
    public static function loaderVariables(): array {
        return [['LD_DEBUG_OUTPUT'], ['LD_PROFILE_OUTPUT'], ['LD_BIND_NOW'], ['GLIBC_TUNABLES'], ['GCONV_PATH'], ['LOCPATH'], ['NLSPATH']];
    }

    public function testExecRefusesCwdOutsideHome(): void {
        $response = $this->server()->handleRequest($this->request('/v1/exec', ['member_id' => 7, 'limits' => self::LIMITS, 'command' => 'ls', 'cwd' => '/etc']));

        self::assertSame(403, $response->getStatus());
        self::assertSame([], $this->commands);
    }

    public function testSandboxErrorKeepsStatusAndText(): void {
        $response = $this->server()->handleRequest($this->request('/v1/read', ['member_id' => 7, 'limits' => self::LIMITS, 'path' => 'x']));

        self::assertSame(404, $response->getStatus());
        self::assertSame(['ok' => false, 'error' => 'Не удалось прочитать x: нет файла'], self::json($response));
    }

    public function testUnexpectedErrorHidesDetails(): void {
        $response = $this->server()->handleRequest($this->request('/v1/write', ['member_id' => 7, 'limits' => self::LIMITS, 'path' => 'x', 'content' => 'y']));

        self::assertSame(500, $response->getStatus());
        self::assertSame(['ok' => false, 'error' => 'Внутренняя ошибка песочницы.'], self::json($response));
    }

    public function testCancelStopsRunningCall(): void {
        $server = $this->server();
        $future = async(fn() => $server->handleRequest($this->request('/v1/exec', ['member_id' => 7, 'limits' => self::LIMITS, 'command' => 'wait', 'call_id' => 'c1'])));
        delay(0.05);
        $cancel = $server->handleRequest($this->request('/v1/cancel', ['member_id' => 7, 'limits' => self::LIMITS, 'call_id' => 'c1']));

        self::assertSame(200, $cancel->getStatus());
        $response = $future->await();
        self::assertInstanceOf(\Amp\Http\Server\Response::class, $response);
        self::assertTrue(self::json($response)['cancelled']);
    }

    /** Review I6: members' commands share the executor's network namespace and come from loopback. */
    public function testLoopbackPeerIsRefused(): void {
        $client = $this->createMock(Client::class);
        $client->method('getRemoteAddress')->willReturn(new \Amp\Socket\InternetAddress('127.0.0.1', 50000));
        $request = new Request($client, 'POST', Http::new('http://sandbox:9000/v1/usage'), ['authorization' => 'Bearer ' . self::TOKEN], json_encode(['member_id' => 7, 'limits' => self::LIMITS], JSON_THROW_ON_ERROR));

        self::assertSame(403, $this->server()->handleRequest($request)->getStatus());
    }

    public function testHealthNeedsNoToken(): void {
        self::assertSame(200, $this->server()->handleRequest($this->request('/health', [], null, 'GET'))->getStatus());
    }

    /** spec: brief/agent-loop.md#чтение-папки-для-человека — bytes that are not text come whole, the bounds are the executor's */
    public function testALookGivesTheBytesACommandPrinted(): void {
        $ask = fn(int $timeout, int $bytes): \Amp\Http\Server\Response => $this->server()->handleRequest($this->request('/v1/look', ['member_id' => 7, 'limits' => self::LIMITS, 'command' => 'find .', 'cwd' => 'src', 'timeout' => $timeout, 'max_bytes' => $bytes]));
        $body = json_decode(buffer($ask(5, 100)->getBody()), true);

        self::assertSame(['ok' => true, 'exit_code' => 0, 'out' => base64_encode("a\xff\0find .@src 5 100"), 'cut' => true, 'timed_out' => false], $body);
        self::assertSame(400, $ask(61, 100)->getStatus());
        self::assertSame(400, $ask(5, 100_000_000)->getStatus());
    }

    public function testUsage(): void {
        $body = self::json($this->server()->handleRequest($this->request('/v1/usage', ['member_id' => 7, 'limits' => self::LIMITS])));
        self::assertSame(['ok', 'bytes', 'memory'], array_keys($body));
        self::assertSame(42, $body['bytes'], 'the memory is of the container the test runs in');
    }
}
