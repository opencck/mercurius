<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Amp\Cancellation;
use Amp\CancelledException;
use Mercurius\Device\ResetError;
use Mercurius\Device\RpcError;
use Mercurius\Device\Session;
use Mercurius\Device\SessionClosed;
use Mercurius\Device\Stream;
use OpenCCK\Domain\Machine\Machine;
use Psr\Log\LoggerInterface;
use Throwable;

use function Amp\File\openFile;
use function Mercurius\I18n\t;

/**
 * Files between a machine and a local file of the app, through a stream of the session: never whole in memory,
 * checked by size and sha256 on this side too. The server opens its end of the stream before it asks; the machine
 * answers first and the bytes go after the answer. A commands and a transfer share the connection: control goes before
 * data, so a command answers while a file goes.
 *
 * spec: brief/connections.md#файлы-машины
 * ref: references/yamux/stream.go@98ba9c9:L276-L314 (sendWindowUpdate) — the window of a stream paces the transfer;
 *      the sum and the answer-then-data order are ours
 */
final class MachineFiles {
    /**
     * The window of a file stream: at a quarter of a second there and back the window of the link lets through 1 MB/s.
     *
     * spec: brief/connections.md#окно-потока-файла
     */
    public const FILE_WINDOW = 4 << 20;
    /** such windows at once on a link, and bytes of them in the whole app: what a slow reader may hold in memory */
    private const BIG_STREAMS = 4;
    private const BIG_TOTAL = 64 << 20;
    /** a transfer over a link that is lost: so many times in a row with nothing new, waiting so many seconds for the machine */
    private const TRIES = 3;
    /** and so many in all */
    private const MAX_TRIES = 20;
    private const BACK_WAIT = 60.0;
    /** seconds for an answer: the machine sums a whole file before it answers, and files have no size limit */
    private const ANSWER_TIMEOUT = 3600.0;
    /** a list answers at once */
    private const LIST_TIMEOUT = 60.0;
    private const CHUNK = 32_768;

    public function __construct(
        private readonly MachineHub $hub,
        private readonly LoggerInterface $logger,
        private readonly int $fileWindow = self::FILE_WINDOW,
    ) {
        /** @var \WeakMap<Session, int> $big */
        $big = new \WeakMap();
        $this->big = $big;
    }

    /** @var \WeakMap<Session, int> streams with the big window by link */
    private \WeakMap $big;
    private int $bigBytes = 0;

    /** The window of a file stream for this machine; null — that of the link: an old client, or too many big ones. */
    private function window(Machine $machine, Session $session): ?int {
        if (!in_array('files.window', $machine->capabilities, true) || $this->fileWindow <= $session->policy->window
            || $this->bigOn($session) >= self::BIG_STREAMS || $this->bigBytes + $this->fileWindow > self::BIG_TOTAL) {
            return null;
        }
        $this->big[$session] = $this->bigOn($session) + 1;
        $this->bigBytes += $this->fileWindow;
        return $this->fileWindow;
    }

    private function bigOn(Session $session): int {
        return isset($this->big[$session]) ? (int) $this->big[$session] : 0;
    }

    private function free(Session $session, ?int $window): void {
        if ($window !== null) {
            $this->big[$session] = max(0, $this->bigOn($session) - 1);
            $this->bigBytes -= $window;
        }
    }

    /**
     * @return array{entries: list<array{name: string, type: string, size: int, mtime: int}>, cut: bool}
     * @throws MachineFailure
     */
    public function list(Machine $machine, string $path, Cancellation $cancellation): array {
        /** @var mixed $answer */
        $answer = $this->again($machine, $cancellation, fn(Machine $machine): mixed => $this->ask($this->session($machine, $cancellation), 'file.list', ['path' => $path], $cancellation, null, self::LIST_TIMEOUT));
        $entries = [];
        /** @var mixed $raw */
        $raw = is_array($answer) ? ($answer['entries'] ?? null) : null;
        if (!is_array($raw)) {
            throw new MachineFailure(t('machine.console.bad_answer'));
        }
        /** @var mixed $e */
        foreach (array_slice($raw, 0, 1000) as $e) {
            if (is_array($e) && is_string($e['name'] ?? null) && in_array($e['type'] ?? null, ['f', 'd', 'l'], true)) {
                $entries[] = ['name' => mb_substr((string) $e['name'], 0, 255), 'type' => (string) $e['type'], 'size' => is_int($e['size'] ?? null) ? (int) $e['size'] : 0, 'mtime' => is_int($e['mtime'] ?? null) ? (int) $e['mtime'] : 0];
            }
        }
        return ['entries' => $entries, 'cut' => is_array($answer) && ($answer['cut'] ?? false) === true];
    }

