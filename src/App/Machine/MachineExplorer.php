<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Amp\ByteStream\ReadableStream;
use Amp\Cancellation;
use Amp\Sync\LocalKeyedMutex;
use Amp\Sync\LocalKeyedSemaphore;
use Closure;
use Mercurius\Device\RpcError;
use Mercurius\Device\Session;
use Mercurius\Device\SessionClosed;
use OpenCCK\App\Agent\Sandbox\GitQuestion;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Api\AppProjects;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\CommandAuditRepository;
use OpenCCK\Domain\Repository\MachineRepository;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use Throwable;

use function Amp\File\openFile;
use function Mercurius\I18n\t;

/**
 * The folders of machines for the explorer — a member's own ones, those of others with a folder of a project they write
 * in, and for the owner of the agent the working folders of the rest: which machines a context has and the folder of each, and the
 * calls that read there. The folder is one the client itself named and it is checked by the client again: the working
 * folder or the folder of the project, nothing else of the disk. What a machine answers is data from outside: every
 * field and path is checked. The content of a file, its changes and its old versions go into the journal of commands of
 * the machine first; no journal — no reading.
 *
 * spec: brief/client-app.md#источники-файлов
 * spec: brief/connections.md#чтение-git-на-машине
 */
final class MachineExplorer {
    /** the largest file a person takes from a machine this way: it passes through the disk of the app */
    public const FILE_MAX = 104_857_600;
    /** questions to one machine at once: its client answers four */
    private const AT_ONCE = 3;
    private const SECONDS = 40.0;
    /** bytes git may print: the bound of the client and what stands around it */
    private const GIT_MAX = 4_300_000;

    /** folders of one machine watched at once, and for how long */
    public const WATCH_FOLDERS = 64;
    private const WATCH_SECONDS = 90;

    /** @var array<string, array<int, array{list<string>, int}>> machine and folder => device => what it shows and till when */
    private array $watched = [];
    /** @var array<int, true> */
    private array $soon = [];
    /** @var Closure(int): void|null */
    private ?Closure $told = null;
    private ?MachineShares $shares = null;
    /** @var Closure(int): string|null */
    private ?Closure $holder = null;
    /** @var Closure(Machine, Member, bool): void|null */
    private ?Closure $visited = null;
    /** @var array<string, string> who looked or edited where => the day the holder was told of */
    private array $visits = [];

    private readonly LocalKeyedSemaphore $looks;
    private readonly LocalKeyedMutex $one;

    public function __construct(
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
        private readonly MachineFiles $files,
        private readonly CommandAuditRepository $audit,
        private readonly LoggerInterface $logger,
    ) {
        $this->looks = new LocalKeyedSemaphore(self::AT_ONCE);
        $this->one = new LocalKeyedMutex();
    }

    /**
     * spec: brief/connections.md#машина-участника-для-проекта
     *
     * @param Closure(int): string $holder the name of the holder of a machine
     */
    public function useShares(MachineShares $shares, Closure $holder): void {
        [$this->shares, $this->holder] = [$shares, $holder];
    }

    /** @param Closure(Machine, Member, bool): void $visited another member took content there (true — changed something), told once a day */
    public function onVisit(Closure $visited): void {
        $this->visited = $visited;
    }

    /** Whose the machine is, for a member it does not belong to. */
    public function holder(Machine $machine): string {
        return $this->holder === null ? '#' . $machine->memberId : ($this->holder)($machine->memberId);
    }

    /**
     * The machines with a folder in a context: in a member's own — the working folder of theirs, in a project — the folder
     * chosen for it, on their own machine and, for who writes there, on those of others; in the shared one the owner of
     * the agent has the working folders of the machines of others.
     *
     * @return list<array{Machine, string}>
     */
    public function in(Member $m, string $context): array {
        if ($context === \OpenCCK\Domain\Agent\WorkContext::GLOBAL) {
            return $m->isAgentOwner() ? self::placed($this->shares?->others($m->id) ?? [], null) : [];
        }
        if (preg_match('/^(member|project):(\d{1,10})$/D', $context, $p) !== 1 || ($p[1] === 'member' && (int) $p[2] !== $m->id)) {
            return [];
        }
        $project = $p[1] === 'project' ? (int) $p[2] : null;
        $own = array_filter($this->machines->inContext($m->id, $project), static fn(Machine $machine): bool => $machine->memberId === $m->id);
        return self::placed([...$own, ...($this->shares?->of($m->id, $project) ?? [])], $project);
    }

