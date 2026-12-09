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
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\MemoryDeviceTransport;
use Psr\Log\NullLogger;

use function Amp\async;
use function Amp\delay;

/**
 * spec: brief/connections.md#файлы-машины — a file goes through a stream with its sum; a broken transfer leaves
 *       nothing half-done; data goes after the answer
 */
final class MachineFilesTest extends AsyncTestCase {
    private MachineHub $hub;
    private MachineFiles $files;
    private Machine $machine;
    /** @var array<string, string> the files of the fake machine */
    private array $disk = [];
    /** @var array<array-key, mixed> the last file.read the machine was asked */
    private array $asked = [];
    /** what the fake machine sends instead of the file, to break the sum */
    private ?string $tamper = null;

    protected function setUp(): void {
        parent::setUp();
        $this->hub = new MachineHub();
        $agentOwner = (new InMemoryMemberRepository())->ensureAgentOwner('telegram', '42', 'Owner');
        $this->machine = (new InMemoryMachineRepository())->add($agentOwner->id, null, 'desk', Machine::TYPE_MACHINE, 'SHA256:' . str_repeat('a', 64), 'k', ['os' => 'linux', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'u'], Machine::ACTIVE, '42', null);
        $this->files = new MachineFiles($this->hub, new NullLogger());
        [$server, $device] = MemoryDeviceTransport::pair();
        $session = new Session($server, new LinkParams(), static fn() => null);
        $fake = new Session($device, new LinkParams(), fn(string $method, mixed $params, Session $s): mixed => $this->device($method, $params, $s));
        async($session->run(...))->ignore();
        async($fake->run(...))->ignore();
        $this->hub->attach($this->machine->id, $session);
    }

    /** A machine that follows the protocol: the answer first, the bytes after it. */
    private function device(string $method, mixed $params, Session $s): mixed {
        self::assertIsArray($params);
        if ($method === 'file.list') {
            return ['entries' => [['name' => 'a.txt', 'type' => 'f', 'size' => 3, 'mtime' => 1]], 'cut' => false];
        }
        self::assertIsString($params['path']);
        self::assertIsInt($params['stream']);
        $path = $params['path'];
        if ($method === 'file.read') {
            $this->asked = $params;
        }
        $stream = $s->openStream($params['stream']);
        if ($method === 'file.read') {
            if (!isset($this->disk[$path])) {
                $stream->reset('refused');
                throw new RpcError('no such file or folder', -32010);
            }
            $data = $this->disk[$path];
            async(function () use ($stream, $data): void {
                delay(0.01);
                foreach (str_split($this->tamper ?? $data, 20_000) as $chunk) {
                    $stream->write($chunk);
                }
                $stream->closeWrite();
            })->ignore();
            return ['size' => strlen($data), 'sha256' => hash('sha256', $data)];
        }
        async(function () use ($stream, $params, $path): void {
            $got = '';
            while (($chunk = $stream->read()) !== null) {
                $got .= $chunk;
            }
            if (hash('sha256', $got) !== $params['sha256']) {
                $stream->reset('the sum does not match');
                return;
            }
            $this->disk[$path] = $got;
            $stream->write(json_encode(['size' => strlen($got)], JSON_THROW_ON_ERROR));
            $stream->closeWrite();
        })->ignore();
        return [];
    }

    private function local(string $content = ''): string {
        $file = (string) tempnam(sys_get_temp_dir(), 'mf');
        file_put_contents($file, $content);
        return $file;
    }

    public function testAFileComesWithItsSum(): void {
        $this->disk['/home/u/a.bin'] = str_repeat('x', 300_000);
        $local = $this->local();
        try {
            $got = $this->files->receive($this->machine, '/home/u/a.bin', $local, new NullCancellation());
            self::assertSame(300_000, $got['size']);
            self::assertSame(str_repeat('x', 300_000), file_get_contents($local));
        } finally {
            @unlink($local);
        }
    }

    public function testManyFilesGoThroughOneSession(): void {
        $this->disk['/home/u/a.bin'] = 'abc';
        $local = $this->local();
        try {
            for ($i = 0; $i < 20; $i++) {
                self::assertSame(3, $this->files->receive($this->machine, '/home/u/a.bin', $local, new NullCancellation())['size']);
                self::assertSame(3, $this->files->send($this->machine, $local, '/home/u/b' . $i, false, new NullCancellation()));
            }
        } finally {
            @unlink($local);
        }
    }

    public function testAWrongSumIsAFailure(): void {
        $this->disk['/home/u/a.bin'] = 'original';
        $this->tamper = 'changed!';
        $local = $this->local();
        try {
            $this->expectException(MachineFailure::class);
            $this->files->receive($this->machine, '/home/u/a.bin', $local, new NullCancellation());
        } finally {
            @unlink($local);
        }
    }

    public function testAFileGoesToTheMachine(): void {
        $local = $this->local(str_repeat('y', 250_000));
        try {
            self::assertSame(250_000, $this->files->send($this->machine, $local, '/home/u/b.bin', false, new NullCancellation()));
            self::assertSame(str_repeat('y', 250_000), $this->disk['/home/u/b.bin']);
        } finally {
            @unlink($local);
        }
    }

    public function testTheMachinesRefusalIsShown(): void {
        $local = $this->local();
        try {
            $this->files->receive($this->machine, '/nope', $local, new NullCancellation());
            self::fail('no refusal');
        } catch (MachineFailure $e) {
            self::assertStringContainsString('no such file', $e->getMessage());
        } finally {
            @unlink($local);
        }
    }

    public function testAFileOfAnySizeIsTaken(): void {
        $this->disk['/home/u/big'] = str_repeat('z', 3 << 20);
        $local = $this->local();
        try {
            self::assertSame(3 << 20, $this->files->receive($this->machine, '/home/u/big', $local, new NullCancellation())['size']);
            self::assertSame(0, $this->asked['max'] ?? null, 'the machine is asked for no limit');
        } finally {
            @unlink($local);
        }
    }

    public function testAListComesAsEntries(): void {
        $list = $this->files->list($this->machine, '/home/u', new NullCancellation());
        self::assertSame('a.txt', $list['entries'][0]['name']);
    }
}