    /**
     * Whether the machine itself says a file written at $path lands in $root, by its real paths. No answer — it does not.
     *
     * spec: brief/connections.md#разрешение-на-папку-машины
     */
    public function inside(Machine $machine, string $path, string $root, Cancellation $cancellation): bool {
        try {
            /** @var mixed $answer */
            $answer = $this->ask($this->session($machine, $cancellation), 'file.where', ['path' => $path, 'root' => $root], $cancellation, null, self::LIST_TIMEOUT);
        } catch (MachineFailure) {
            return false;
        }
        return is_array($answer) && ($answer['inside'] ?? null) === true;
    }

    /**
     * A file of the machine into $localFile. $accept, given the size the machine names, may refuse it before a byte
     * comes (a string — why). $allowed is asked before the transfer goes on after a lost link: the machine as it is now;
     * null — it goes no further.
     *
     * @param (\Closure(): ?Machine)|null $allowed
     * @return array{size: int, sha256: string}
     * @throws MachineFailure
     */
    public function receive(Machine $machine, string $path, string $localFile, Cancellation $cancellation, ?\Closure $accept = null, bool $plain = false, ?\Closure $allowed = null): array {
        // spec: brief/skills-mcp.md#раскрытие-по-проводу — plain: no link on the way (a client older than `skills` does not get it)
        return $this->fetch($machine, 'file.read', ['path' => $path, 'max' => 0] + ($plain ? ['plain' => true] : []), $localFile, $cancellation, $accept, $allowed);
    }

    /**
     * What a method of the machine answers with a size and a sum and sends after the answer, into $localFile.
     *
     * @param array<string, mixed> $params without the stream
     * @param (\Closure(): ?Machine)|null $allowed
     * @return array{size: int, sha256: string}
     * @throws MachineFailure
     */
    public function fetch(Machine $machine, string $method, array $params, string $localFile, Cancellation $cancellation, ?\Closure $accept = null, ?\Closure $allowed = null): array {
        $part = new FilePart();
        return $this->again($machine, $cancellation, fn(Machine $machine): array => $this->fetchOnce($machine, $method, $params, $localFile, $cancellation, $accept, $part), $allowed, $part);
    }

    /**
     * @param array<string, mixed> $params
     * @return array{size: int, sha256: string}
     * @throws MachineFailure
     */
    private function fetchOnce(Machine $machine, string $method, array $params, string $localFile, Cancellation $cancellation, ?\Closure $accept, FilePart $part): array {
        $session = $this->session($machine, $cancellation);
        $window = $method === 'file.read' ? $this->window($machine, $session) : null;
        try {
            $stream = $this->open($session, $window);
            // spec: brief/connections.md#докачка — a file of a skill ("plain") is small and always comes whole
            $asked = $method === 'file.read' && $part->got > 0 && !isset($params['plain']) && in_array('files.resume', $machine->capabilities, true) ? $part->got : 0;
            /** @var mixed $answer */
            $answer = $this->ask($session, $method, ['stream' => $stream->id] + $params + ($window === null ? [] : ['window' => $window]) + ($asked === 0 ? [] : ['offset' => $asked, 'expect' => $part->sum]), $cancellation, $stream);
            $size = is_array($answer) ? ($answer['size'] ?? null) : null;
            $sum = is_array($answer) ? ($answer['sha256'] ?? null) : null;
            /** @var mixed $from */
            $from = is_array($answer) ? ($answer['offset'] ?? 0) : null;
            if (!is_int($size) || $size < 0 || !is_string($sum) || preg_match('/^[0-9a-f]{64}$/', $sum) !== 1 || ($from !== 0 && ($asked === 0 || $from !== $asked || $sum !== $part->sum || $size !== $part->size))) {
                $stream->reset('bad answer');
                throw new MachineFailure(t('machine.console.bad_answer'));
            }
            if ($from === 0) {
                // the first time, or the file changed meanwhile: nothing of the old one stays
                [$part->got, $part->size, $part->sum, $part->hash] = [0, $size, $sum, hash_init('sha256')];
                // where the file goes says before the bytes come whether it has room (the quota of the folder)
                /** @var mixed $refusal */
                $refusal = $accept === null ? null : $accept($size);
                if (is_string($refusal)) {
                    $stream->reset('no room');
                    throw new MachineFailure($refusal, true);
                }
            } else {
                $this->logger->info('A machine file transfer resumed', ['machine' => $machine->id, 'offset' => $asked]);
            }
            $hash = $part->hash ??= hash_init('sha256');
            try {
                $file = openFile($localFile, 'c');
                try {
                    $file->truncate($part->got);
                    $file->seek($part->got);
                    while (($chunk = $stream->read($cancellation)) !== null) {
                        if ($part->got + strlen($chunk) > $size) {
                            throw new MachineFailure(t('machine.files.broken'));
                        }
                        $file->write($chunk);
                        hash_update($hash, $chunk);
                        $part->got += strlen($chunk);
                    }
                } finally {
                    $file->close();
                }
                if ($part->got !== $size || hash_final($hash) !== $sum) {
                    throw new MachineFailure(t('machine.files.broken'));
                }
                // both ends closed: the session forgets the stream and its slot is free again
                $stream->closeWrite();
            } catch (ResetError) {
                throw new MachineFailure(t('machine.files.broken'), lost: $session->isClosed());
            } catch (SessionClosed) {
                throw new MachineFailure(t('machine.files.broken'), lost: true);
            } catch (Throwable $e) {
                // a cancel, a full disk, a broken transfer: the machine stops sending and frees its slot
                $stream->reset('failed');
                throw $e;
            }
            return ['size' => $size, 'sha256' => $sum];
        } finally {
            $this->free($session, $window);
        }
    }