    /**
     * @param array<array-key, Machine> $machines
     * @return list<array{Machine, string}> the active ones with a folder
     */
    private static function placed(array $machines, ?int $project): array {
        $found = [];
        foreach ($machines as $machine) {
            $folder = $machine->defaultFolder($project);
            if ($machine->status === Machine::ACTIVE && $folder !== null && $folder !== '') {
                $found[] = [$machine, $folder];
            }
        }
        return $found;
    }

    /** Tells the holder of the first look and the first edit of a day of each person; the journal has them all. */
    private function visit(Member $m, Machine $machine, bool $edit): void {
        $key = $machine->id . ':' . $m->id . ($edit ? ':edit' : ':read');
        $day = date('Y-m-d');
        if ($this->visited === null || $machine->memberId === $m->id || ($this->visits[$key] ?? '') === $day) {
            return;
        }
        $this->visits[$key] = $day;
        $visited = $this->visited;
        EventLoop::queue(static fn() => $visited($machine, $m, $edit));
    }

    /** Why the folders of a machine are not read now: `offline`, or `old` — its client does not know how; null — they are. */
    public function why(Machine $machine): ?string {
        return match (true) {
            !$this->hub->online($machine->id) => 'offline',
            !in_array('explore', $machine->capabilities, true) => 'old',
            default => null,
        };
    }

    /**
     * @param list<string> $paths
     * @return list<array{repo: bool, count: int, items: list<array{name: string, kind: 'file'|'folder'|'link', size: int, modified: int, repo: bool}>}|null>
     *         by the folders asked, null — not a folder there; shorter than asked when the answer was full
     * @throws MachineFailure
     */
    public function list(Machine $machine, string $dir, array $paths, Cancellation $cancellation): array {
        $answer = $this->ask($machine, 'explore.list', ['dir' => $dir, 'paths' => $paths], $cancellation);
        /** @var mixed $folders */
        $folders = $answer['folders'] ?? null;
        if (!is_array($folders)) {
            throw new MachineFailure(t('machine.console.bad_answer'));
        }
        $out = [];
        /** @var mixed $f */
        foreach (array_slice(array_values($folders), 0, count($paths)) as $f) {
            if (!is_array($f) || ($f['state'] ?? null) !== 'ready' || !is_array($f['items'] ?? null)) {
                $out[] = null;
                continue;
            }
            /** @var array<array-key, mixed> $listed */
            $listed = $f['items'];
            $items = [];
            /** @var mixed $e */
            foreach (array_slice($listed, 0, 1000) as $e) {
                /** @var mixed $name */
                $name = is_array($e) ? ($e['name'] ?? null) : null;
                if (!is_array($e) || !is_string($name) || str_contains($name, '/') || !self::path($name)) {
                    continue;
                }
                $kind = self::kind($e['kind'] ?? null);
                $items[] = ['name' => $name, 'kind' => $kind, 'size' => max(0, self::number($e, 'size')), 'modified' => self::number($e, 'modified'), 'repo' => $kind === 'folder' && ($e['repo'] ?? false) === true];
            }
            $out[] = ['repo' => ($f['repo'] ?? false) === true, 'count' => max(count($items), self::number($f, 'count')), 'items' => $items];
        }
        return $out;
    }

