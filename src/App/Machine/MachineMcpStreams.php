<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\TimeoutCancellation;
use Mercurius\Device\ResetError;
use Mercurius\Device\RpcError;
use Mercurius\Device\Session;
use Mercurius\Device\SessionClosed;
use Mercurius\Device\Stream;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\App\Agent\Sandbox\SandboxStreams;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Repository\MachineRepository;
use SensitiveParameter;
use Throwable;

use function Amp\delay;
use function Mercurius\I18n\t;

/**
 * The processes of the MCP entries of machines in the shape of the processes of the sandbox, so the stdio client of MCP
 * serves them as it is: a session per connection, a stop when idle, a pause after a failure. The «command» is the
 * address of the entry: `<machine>/<folder>/<kind>/<name>/<print>`. An stdio entry is a process the client of the
 * machine starts (`mcp.open`) with its stdin and stdout in a stream; an entry with an address is a line of JSON-RPC
 * sent as one HTTP request by the client (`mcp.request`), its answer — JSON or a stream of events — given back as lines.
 * The server never says what runs: the client takes the entry from its own file by the name and the print.
 *
 * spec: brief/skills-mcp.md#процессы-и-вызовы
 */
final class MachineMcpStreams implements SandboxStreams {
    /** waiting for the answer of the client to open */
    private const ANSWER_TIMEOUT = 60.0;
    /** an answer of an entry with an address, read at most this big */
    private const BODY_MAX = 32 * 1024 * 1024;

    /** @var array<string, array{kind: string, machine: int, dir: string, name: string, print: string, stream: ?Stream, session: ?string, out: string, ended: bool}> */
    private array $open = [];
    private int $next = 0;
    /** @var array<string, array{exit: int, stderr: string}> by `<machine>/<name>`: how the last process of an entry ended */
    private array $exits = [];

    public function __construct(
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
    ) {}

    /** The address of an entry: what a connection keeps as its url after the prefix. */
    public static function address(int $machine, string $folder, string $kind, string $name, string $print): string {
        return $machine . '/' . ($folder === MachineSkills::WORK ? 'w' : 'p' . substr($folder, strlen('project:'))) . '/' . $kind . '/' . $name . '/' . $print;
    }

    /** @return array{machine: int, folder: string, kind: string, name: string, print: string}|null */
    public static function parse(string $address): ?array {
        if (preg_match('~^(\d{1,10})/(w|p\d{1,10})/(stdio|url)/([A-Za-z0-9][A-Za-z0-9_.-]{0,63})/([0-9a-f]{64})$~D', $address, $m) !== 1) {
            return null;
        }
        $folder = $m[2] === 'w' ? MachineSkills::WORK : MachineSkills::projectFolder((int) substr($m[2], 1));
        return ['machine' => (int) $m[1], 'folder' => $folder, 'kind' => $m[3], 'name' => $m[4], 'print' => $m[5]];
    }

    /** The client of a machine told how a process of an entry ended. */
    public function exited(int $machine, string $name, int $exit, string $stderr): void {
        $this->exits[$machine . '/' . $name] = ['exit' => $exit, 'stderr' => mb_substr($stderr, -2000)];
    }

    public function spawn(int $memberId, SandboxLimits $limits, string $command, #[SensitiveParameter] array $env, Cancellation $cancellation): string {
        $entry = self::parse($command) ?? throw new SandboxFailure(t('machine.mcp.bad_address'));
        $machine = $this->machines->byId($entry['machine']);
        $dir = $machine === null ? null : (MachineSkills::folders($machine)[$entry['folder']] ?? null);
        $session = $machine === null ? null : $this->hub->session($machine->id);
        // spec: brief/connections.md#работа-при-обрывах-связи — a revoked machine is not called, whatever tools are left
        if ($machine === null || $machine->status !== \OpenCCK\Domain\Machine\Machine::ACTIVE || $dir === null || $session === null) {
            throw new SandboxFailure(t('machine.mcp.offline'));
        }
        $id = 'm' . (++$this->next);
        $stream = null;
        if ($entry['kind'] === 'stdio') {
            $stream = $this->stream($session);
            $this->ask($session, 'mcp.open', ['dir' => $dir, 'name' => $entry['name'], 'sha256' => $entry['print'], 'stream' => $stream->id], $cancellation, $stream);
            unset($this->exits[$machine->id . '/' . $entry['name']]);
        }
        $this->open[$id] = ['kind' => $entry['kind'], 'machine' => $machine->id, 'dir' => $dir, 'name' => $entry['name'], 'print' => $entry['print'], 'stream' => $stream, 'session' => null, 'out' => '', 'ended' => false];
        return $id;
    }

