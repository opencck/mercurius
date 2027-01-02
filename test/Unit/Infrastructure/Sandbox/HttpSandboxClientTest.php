<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Sandbox;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use Amp\Http\Client\SocketException;
use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Closure;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Infrastructure\Sandbox\HttpSandboxClient;

use function Amp\async;
use function Amp\ByteStream\buffer;
use function Amp\delay;

final class HttpSandboxClientTest extends AsyncTestCase {
    private SandboxHttpRecorder $http;

    /** @param Closure(string): array{int, string} $answer path => [status, json body]; status 0 — network error, -1 — hang */
    private function client(Closure $answer): HttpSandboxClient {
        $this->http = new SandboxHttpRecorder($answer);
        return new HttpSandboxClient($this->http, 'http://sandbox:9000', 'tok-0123456789abcdef');
    }

    private static function limits(): SandboxLimits {
        return new SandboxLimits(100, 10, 5, 1000, 1);
    }

    public function testExecSendsTokenAndParsesOutcome(): void {
        $client = $this->client(static fn(string $path): array => [200, '{"ok":true,"exit_code":3,"stdout":"o","stderr":"e","timed_out":false,"cancelled":false,"duration_ms":7,"over_quota":true}']);

        $outcome = $client->exec(7, self::limits(), 'c1', 'ls', 'src', 30, new NullCancellation());

        self::assertSame(3, $outcome->exitCode);
        self::assertSame('o', $outcome->stdout);
        self::assertTrue($outcome->overQuota);
        [$path, $auth, $body] = $this->http->sent[0];
        self::assertSame('/v1/exec', $path);
        self::assertSame('Bearer tok-0123456789abcdef', $auth);
        self::assertSame(['member_id' => 7, 'call_id' => 'c1', 'limits' => ['disk_bytes' => 100, 'processes' => 10, 'cpu_seconds' => 5, 'memory_bytes' => 1000, 'concurrent_commands' => 1], 'command' => 'ls', 'cwd' => 'src', 'timeout' => 30], $body);
    }

    /** spec: brief/agent-loop.md#очередь-команд */
    public function testCommandsAboveTheNumberWaitInsteadOfBeingRefused(): void {
        $this->client(static fn(string $path): array => [200, '{"ok":true,"exit_code":0,"stdout":"","stderr":"","duration_ms":1}']);
        $slots = new \OpenCCK\Infrastructure\Sandbox\CommandSlots(0.05);
        $client = new HttpSandboxClient($this->http, 'http://sandbox:9000', 'tok-0123456789abcdef', $slots);
        $slots->acquire(7, 1, new NullCancellation());
        $waits = async(fn(): int => $client->exec(7, self::limits(), 'c1', 'ls', '.', 30, new NullCancellation())->exitCode);
        delay(0.01);
        self::assertSame([], $this->http->sent, 'the executor is not asked while there is no place');
        $slots->release(7);
        self::assertSame(0, $waits->await());
        self::assertSame(0.0, $slots->acquire(7, 1, new NullCancellation()), 'the place came back with the answer');
    }

    /** spec: brief/agent-loop.md#устойчивость — a restart of the application leaves the command running, a stop does not */
    public function testAKeptCommandIsCancelledByAStopAndNotByAShutdown(): void {
        foreach ([[new \OpenCCK\App\Agent\ShutdownException(), ['/v1/exec']], [null, ['/v1/exec', '/v1/cancel']]] as [$why, $paths]) {
            $client = $this->client(static fn(string $path): array => $path === '/v1/exec' ? [-1, ''] : [200, '{"ok":true}']);
            $stop = new DeferredCancellation();
            $call = async(fn() => $client->execKept(7, self::limits(), 'c1', 'c1-0000000000000000', 'ls', '.', 30, [], true, 60, new \Amp\CompositeCancellation($stop->getCancellation(), new \Amp\TimeoutCancellation(60))));
            delay(0.01);
            $stop->cancel($why);
            try {
                $call->await();
                self::fail('cancelled');
            } catch (CancelledException) {
            }
            self::assertSame($paths, array_map(static fn(array $sent): string => $sent[0], $this->http->sent));
        }
    }