    /**
     * @return array{real: string, size: int, modified: int, text: bool} `real` — from the root, links resolved
     * @throws MachineFailure
     */
    public function about(Machine $machine, string $dir, string $path, Cancellation $cancellation): array {
        $answer = $this->ask($machine, 'explore.about', ['dir' => $dir, 'path' => $path], $cancellation);
        /** @var mixed $real */
        $real = $answer['real'] ?? null;
        if (!is_string($real) || !self::path($real)) {
            throw new MachineFailure(t('machine.console.bad_answer'));
        }
        return ['real' => $real, 'size' => max(0, self::number($answer, 'size')), 'modified' => self::number($answer, 'modified'), 'text' => ($answer['text'] ?? false) === true];
    }

    /**
     * @return array{items: list<array{path: string, kind: 'file'|'folder'|'link'}>, more: bool}
     * @throws MachineFailure
     */
    public function find(Machine $machine, string $dir, string $query, Cancellation $cancellation): array {
        $answer = $this->ask($machine, 'explore.find', ['dir' => $dir, 'query' => $query], $cancellation);
        /** @var mixed $listed */
        $listed = $answer['items'] ?? null;
        $items = [];
        /** @var mixed $e */
        foreach (is_array($listed) ? array_slice($listed, 0, 200) : [] as $e) {
            /** @var mixed $path */
            $path = is_array($e) ? ($e['path'] ?? null) : null;
            if (is_array($e) && is_string($path) && self::path($path)) {
                $items[] = ['path' => $path, 'kind' => self::kind($e['kind'] ?? null)];
            }
        }
        return ['items' => $items, 'more' => ($answer['more'] ?? false) === true];
    }

    /**
     * The content of a file by the path `about` told: it comes whole and checked by its sum before a byte goes on.
     *
     * @return array{ReadableStream, int}
     * @throws MachineFailure
     */
    public function read(Member $m, Machine $machine, string $dir, string $path, Cancellation $cancellation): array {
        $local = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'explorer-' . bin2hex(random_bytes(8));
        $lock = $this->one->acquire((string) $machine->id);
        try {
            $got = $this->journalled($m, $machine, 'explorer read ' . (MachineTarget::resolve($path, $dir) ?? $path), function () use ($machine, $dir, $path, $local, $cancellation): array {
                $accept = static fn(int $size): ?string => $size > self::FILE_MAX ? t('machine.files.broken') : null;
                return $this->files->fetch($machine, 'explore.read', ['dir' => $dir, 'path' => $path, 'max' => self::FILE_MAX], $local, $cancellation, $accept);
            });
            $file = openFile($local, 'r');
        } catch (Throwable $e) {
            @unlink($local);
            throw $e;
        } finally {
            $lock->release();
        }
        // an open file is read to its end though it has no name any more; where that is not so it goes when it is closed
        if (!@unlink($local)) {
            $file->onClose(static function () use ($local): void {
                @unlink($local);
            });
        }
        return [$file, $got['size']];
    }

    /**
     * @return array{exitCode: int, out: string, cut: bool, timedOut: bool} as a look into the sandbox
     * @throws MachineFailure
     */
    public function git(Member $m, Machine $machine, string $dir, GitQuestion $question, Cancellation $cancellation): array {
        if (!in_array('git', $machine->capabilities, true)) {
            // no git there: the folder has no repositories for a person, and nothing else is asked
            return ['exitCode' => $question->op === 'repos' ? 0 : 3, 'out' => '', 'cut' => false, 'timedOut' => false];
        }
        if ($question->later && !in_array('git.branches', $machine->capabilities, true)) {
            throw new MachineFailure(t('machine.console.bad_answer'), true);
        }
        $ask = fn(): array => $this->printed($machine, $dir, $question, $cancellation);
        if (!$question->content) {
            return $ask();
        }
        $path = ltrim((string) ($question->fields['repo'] ?? '') . '/' . (string) ($question->fields['path'] ?? ''), '/');
        return $this->journalled($m, $machine, 'explorer git ' . $question->op . ' ' . (MachineTarget::resolve($path, $dir) ?? $path), $ask);
    }

