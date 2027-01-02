<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Device\LinkParams;
use Mercurius\Device\RpcError;
use Mercurius\Device\Session;
use OpenCCK\App\Machine\MachineFailure;
use OpenCCK\App\Machine\MachineFiles;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\MemoryDeviceTransport;
use Psr\Log\NullLogger;

use function Amp\async;
use function Amp\delay;

/**
 * spec: brief/connections.md#докачка — a transfer over a link that breaks goes on from where it was, for the very same file
 * spec: brief/connections.md#окно-потока-файла — a file goes through a big window, and an old client is asked as before
 */
final class MachineTransferTest extends AsyncTestCase {
    /** the fields the release v0.14.0 of the client takes: it refuses any other */
    private const OLD = ['file.read' => ['path', 'stream', 'max', 'plain'], 'file.write' => ['path', 'stream', 'size', 'sha256', 'overwrite', 'dirs']];

    private MachineHub $hub;
    private InMemoryMachineRepository $machines;
    private int $id;
    private string $source = '';
    /** @var list<array<array-key, mixed>> */
    private array $asked = [];
    /** the link breaks after so many bytes of each of the next transfers; null — it does not */
    private ?int $breakAfter = null;
    private int $breaks = 0;
    /** @var (\Closure(): void)|null what happens while the link is down */
    private ?\Closure $meanwhile = null;
    /** the offset the machine answers with, whatever it was asked; null — an honest one */
    private ?int $lie = null;
    private string $kept = '';
    private ?string $landed = null;
    /** @var list<int> */
    private array $windows = [];
    /** @var list<string> */
    private array $capabilities = ['files', 'files.window', 'files.resume'];

    protected function setUp(): void {
        parent::setUp();
        $this->hub = new MachineHub();
        $this->machines = new InMemoryMachineRepository();
        $this->id = $this->machines->add(1, null, 'desk', Machine::TYPE_MACHINE, 'SHA256:' . str_repeat('a', 64), 'k', ['os' => 'linux', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'u'], Machine::ACTIVE, '42', null)->id;
    }

    private function machine(): Machine {
        $m = $this->machines->byId($this->id);
        self::assertNotNull($m);
        return $m;
    }

    private function join(): void {
        $m = $this->machine();
        $this->machines->seen($m->id, 'c', $m->info, $this->capabilities);
        [$server, $device] = MemoryDeviceTransport::pair();
        $session = new Session($server, new LinkParams(), static fn() => null);
        $fake = new Session($device, new LinkParams(), fn(string $method, mixed $params, Session $s): mixed => $this->device($method, $params, $s));
        async(function () use ($session): void {
            $session->run();
            $this->hub->detach($this->id, $session);
        })->ignore();
        async($fake->run(...))->ignore();
        $this->hub->attach($m->id, $session);
    }

    private function drop(Session $s): void {
        $this->breaks++;
        $s->close();
        async(function (): void {
            delay(0.02);
            if ($this->meanwhile !== null) {
                ($this->meanwhile)();
            }
            $this->join();
        })->ignore();
    }

    /** @param array<array-key, mixed> $params */
    private static function number(array $params, string $key): ?int {
        /** @var mixed $n */
        $n = $params[$key] ?? null;
        return is_int($n) ? $n : null;
    }

    private function device(string $method, mixed $params, Session $s): mixed {
        if ($method === 'ping') {
            return ['pong' => true];
        }
        self::assertIsArray($params);
        if (!in_array('files.window', $this->capabilities, true) && array_diff(array_keys($params), self::OLD[$method] ?? []) !== []) {
            throw new RpcError('bad params', -32602);
        }
        $this->asked[] = $params;
        self::assertIsInt($params['stream']);
        $stream = $s->openStream($params['stream'], self::number($params, 'window'));
        $this->windows[] = $stream->window();
        if ($method === 'file.read') {
            $data = $this->source;
            $sum = hash('sha256', $data);
            $from = ($params['expect'] ?? null) === $sum ? (self::number($params, 'offset') ?? 0) : 0;
            async(function () use ($stream, $data, $from, $s): void {
                delay(0.005);
                $sent = 0;
                foreach (str_split(substr($data, $from), 32_768) as $chunk) {
                    if ($this->breakAfter !== null && $sent >= $this->breakAfter) {
                        delay(0.02);
                        $this->drop($s);
                        return;
                    }
                    $stream->write($chunk);
                    $sent += strlen($chunk);
                }
                $stream->closeWrite();
            })->ignore();
            return ['size' => strlen($data), 'sha256' => $sum, 'offset' => $this->lie ?? $from];
        }
        $resume = ($params['resume'] ?? false) === true;
        $this->kept = $resume ? $this->kept : '';
        $from = $this->lie ?? strlen($this->kept);
        async(function () use ($stream, $params, $s): void {
            $sent = 0;
            while (($chunk = $stream->read()) !== null) {
                $this->kept .= $chunk;
                $sent += strlen($chunk);
                if ($this->breakAfter !== null && $sent >= $this->breakAfter) {
                    $this->drop($s);
                    return;
                }
            }
            if (hash('sha256', $this->kept) !== $params['sha256']) {
                $stream->reset('the sum does not match');
                return;
            }
            $this->landed = $this->kept;
            $stream->write(json_encode(['size' => strlen($this->kept)], JSON_THROW_ON_ERROR));
            $stream->closeWrite();
        })->ignore();
        return $resume ? ['offset' => $from] : [];
    }