    /**
     * spec: brief/agent-loop.md#файлы-между-ядром-песочницей-и-чатом — a made file goes as it is, by the stream: a video of tens of MB in base64
     * inside JSON took the executor past its memory and it fell
     */
    public function testAPutFileGoesAsRawBytesByTheStream(): void {
        $client = $this->client(static fn(string $path): array => [200, '{"ok":true}']);

        $client->put(7, self::limits(), 'video/a.mp4', "\x00\x01mp4", new NullCancellation());

        [$path, $auth, $body] = $this->http->sent[0];
        self::assertSame('/stream/put', $path);
        self::assertSame('Bearer tok-0123456789abcdef', $auth);
        self::assertSame(['raw' => "\x00\x01mp4"], $body);
        self::assertSame(['member_id' => 7, 'call_id' => '', 'limits' => ['disk_bytes' => 100, 'processes' => 10, 'cpu_seconds' => 5, 'memory_bytes' => 1000, 'concurrent_commands' => 1], 'path' => 'video/a.mp4'], json_decode((string) $this->http->calls[0], true));
    }

    /** spec: brief/agent-loop.md#файлы-между-ядром-песочницей-и-чатом — a file is read by the stream too, not as base64 inside JSON */
    public function testAFetchedFileComesAsRawBytesByTheStream(): void {
        $client = $this->client(static fn(string $path): array => $path === '/stream/fetch' ? [200, "\x00\x01mp4"] : [404, '{"ok":false,"error":"no"}']);

        self::assertSame("\x00\x01mp4", $client->fetch(7, self::limits(), 'video/a.mp4', 100, new NullCancellation()));
        self::assertSame('/stream/fetch', $this->http->sent[0][0]);
        self::assertSame(['path' => 'video/a.mp4', 'max_bytes' => 100], array_intersect_key($this->http->sent[0][2], ['path' => 1, 'max_bytes' => 1]));
    }

    /** spec: brief/agent-loop.md#чтение-папки-для-человека */
    public function testALookComesAsBytes(): void {
        $client = $this->client(static fn(string $path): array => [200, json_encode(['ok' => true, 'exit_code' => 0, 'out' => base64_encode("\xff\0b"), 'cut' => true, 'timed_out' => false], JSON_THROW_ON_ERROR)]);

        self::assertSame(['exitCode' => 0, 'out' => "\xff\0b", 'cut' => true, 'timedOut' => false], $client->look(-7, self::limits(), 'find .', 'src', 5, 100, new NullCancellation()));
        self::assertSame('/v1/look', $this->http->sent[0][0]);
        self::assertSame(['command' => 'find .', 'cwd' => 'src', 'timeout' => 5, 'max_bytes' => 100], array_intersect_key($this->http->sent[0][2], ['command' => 1, 'cwd' => 1, 'timeout' => 1, 'max_bytes' => 1]));
    }

    public function testAFetchTheExecutorRefusesKeepsItsWords(): void {
        $client = $this->client(static fn(string $path): array => [413, '{"ok":false,"error":"Не удалось прочитать a: bigger than 100 bytes"}']);

        $this->expectException(SandboxFailure::class);
        $this->expectExceptionMessage('bigger than 100 bytes');
        $client->fetch(7, self::limits(), 'a', 100, new NullCancellation());
    }

    public function testErrorBecomesFailureWithText(): void {
        $client = $this->client(static fn(string $path): array => [404, '{"ok":false,"error":"Не удалось прочитать x"}']);

        $this->expectException(SandboxFailure::class);
        $this->expectExceptionMessage('Не удалось прочитать x');
        $client->read(7, self::limits(), 'x', 1, 10, new NullCancellation());
    }

    public function testNetworkErrorIsUnavailable(): void {
        $client = $this->client(static fn(string $path): array => [0, '']);

        $this->expectException(SandboxFailure::class);
        $this->expectExceptionMessage('Песочница недоступна.');
        $client->list(7, self::limits(), '.', 1, new NullCancellation());
    }