    /**
     * Changes a repository there: the client knows the deeds by their names and makes the commands itself. The line in the
     * journal goes first; what git printed is told as it is.
     *
     * spec: brief/client-app.md#действия-git-и-удалённые-репозитории
     *
     * @param array<string, mixed> $fields
     * @return array{code: int, out: string}
     * @throws MachineFailure
     */
    public function act(Member $m, Machine $machine, string $dir, string $op, array $fields, float $seconds, Cancellation $cancellation): array {
        if (!in_array('git.act', $machine->capabilities, true)) {
            throw new MachineFailure(t('machine.console.bad_answer'), true);
        }
        $ask = function () use ($machine, $dir, $op, $fields, $seconds, $cancellation): array {
            $answer = $this->ask($machine, 'git.act', ['dir' => $dir, 'op' => $op] + $fields, $cancellation, $seconds);
            /** @var mixed $out */
            $out = $answer['out'] ?? null;
            $code = self::number($answer, 'exit', -1);
            if ($code < 0 || !is_string($out) || strlen($out) > 200_000) {
                throw new MachineFailure(t('machine.console.bad_answer'));
            }
            return ['code' => $code, 'out' => $out];
        };
        if ($op === 'remotes') {
            return $ask();
        }
        /** @var mixed $repo */
        $repo = $fields['repo'] ?? '';
        $repo = is_string($repo) ? $repo : '';
        $about = [];
        foreach (['name', 'url', 'branch', 'paths'] as $key) {
            /** @var mixed $one */
            foreach (array_slice((array) ($fields[$key] ?? []), 0, 20) as $one) {
                $about[] = is_string($one) ? $one : '';
            }
        }
        return $this->journalled($m, $machine, mb_substr('explorer git ' . $op . ' ' . (MachineTarget::resolve($repo, $dir) ?? $repo) . ' ' . implode(' ', $about), 0, 2000), $ask, 'write');
    }

    /** the longest text in base64 that goes with the request itself (512 KB), and a part of a longer one */
    private const TEXT_ONE = 699_052;
    private const TEXT_PART = 524_288;
    /** states of an edit a client may tell */
    private const EDITED = ['done', 'changed', 'exists', 'repository', 'unkept', 'denied', 'gone', 'failed'];

    /**
     * Changes a file there: `write`, `folder`, `move` or `drop`. The line in the journal goes first, without the text.
     *
     * spec: brief/connections.md#правка-и-слежение-на-машине
     *
     * @param array<string, string> $fields
     * @return string the state it ended with; `large` — the client of the machine takes no text by parts, nothing was written
     * @throws MachineFailure
     */
    public function edit(Member $m, Machine $machine, string $dir, string $op, array $fields, float $seconds, Cancellation $cancellation): string {
        if (!in_array('explore.edit', $machine->capabilities, true)) {
            throw new MachineFailure(t('machine.console.bad_answer'), true);
        }
        $names = [];
        foreach (['path', 'to'] as $key) {
            if (isset($fields[$key])) {
                $names[] = MachineTarget::resolve($fields[$key], $dir) ?? $fields[$key];
            }
        }
        return $this->journalled($m, $machine, mb_substr('explorer ' . $op . ' ' . implode(' -> ', $names), 0, 2000), function () use ($machine, $dir, $op, $fields, $seconds, $cancellation): string {
            $text = $fields['text'] ?? '';
            if (strlen($text) > self::TEXT_ONE) {
                if (!in_array('explore.parts', $machine->capabilities, true)) {
                    return 'large';
                }
                $id = bin2hex(random_bytes(8));
                // a length by four: each part of base64 is whole
                foreach (str_split($text, self::TEXT_PART) as $n => $part) {
                    $this->ask($machine, 'explore.part', ['dir' => $dir, 'id' => $id, 'n' => $n, 'text' => $part], $cancellation, $seconds);
                }
                unset($fields['text']);
                $fields['parts'] = $id;
            }
            /** @var mixed $state */
            $state = $this->ask($machine, 'explore.' . $op, ['dir' => $dir] + $fields, $cancellation, $seconds)['state'] ?? null;
            return is_string($state) && in_array($state, self::EDITED, true) ? $state : throw new MachineFailure(t('machine.console.bad_answer'));
        }, 'write');
    }