    /**
     * $localFile onto the machine at $path: the machine writes it under a temporary name and renames it only when the
     * size and the sum match.
     *
     * @param string|null $root the folder the file must land in by the real path, as the machine checks it
     * @param (\Closure(): ?Machine)|null $allowed as in receive()
     * @param string|null $expect the sum of the file this one replaces: the machine refuses when another file is there
     * @return int the size written
     * @throws MachineFailure
     */
    public function send(Machine $machine, string $localFile, string $path, bool $overwrite, Cancellation $cancellation, bool $dirs = false, ?string $root = null, ?\Closure $allowed = null, ?string $expect = null): int {
        $size = (int) @filesize($localFile);
        // in parts, so a file of any size does not hold the event loop
        $hash = hash_init('sha256');
        $reader = openFile($localFile, 'r');
        try {
            while (($chunk = $reader->read($cancellation, self::CHUNK * 8)) !== null) {
                hash_update($hash, $chunk);
            }
        } finally {
            $reader->close();
        }
        $sum = hash_final($hash);
        $part = new FilePart();
        return $this->again($machine, $cancellation, fn(Machine $machine): int => $this->sendOnce($machine, $localFile, $size, $sum, $path, $overwrite, $cancellation, $dirs, $root, $expect, $part), $allowed, $part);
    }

    /** @throws MachineFailure */
    private function sendOnce(Machine $machine, string $localFile, int $size, string $sum, string $path, bool $overwrite, Cancellation $cancellation, bool $dirs, ?string $root, ?string $expect, FilePart $part): int {
        // a client that does not know the field would replace the file whatever it is
        if ($expect !== null && !in_array('files.expect', $machine->capabilities, true)) {
            throw new MachineFailure(sprintf(t('tool.machine_edit.old_client'), $machine->name, $machine->id), true);
        }
        $session = $this->session($machine, $cancellation);
        $window = $this->window($machine, $session);
        try {
            return $this->sendInto($session, $this->open($session, $window), $window, $machine, $localFile, $size, $sum, $path, $overwrite, $cancellation, $dirs, $root, $expect, $part);
        } finally {
            $this->free($session, $window);
        }
    }