    public function testCancelSendsCancelRequest(): void {
        $client = $this->client(static fn(string $path): array => $path === '/v1/exec' ? [-1, '{}'] : [200, '{"ok":true,"cancelled":true}']);
        $deferred = new DeferredCancellation();
        $future = async(fn() => $client->exec(7, self::limits(), 'c9', 'sleep 100', '.', 60, $deferred->getCancellation()));
        delay(0.05);
        $deferred->cancel();

        try {
            $future->await();
            self::fail('Not cancelled');
        } catch (CancelledException) {
        }
        self::assertSame('/v1/cancel', $this->http->sent[1][0]);
        self::assertSame('c9', $this->http->sent[1][2]['call_id']);
    }

    /** Review M7: spilled tool output may be invalid UTF-8; it must still be sent, not crash the run. */
    public function testInvalidUtf8IsSent(): void {
        $client = $this->client(static fn(string $path): array => [200, '{"ok":true}']);

        $client->write(7, self::limits(), 'f', "ok \xC3\x28 bad", new NullCancellation());

        self::assertSame('/v1/write', $this->http->sent[0][0]);
    }

    public function testReadReturnsTextAndTotal(): void {
        $client = $this->client(static fn(string $path): array => [200, '{"ok":true,"text":"a\nb\n","totalLines":9,"startLine":8}']);

        self::assertSame(['text' => "a\nb\n", 'totalLines' => 9, 'startLine' => 8], $client->read(7, self::limits(), 'f', -2, 2, new NullCancellation()));
    }
    public function testTheWorkspacesComeAsAFileAndGoBackFromOne(): void {
        $client = $this->client(static fn(string $path): array => $path === '/archive' ? [200, 'TARGZ'] : [200, '{"ok":true}']);
        $file = sys_get_temp_dir() . '/ws-' . bin2hex(random_bytes(4)) . '.tar.gz';

        $client->archive($file, new NullCancellation());
        self::assertSame('TARGZ', file_get_contents($file));
        $client->unarchive($file, new NullCancellation());
        unlink($file);

        self::assertSame('/archive', $this->http->sent[0][0]);
        self::assertSame('Bearer tok-0123456789abcdef', $this->http->sent[0][1]);
        self::assertSame(['/unarchive', 'Bearer tok-0123456789abcdef', ['raw' => 'TARGZ']], $this->http->sent[1]);
    }

    public function testAFailedUnpackingIsAFailure(): void {
        $client = $this->client(static fn(string $path): array => [500, '{"ok":false,"error":"tar: broken"}']);
        $file = sys_get_temp_dir() . '/ws-' . bin2hex(random_bytes(4)) . '.tar.gz';
        file_put_contents($file, 'X');
        try {
            $this->expectException(SandboxFailure::class);
            $this->expectExceptionMessage('tar: broken');
            $client->unarchive($file, new NullCancellation());
        } finally {
            unlink($file);
        }
    }
}

/** Records requests to the executor and answers from a table. */
final class SandboxHttpRecorder implements DelegateHttpClient {
    /** @var list<array{string, ?string, array<array-key, mixed>}> path, authorization, body */
    public array $sent = [];
    /** @var list<?string> the header x-sandbox-call of each request */
    public array $calls = [];

    /** @param Closure(string): array{int, string} $answer */
    public function __construct(private readonly Closure $answer) {}

    public function request(Request $request, Cancellation $cancellation): Response {
        $path = $request->getUri()->getPath();
        $raw = buffer($request->getBody()->getContent());
        /** @var mixed $body */
        $body = str_starts_with($raw, '{') ? json_decode($raw, true, 16, JSON_THROW_ON_ERROR) : ['raw' => $raw];
        $this->sent[] = [$path, $request->getHeader('authorization'), is_array($body) ? $body : []];
        $this->calls[] = $request->getHeader('x-sandbox-call');
        [$status, $json] = ($this->answer)($path);
        if ($status === 0) {
            throw new SocketException('connection refused');
        }
        if ($status === -1) {
            delay(5, cancellation: $cancellation);
        }
        return new Response('1.1', max(200, $status), null, ['content-type' => 'application/json'], $json, $request);
    }
}