    /**
     * Asks a machine to tell for a while when something changes in folders a device shows; no folders — it shows none. The
     * folders of all devices go together. The machine tells that something changed, never what.
     *
     * spec: brief/connections.md#правка-и-слежение-на-машине
     *
     * @param list<string> $paths
     * @return int seconds it goes; 0 — the client of the machine does not know how
     * @throws MachineFailure
     */
    public function watch(Machine $machine, string $dir, int $device, array $paths, Cancellation $cancellation): int {
        if (!in_array('explore.watch', $machine->capabilities, true)) {
            return 0;
        }
        $key = $machine->id . "\0" . $dir;
        $all = array_filter($this->watched[$key] ?? [], static fn(array $w): bool => $w[1] > time());
        unset($all[$device], $this->watched[$key]);
        $folders = $paths;
        foreach ($all as [$theirs]) {
            array_push($folders, ...$theirs);
        }
        if ($paths !== []) {
            $all[$device] = [$paths, time() + self::WATCH_SECONDS];
        }
        if ($all !== []) {
            $this->watched[$key] = $all;
        }
        $this->ask($machine, 'explore.watch', ['dir' => $dir, 'paths' => array_slice(array_values(array_unique($folders)), 0, self::WATCH_FOLDERS), 'for' => self::WATCH_SECONDS], $cancellation);
        return self::WATCH_SECONDS;
    }

    /** @param Closure(int): void $told the folders of a machine changed */
    public function onWatched(Closure $told): void {
        $this->told = $told;
    }

    /**
     * The handler of the session of a machine: what its client tells of the folders is served here, the rest by the next
     * one. However often it tells, one word goes on in a while, and only when somebody watches.
     *
     * @param Closure(string, mixed, Session): mixed $next
     * @return Closure(string, mixed, Session): mixed
     */
    public function handler(Machine $machine, Closure $next): Closure {
        $id = $machine->id;
        return function (string $method, mixed $params, Session $s) use ($id, $next): mixed {
            if ($method !== 'explore.changed') {
                return $next($method, $params, $s);
            }
            $watched = array_filter(array_keys($this->watched), static fn(string $key): bool => str_starts_with($key, $id . "\0"));
            if ($watched !== [] && !isset($this->soon[$id])) {
                $this->soon[$id] = true;
                EventLoop::delay(0.3, function () use ($id): void {
                    unset($this->soon[$id]);
                    ($this->told)?->__invoke($id);
                });
            }
            return null;
        };
    }