    public function send(int $memberId, SandboxLimits $limits, string $session, string $data, Cancellation $cancellation): void {
        $open = $this->open[$session] ?? throw new SandboxFailure(t('machine.mcp.ended'));
        if ($open['stream'] !== null) {
            try {
                $open['stream']->write($data, $cancellation);
            } catch (Throwable) {
                throw new SandboxFailure(t('machine.mcp.ended'));
            }
            return;
        }
        foreach (explode("\n", $data) as $line) {
            if (trim($line) !== '') {
                $this->request($session, $line, $cancellation);
            }
        }
    }

    public function receive(int $memberId, SandboxLimits $limits, string $session, int $wait, Cancellation $cancellation): array {
        $open = $this->open[$session] ?? null;
        if ($open === null) {
            return ['stdout' => '', 'exited' => true, 'exitCode' => -1, 'stderr' => t('machine.mcp.ended')];
        }
        if ($open['stream'] === null) {
            $until = microtime(true) + (float) $wait;
            while ($this->pending($session) === '' && microtime(true) < $until && !$cancellation->isRequested()) {
                delay(0.05);
            }
            $out = $this->pending($session);
            if ($out !== '') {
                $this->open[$session]['out'] = '';
            }
            return ['stdout' => $out, 'exited' => false, 'exitCode' => null, 'stderr' => ''];
        }
        try {
            $chunk = $open['stream']->read(new TimeoutCancellation((float) $wait));
        } catch (CancelledException) {
            return ['stdout' => '', 'exited' => false, 'exitCode' => null, 'stderr' => ''];
        } catch (ResetError | SessionClosed | \LogicException) {
            $chunk = null;
        }
        if ($chunk !== null) {
            return ['stdout' => $chunk, 'exited' => false, 'exitCode' => null, 'stderr' => ''];
        }
        // the end of the process: the client tells its code and stderr right after the stream ends
        $key = $open['machine'] . '/' . $open['name'];
        for ($i = 0; $i < 20 && !isset($this->exits[$key]); $i++) {
            delay(0.05);
        }
        $exit = $this->exits[$key] ?? ['exit' => -1, 'stderr' => ''];
        unset($this->open[$session]);
        return ['stdout' => '', 'exited' => true, 'exitCode' => $exit['exit'], 'stderr' => $exit['stderr']];
    }

    public function close(int $memberId, SandboxLimits $limits, string $session): void {
        $stream = isset($this->open[$session]) ? $this->open[$session]['stream'] : null;
        unset($this->open[$session]);
        $stream?->reset('closed');
    }

    /** What an entry with an address answered and the session has not read yet. */
    private function pending(string $session): string {
        return isset($this->open[$session]) ? $this->open[$session]['out'] : '';
    }

    /** Every process of a machine entry runs on its machine: nothing is left here after a restart. */
    public function closeAll(int $memberId, SandboxLimits $limits): void {}

    /** Ends the connections of the entries of a machine that went or turned them off. */
    public function closeMachine(int $machine): void {
        foreach ($this->open as $id => $open) {
            if ($open['machine'] === $machine) {
                $this->close(0, new SandboxLimits(1, 1, 1, 1, 1), $id);
            }
        }
    }

