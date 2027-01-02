<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Mercurius\Device\LinkParams;
use Mercurius\Device\RpcError;
use Mercurius\Device\Session;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;

use function Amp\async;

/** A connected machine whose files live in memory: it reads, writes and compares sums as the client does. */
final class FakeMachineDisk {
    /** @var array<string, string> */
    public array $files = [];
    /** @var list<array{string, array<array-key, mixed>}> every request but file.where */
    public array $asked = [];
    /** called before a write is judged: another program changes a file meanwhile */
    public ?\Closure $meanwhile = null;

    /** @param list<string> $capabilities */
    public function connect(InMemoryMachineRepository $machines, MachineHub $hub, Member $holder, array $capabilities = ['files', 'files.root', 'files.expect']): Machine {
        $m = $machines->add($holder->id, null, 'desk', Machine::TYPE_MACHINE, 'SHA256:' . bin2hex(random_bytes(32)), 'k', ['os' => 'linux', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'u'], Machine::ACTIVE, '42', null);
        $machines->seen($m->id, 'c', $m->info, $capabilities, '/w', [5 => '/w/game']);
        [$server, $device] = MemoryDeviceTransport::pair();
        $session = new Session($server, new LinkParams(), static fn() => null);
        $fake = new Session($device, new LinkParams(), fn(string $method, mixed $params, Session $s): mixed => $this->answer($method, is_array($params) ? $params : [], $s));
        async($session->run(...))->ignore();
        async($fake->run(...))->ignore();
        $hub->attach($m->id, $session);
        return $machines->byId($m->id) ?? $m;
    }

    public function of(string $path): ?string {
        return $this->files[$path] ?? null;
    }

    /** @return array<array-key, mixed> what the last request asked */
    public function last(): array {
        return array_slice($this->asked, -1)[0][1] ?? [];
    }

    /** @return list<string> */
    public function methods(): array {
        return array_column($this->asked, 0);
    }

    /** @param array<array-key, mixed> $p */
    private function answer(string $method, array $p, Session $s): mixed {
        $path = $p['path'] ?? null;
        $id = $p['stream'] ?? null;
        if (!is_string($path)) {
            throw new RpcError('bad params', -32602);
        }
        if ($method === 'file.where') {
            return ['inside' => true];
        }
        $this->asked[] = [$method, $p];
        if (!is_int($id)) {
            throw new RpcError('bad params', -32602);
        }
        $stream = $s->openStream($id);
        if ($method === 'file.read') {
            $data = $this->files[$path] ?? throw new RpcError('no such file or folder', -32010);
            async(static function () use ($stream, $data): void {
                $stream->write($data);
                $stream->closeWrite();
            })->ignore();
            return ['size' => strlen($data), 'sha256' => hash('sha256', $data)];
        }
        if ($this->meanwhile !== null) {
            ($this->meanwhile)();
        }
        if (isset($this->files[$path]) && ($p['overwrite'] ?? false) !== true) {
            throw new RpcError('the file exists; overwrite was not asked', -32010);
        }
        if (isset($p['expect']) && $p['expect'] !== hash('sha256', $this->files[$path] ?? '')) {
            throw new RpcError('the file changed', -32010);
        }
        async(function () use ($stream, $path): void {
            $got = '';
            while (($chunk = $stream->read()) !== null) {
                $got .= $chunk;
            }
            $this->files[$path] = $got;
            $stream->write(json_encode(['size' => strlen($got)], JSON_THROW_ON_ERROR));
            $stream->closeWrite();
        })->ignore();
        return [];
    }
}