    /**
     * @return array{exitCode: int, out: string, cut: bool, timedOut: bool}
     * @throws MachineFailure
     */
    private function printed(Machine $machine, string $dir, GitQuestion $question, Cancellation $cancellation): array {
        $lock = $this->looks->acquire((string) $machine->id);
        $stream = null;
        $whole = false;
        try {
            $session = $this->session($machine);
            $stream = $this->hub->openStream($session);
            /** @var mixed $answer */
            $answer = $session->request('git.read', ['dir' => $dir, 'op' => $question->op, 'stream' => $stream->id] + $question->fields, self::SECONDS, $cancellation);
            $exit = is_array($answer) ? self::number($answer, 'exit', -1) : -1;
            $size = is_array($answer) ? self::number($answer, 'size', -1) : -1;
            if ($exit < 0 || $size < 0 || $size > self::GIT_MAX) {
                throw new MachineFailure(t('machine.console.bad_answer'));
            }
            $out = '';
            while (($chunk = $stream->read($cancellation)) !== null) {
                $out .= $chunk;
                if (strlen($out) > $size) {
                    throw new MachineFailure(t('machine.console.bad_answer'));
                }
            }
            if (strlen($out) !== $size) {
                throw new MachineFailure(t('machine.files.broken'));
            }
            // both ends closed: the slot of the stream is free again
            $stream->closeWrite();
            $whole = true;
            return ['exitCode' => $exit, 'out' => $out, 'cut' => false, 'timedOut' => false];
        } catch (RpcError $e) {
            throw self::refusal($e);
        } catch (SessionClosed | \Mercurius\Device\ResetError) {
            throw new MachineFailure(t('machine.files.broken'), lost: true);
        } catch (\OverflowException) {
            throw new MachineFailure(t('machine.console.busy'));
        } finally {
            if (!$whole) {
                $stream?->reset('failed');
            }
            $lock->release();
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<array-key, mixed>
     * @throws MachineFailure
     */
    private function ask(Machine $machine, string $method, array $params, Cancellation $cancellation, float $seconds = self::SECONDS): array {
        $lock = $this->looks->acquire((string) $machine->id);
        try {
            /** @var mixed $answer */
            $answer = $this->session($machine)->request($method, $params, $seconds, $cancellation);
            return is_array($answer) ? $answer : throw new MachineFailure(t('machine.console.bad_answer'));
        } catch (RpcError $e) {
            throw self::refusal($e);
        } catch (SessionClosed) {
            throw new MachineFailure(t('machine.files.broken'), lost: true);
        } finally {
            $lock->release();
        }
    }

    private static function refusal(RpcError $e): MachineFailure {
        $refused = $e->getCode() === MachineConsole::REFUSED;
        return new MachineFailure(sprintf(t($refused ? 'machine.console.refused' : 'machine.console.failed'), mb_substr($e->getMessage(), 0, 300)), $refused);
    }

    /**
     * A person looks at a screen: a machine that is not here is not waited for.
     *
     * @throws MachineFailure
     */
    private function session(Machine $machine): \Mercurius\Device\Session {
        return $this->hub->session($machine->id) ?? throw new MachineFailure(sprintf(t('machine.console.not_online'), $machine->name, $machine->id), lost: true);
    }

    /**
     * spec: brief/connections.md#чтение-git-на-машине
     *
     * @template T
     * @param \Closure(): T $read
     * @return T
     * @throws MachineFailure
     */
    private function journalled(Member $m, Machine $machine, string $what, \Closure $read, string $class = 'read'): mixed {
        $record = ['member' => $m->id, 'run' => null, 'server' => 'machine:' . $machine->id, 'command' => SecretMasker::mask($what), 'class' => $class, 'exit' => null, 'ms' => null, 'error' => null];
        try {
            $this->audit->append(['event' => 'start'] + $record);
        } catch (Throwable $e) {
            $this->logger->error('Command journal is down; the explorer did not read', ['machine' => $machine->id, 'error' => $e::class]);
            throw new MachineFailure(t('server.server_console.zhurnal_komand_nedostupen_komanda_ne'));
        }
        $started = hrtime(true);
        $ended = ['event' => 'failed', 'error' => 'cancelled'];
        try {
            $result = $read();
            $ended = ['event' => 'done', 'exit' => 0];
            $this->visit($m, $machine, $class !== 'read');
            return $result;
        } catch (MachineFailure $e) {
            $ended = ['event' => $e->refused ? 'refused' : 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)];
            throw $e;
        } finally {
            try {
                $this->audit->append($ended + ['ms' => (int) ((hrtime(true) - $started) / 1_000_000)] + $record);
            } catch (Throwable $e) {
                $this->logger->error('The end of a reading of the explorer is not in the command journal', ['machine' => $machine->id, 'error' => $e::class]);
            }
        }
    }

    /** A path the protocol can carry back, written one way. */
    private static function path(string $path): bool {
        return $path !== '' && AppProjects::path($path) === $path;
    }

    /** @return 'file'|'folder'|'link' */
    private static function kind(mixed $kind): string {
        return $kind === 'folder' || $kind === 'link' ? $kind : 'file';
    }

    /** @param array<array-key, mixed> $from */
    private static function number(array $from, string $key, int $else = 0): int {
        /** @var mixed $n */
        $n = $from[$key] ?? null;
        return is_int($n) ? $n : $else;
    }
}