    /**
     * One line of JSON-RPC to an entry with an address: its answer — a JSON object or a stream of events — goes into
     * what the session reads.
     *
     * @throws SandboxFailure
     */
    private function request(string $id, string $line, Cancellation $cancellation): void {
        $open = $this->open[$id];
        $session = $this->hub->session($open['machine']) ?? throw new SandboxFailure(t('machine.mcp.offline'));
        $stream = $this->stream($session);
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream', 'Mcp-Protocol-Version' => \Mercurius\Mcp\McpRpcClient::PROTOCOL];
        if ($open['session'] !== null) {
            $headers['Mcp-Session-Id'] = $open['session'];
        }
        /** @var mixed $answer */
        $answer = $this->ask($session, 'mcp.request', ['dir' => $open['dir'], 'name' => $open['name'], 'sha256' => $open['print'], 'stream' => $stream->id, 'method' => 'POST', 'headers' => $headers, 'body' => $line], $cancellation, $stream);
        [$status, $sessionId, $type] = self::answerOf($answer);
        if ($sessionId !== '' && strlen($sessionId) <= 200 && isset($this->open[$id])) {
            $this->open[$id]['session'] = $sessionId;
        }
        $body = '';
        try {
            while (($chunk = $stream->read($cancellation)) !== null) {
                $body .= $chunk;
                if (strlen($body) > self::BODY_MAX) {
                    $stream->reset('too big');
                    throw new SandboxFailure(t('machine.mcp.too_big'));
                }
            }
        } catch (ResetError | SessionClosed) {
            throw new SandboxFailure(t('machine.mcp.ended'));
        }
        if ($status >= 400) {
            // the body of a failure is not shown: an address of the entry may answer with anything
            throw new SandboxFailure(sprintf(t('machine.mcp.http_failed'), $status));
        }
        $lines = str_contains($type, 'text/event-stream') ? self::events($body) : (trim($body) === '' ? [] : [trim($body)]);
        if (isset($this->open[$id]) && $lines !== []) {
            $this->open[$id]['out'] .= implode("\n", array_map(static fn(string $l): string => str_replace("\n", ' ', $l), $lines)) . "\n";
        }
    }

    /**
     * The status, the session and the type of an answer of the client to `mcp.request`.
     *
     * @return array{int, string, string}
     */
    private static function answerOf(mixed $answer): array {
        if (!is_array($answer)) {
            return [0, '', ''];
        }
        /** @var mixed $status */
        $status = $answer['status'] ?? null;
        /** @var mixed $headers */
        $headers = $answer['headers'] ?? null;
        /** @var mixed $session */
        $session = is_array($headers) ? ($headers['Mcp-Session-Id'] ?? null) : null;
        /** @var mixed $type */
        $type = is_array($headers) ? ($headers['Content-Type'] ?? null) : null;
        return [is_int($status) ? $status : 0, is_string($session) ? $session : '', is_string($type) ? strtolower($type) : ''];
    }

    /**
     * The data of the events of a stream of server-sent events, each a message.
     *
     * @return list<string>
     */
    public static function events(string $body): array {
        $out = [];
        foreach (preg_split('~\r?\n\r?\n~', $body) ?: [] as $event) {
            $data = [];
            foreach (preg_split('~\r?\n~', $event) ?: [] as $field) {
                if (str_starts_with($field, 'data:')) {
                    $data[] = ltrim(substr($field, 5), ' ');
                }
            }
            if ($data !== []) {
                $out[] = implode("\n", $data);
            }
        }
        return $out;
    }

    /** @throws SandboxFailure */
    private function stream(Session $session): Stream {
        try {
            return $this->hub->openStream($session);
        } catch (Throwable) {
            throw new SandboxFailure(t('machine.mcp.busy'));
        }
    }

    /**
     * @param array<string, mixed> $params
     * @throws SandboxFailure
     */
    private function ask(Session $session, string $method, array $params, Cancellation $cancellation, Stream $stream): mixed {
        try {
            return $session->request($method, $params, self::ANSWER_TIMEOUT, $cancellation);
        } catch (RpcError $e) {
            $stream->reset('refused');
            throw new SandboxFailure(sprintf(t('machine.mcp.refused'), mb_substr($e->getMessage(), 0, 300)));
        } catch (Throwable) {
            $stream->reset('failed');
            throw new SandboxFailure(t('machine.mcp.offline'));
        }
    }
}