    /**
     * @param (\Closure(): ?Machine)|null $allowed
     */
    private function receive(?\Closure $allowed = null, ?MachineFiles $files = null): string {
        $local = (string) tempnam(sys_get_temp_dir(), 'mt');
        try {
            ($files ?? new MachineFiles($this->hub, new NullLogger()))->receive($this->machine(), '/f', $local, new NullCancellation(), allowed: $allowed);
            return (string) file_get_contents($local);
        } finally {
            @unlink($local);
        }
    }

    private function send(string $data): void {
        $local = (string) tempnam(sys_get_temp_dir(), 'mt');
        file_put_contents($local, $data);
        try {
            (new MachineFiles($this->hub, new NullLogger()))->send($this->machine(), $local, '/f', true, new NullCancellation());
        } finally {
            @unlink($local);
        }
    }

    public function testAFileGoesOnFromWhereTheLinkBroke(): void {
        $this->source = random_bytes(8 << 20);
        $this->join();
        $this->breakAfter = 3 << 20;
        self::assertSame(hash('sha256', $this->source), hash('sha256', $this->receive()));
        self::assertSame(2, $this->breaks, 'three parts');
        self::assertArrayNotHasKey('offset', $this->asked[0]);
        self::assertSame([3 << 20, hash('sha256', $this->source)], [$this->asked[1]['offset'] ?? null, $this->asked[1]['expect'] ?? null]);
        self::assertSame(6 << 20, $this->asked[2]['offset'] ?? null);
    }

    public function testAChangedSourceStartsAnew(): void {
        $this->source = str_repeat('a', 2 << 20);
        $new = str_repeat('b', 1 << 20);
        $this->join();
        $this->breakAfter = 1 << 20;
        $this->meanwhile = function () use ($new): void {
            $this->source = $new;
            $this->breakAfter = null;
        };
        self::assertTrue($new === $this->receive(), 'the new file whole, not two halves');
    }

    public function testAnOffsetNobodyAskedForIsRefused(): void {
        $this->source = str_repeat('a', 100_000);
        $this->join();
        $this->lie = 5;
        $this->expectException(MachineFailure::class);
        $this->receive();
    }

    public function testASendGoesOnFromTheOffsetTheMachineNames(): void {
        $data = random_bytes(5 << 20);
        $this->join();
        $this->breakAfter = 2 << 20;
        $this->send($data);
        self::assertTrue($data === $this->landed);
        self::assertGreaterThanOrEqual(2, $this->breaks);
    }

    public function testAnOffsetBeyondTheFileIsABadAnswer(): void {
        $this->join();
        $this->lie = 11;
        $this->expectException(MachineFailure::class);
        $this->send('0123456789');
    }

    public function testNoContinuationAfterTheMachineIsWithdrawn(): void {
        $this->source = str_repeat('a', 2 << 20);
        $this->join();
        $this->breakAfter = 1 << 20;
        try {
            $this->receive(static fn(): ?Machine => null);
            self::fail('it went on');
        } catch (MachineFailure $e) {
            self::assertStringContainsString('не продолжена', $e->getMessage());
        }
        self::assertCount(1, $this->asked, 'the machine was not asked again');
    }

    public function testTriesWithoutProgressAreStillThree(): void {
        $this->source = str_repeat('a', 100_000);
        $this->join();
        $this->breakAfter = 0;
        try {
            $this->receive();
            self::fail('no end');
        } catch (MachineFailure) {
            self::assertCount(3, $this->asked);
        }
    }

    /** What the last release takes is what it gets, byte for byte, and its windows are those of the link. */
    public function testAPastReleaseOfTheClientGetsTheRequestsItKnows(): void {
        $this->capabilities = ['files'];
        $this->source = random_bytes(1 << 20);
        $this->join();
        self::assertTrue($this->source === $this->receive());
        $this->send('hello');
        self::assertSame('hello', $this->landed);
        self::assertSame([262144, 262144], $this->windows);
        $this->breakAfter = 300_000;
        $this->meanwhile = function (): void {
            $this->breakAfter = null;
        };
        self::assertTrue($this->source === $this->receive(), 'from the beginning, as before');
        $last = end($this->asked);
        self::assertIsArray($last);
        self::assertArrayNotHasKey('offset', $last);
    }

    public function testBigWindowsAreBoundedOnALink(): void {
        $this->source = str_repeat('a', 200_000);
        $this->join();
        $files = new MachineFiles($this->hub, new NullLogger());
        \Amp\Future\await(array_map(fn(int $i) => async(fn() => $this->receive(files: $files)), range(1, 6)));
        sort($this->windows);
        self::assertSame([262144, 262144, MachineFiles::FILE_WINDOW, MachineFiles::FILE_WINDOW, MachineFiles::FILE_WINDOW, MachineFiles::FILE_WINDOW], $this->windows);
        $this->receive(files: $files);
        self::assertSame([MachineFiles::FILE_WINDOW], array_slice($this->windows, 6), 'the place is free again');
    }

    public function testARequestIsAnsweredWhileABigFileGoes(): void {
        $this->source = random_bytes(6 << 20);
        $this->join();
        $file = async(fn(): string => $this->receive());
        delay(0.02);
        $session = $this->hub->session($this->id);
        self::assertNotNull($session);
        self::assertSame(['pong' => true], $session->request('ping', null, 2.0));
        /** @var string $got */
        $got = $file->await();
        self::assertSame(6 << 20, strlen($got));
    }
}