    /** @throws MachineFailure */
    private function sendInto(Session $session, Stream $stream, ?int $window, Machine $machine, string $localFile, int $size, string $sum, string $path, bool $overwrite, Cancellation $cancellation, bool $dirs, ?string $root, ?string $expect, FilePart $part): int {
        $resume = in_array('files.resume', $machine->capabilities, true);
        // a client older than `skills` refuses a field it does not know: dirs goes only when asked
        $params = ['path' => $path, 'stream' => $stream->id, 'size' => $size, 'sha256' => $sum, 'overwrite' => $overwrite] + ($dirs ? ['dirs' => true] : []) + ($root === null ? [] : ['root' => $root]) + ($expect === null ? [] : ['expect' => $expect]) + ($window === null ? [] : ['window' => $window]) + ($resume ? ['resume' => true] : []);
        /** @var mixed $answer */
        $answer = $this->ask($session, 'file.write', $params, $cancellation, $stream);
        // spec: brief/connections.md#докачка — the machine says how much of this very file it has from before
        /** @var mixed $from */
        $from = $resume && is_array($answer) ? ($answer['offset'] ?? 0) : 0;
        if (!is_int($from) || $from < 0 || $from > $size) {
            $stream->reset('bad answer');
            throw new MachineFailure(t('machine.console.bad_answer'));
        }
        $part->got = $from;
        if ($from > 0) {
            $this->logger->info('A machine file transfer resumed', ['machine' => $machine->id, 'offset' => $from]);
        }
        // once all the bytes went the machine may have put the file in its place: without overwrite the same again would
        // be refused by the file just written, and with the sum of the prior file too
        $whole = false;
        try {
            $file = openFile($localFile, 'r');
            try {
                $file->seek($from);
                while (($chunk = $file->read($cancellation, self::CHUNK)) !== null) {
                    $stream->write($chunk, $cancellation);
                }
            } finally {
                $file->close();
            }
            $whole = true;
            $stream->closeWrite();
            $outcome = '';
            while (($chunk = $stream->read($cancellation)) !== null) {
                $outcome .= $chunk;
                if (strlen($outcome) > 1024) {
                    throw new MachineFailure(t('machine.console.bad_answer'));
                }
            }
        } catch (ResetError $e) {
            throw new MachineFailure(sprintf(t('machine.console.refused'), mb_substr($e->reason, 0, 64)), true);
        } catch (SessionClosed) {
            throw new MachineFailure(sprintf(t('machine.console.dropped'), $machine->name), lost: ($overwrite && $expect === null) || !$whole);
        } catch (Throwable $e) {
            // the machine drops its temporary file and frees its slot
            $stream->reset('failed');
            throw $e;
        }
        try {
            /** @var mixed $result */
            $result = json_decode($outcome, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $result = null;
        }
        if (!is_array($result) || ($result['size'] ?? null) !== $size) {
            throw new MachineFailure(t('machine.files.broken'));
        }
        return $size;
    }

    /** @throws MachineFailure */
    private function session(Machine $machine, Cancellation $cancellation): Session {
        return $this->hub->await($machine->id, MachineConsole::COME_BACK, $cancellation) ?? throw new MachineFailure(sprintf(t('machine.console.not_online'), $machine->name, $machine->id));
    }

    /**
     * The same once more when the link was lost on the way and the machine came back: from where it broke, if the client
     * can. A file lands whole or not at all, so nothing is done twice. Before it goes on, what allowed it is asked again.
     *
     * spec: brief/connections.md#докачка
     *
     * @template T
     * @param \Closure(Machine): T $transfer
     * @param (\Closure(): ?Machine)|null $allowed
     * @return T
     * @throws MachineFailure
     */
    private function again(Machine $machine, Cancellation $cancellation, \Closure $transfer, ?\Closure $allowed = null, ?FilePart $part = null): mixed {
        $idle = 0;
        for ($try = 1; ; $try++) {
            $before = $part->got ?? 0;
            try {
                return $transfer($machine);
            } catch (MachineFailure $e) {
                // a long file over a bad link moves on: only tries that brought nothing are counted
                $idle = ($part->got ?? 0) > $before ? 1 : $idle + 1;
                if (!$e->lost || $idle >= self::TRIES || $try >= self::MAX_TRIES || $this->hub->await($machine->id, self::BACK_WAIT, $cancellation) === null) {
                    throw $e;
                }
                $machine = $allowed === null ? $machine : ($allowed() ?? throw new MachineFailure(t('machine.files.withdrawn'), true));
            }
        }
    }

    /** @throws MachineFailure */
    private function open(Session $session, ?int $window = null): Stream {
        try {
            return $this->hub->openStream($session, $window);
        } catch (\OverflowException) {
            throw new MachineFailure(t('machine.console.busy'));
        } catch (Throwable $e) {
            $this->logger->warning('A stream to a machine did not open', ['error' => $e::class]);
            throw new MachineFailure(t('machine.files.broken'));
        }
    }

    /**
     * @param array<string, mixed> $params
     * @throws MachineFailure
     */
    private function ask(Session $session, string $method, array $params, Cancellation $cancellation, ?Stream $stream = null, float $timeout = self::ANSWER_TIMEOUT): mixed {
        try {
            return $session->request($method, $params, $timeout, $cancellation);
        } catch (RpcError $e) {
            $stream?->reset('refused');
            $refused = $e->getCode() === -32010;
            throw new MachineFailure(sprintf(t($refused ? 'machine.console.refused' : 'machine.console.failed'), mb_substr($e->getMessage(), 0, 300)), $refused);
        } catch (SessionClosed) {
            throw new MachineFailure(t('machine.files.broken'), lost: true);
        } catch (CancelledException $e) {
            $stream?->reset('cancelled');
            throw $e;
        }
    }
}
