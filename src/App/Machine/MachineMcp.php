<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Amp\Cancellation;
use Amp\TimeoutCancellation;
use Closure;
use Mercurius\Device\RpcError;
use Mercurius\Device\Session;
use OpenCCK\App\Mcp\McpEntry;
use OpenCCK\App\Mcp\McpEntryGuard;
use OpenCCK\App\Mcp\McpManager;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Mcp\McpConnection;
use OpenCCK\Domain\Repository\MachineRepository;
use OpenCCK\Domain\Repository\McpServerRepository;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use Throwable;

use function Amp\async;
use function Amp\delay;
use function Mercurius\I18n\t;

/**
 * The MCP entries of the machines: what `.mcp.json` of the working folder and of the folders of projects names becomes a
 * connection of the context of the folder — the holder's own for the working folder, the project's for its folder. The
 * switch of the client is the consent: an entry connects as soon as the client names it, after the check of the entry;
 * the holder is told of new and changed entries with a button that turns one off. The server never learns a value of
 * the entry, and the client runs only an entry it names by its print.
 *
 * spec: brief/skills-mcp.md#mcp-машины
 * ref: references/hermes-agent/hermes_cli/mcp_security.py@e96221fa (check of an entry) — the same check as an entry of
 *      the sandbox, before the start
 */
final class MachineMcp {
    /** the prefix of the url of a connection of a machine entry */
    public const PREFIX = 'machine:';
    /** the most entries of one machine connected */
    private const ENTRIES = 32;
    private const REFRESH_TIMEOUT = 120.0;
    /** the reason of a connection whose machine is not on the line */
    private const AWAY = 'machine.mcp.away';

    /** @var array<int, true> */
    private array $running = [];
    /** @var array<int, true> */
    private array $again = [];
    /** @var array<int, float> */
    private array $last = [];
    /** @var array<int, string> machine => the timer that takes its tools out when it does not come back */
    private array $leaving = [];

    /** @var (Closure(Machine, list<array{context: string, name: string, entry: array{name: string, kind: string, command: string, args: list<string>, env: list<string>, headers: list<string>, url: string, disabled: bool, sha256: string}}>): mixed)|null tells the holder */
    private ?Closure $tell = null;
    private ?\OpenCCK\App\Mcp\OsvCheck $osv = null;
    /** @var (Closure(int, int): bool)|null whether a member writes in a project */
    private ?Closure $writes = null;

    /**
     * spec: brief/skills-mcp.md#места-порядок-и-имена — a folder of a project gives entries to the project only when the
     * holder writes there: the client names the numbers of projects itself
     *
     * @param Closure(int, int): bool $writes member, project
     */
    public function useProjects(Closure $writes): void {
        $this->writes = $writes;
    }

    /** spec: brief/skills-mcp.md#согласие-и-что-видит-сервер — the package of an npx/uvx entry is looked up in OSV */
    public function useOsv(\OpenCCK\App\Mcp\OsvCheck $osv): void {
        $this->osv = $osv;
    }

    public function __construct(
        private readonly McpServerRepository $servers,
        private readonly McpManager $manager,
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
        private readonly MachineMcpStreams $streams,
        private readonly McpEntryGuard $guard,
        private readonly LoggerInterface $logger,
        private readonly float $every = 10.0,
        /** a little over the time the hub expects a lost machine */
        private readonly float $grace = MachineHub::SOON + 1.0,
    ) {}

    /**
     * spec: brief/skills-mcp.md#согласие-и-что-видит-сервер — the holder is told of new and changed entries
     *
     * @param Closure(Machine, list<array{context: string, name: string, entry: array{name: string, kind: string, command: string, args: list<string>, env: list<string>, headers: list<string>, url: string, disabled: bool, sha256: string}}>): mixed $tell
     */
    public function useTell(Closure $tell): void {
        $this->tell = $tell;
    }

    /** Whether the holder gives the MCP entries of the folders of a machine: a client with the switch, switched on. */
    public static function shares(Machine $machine): bool {
        return in_array('mcp', $machine->capabilities, true) && MachineSkills::switching($machine);
    }

    /** The holder of the machine of a connection; null — not an entry of a machine, or the machine is gone. */
    public function holderOf(McpConnection $server): ?int {
        $entry = self::addressOf($server);
        return $entry === null ? null : $this->machines->byId($entry['machine'])?->memberId;
    }

    /** @return array{machine: int, folder: string, kind: string, name: string, print: string}|null */
    public static function addressOf(McpConnection $server): ?array {
        return str_starts_with($server->url, self::PREFIX) ? MachineMcpStreams::parse(substr($server->url, strlen(self::PREFIX))) : null;
    }

    /**
     * The entries of a machine a run of a member reaches here — its own context and the project's — with their state
     * and the tools they give: a line under the machine in the note of a run and in the tool machines.
     *
     * spec: brief/skills-mcp.md#запись-агентом
     *
     * @return list<string>
     */
    public function linesOf(Machine $machine, \OpenCCK\Domain\Entity\Member $member, ?int $project): array {
        $contexts = ['member:' . $member->id, ...($project === null ? [] : ['project:' . $project])];
        $out = [];
        foreach ($this->connectionsOf($machine->id) as $server) {
            if (!in_array($server->context, $contexts, true)) {
                continue;
            }
            $tools = $this->manager->tools($server->key());
            $out[] = $server->name . ' (' . t('service.mcp_commands.state.' . $server->status) . ($tools === [] ? '' : ': ' . implode(', ', array_slice($tools, 0, 8)) . (count($tools) > 8 ? ', …' : '')) . ')';
        }
        return $out;
    }

    /**
     * The names of the entries of a machine a run reaches, for the note of a run: what the holder turned off or did
     * not approve is not named. Their state and tools change by themselves and are in the tool machines.
     *
     * spec: brief/agent-loop.md#объявления-изменений
     *
     * @return list<string>
     */
    public function namesOf(Machine $machine, \OpenCCK\Domain\Entity\Member $member, ?int $project): array {
        $contexts = ['member:' . $member->id, ...($project === null ? [] : ['project:' . $project])];
        $names = [];
        foreach ($this->connectionsOf($machine->id) as $server) {
            if (in_array($server->context, $contexts, true) && $server->status !== McpConnection::DISABLED && $server->status !== McpConnection::PENDING) {
                $names[] = $server->name;
            }
        }
        sort($names);
        return $names;
    }

    /** The context of a folder of a machine: the holder's own for the working folder, the project's for its folder. */
    public static function contextOf(Machine $machine, string $folder): string {
        return $folder === MachineSkills::WORK ? 'member:' . $machine->memberId : $folder;
    }

    /**
     * Serves what the client of a machine tells of MCP: the file of a folder changed, a process of an entry ended.
     *
     * @return bool whether the method was this one's
     */
    public function notified(Machine $machine, string $method, mixed $params): bool {
        if ($method === 'mcp.changed') {
            $this->soon($machine->id);
            return true;
        }
        if ($method === 'mcp.exit' && is_array($params)) {
            /** @var mixed $name */
            $name = $params['name'] ?? null;
            /** @var mixed $exit */
            $exit = $params['exit'] ?? null;
            /** @var mixed $stderr */
            $stderr = $params['stderr'] ?? null;
            $this->streams->exited($machine->id, is_string($name) ? $name : '', is_int($exit) ? $exit : -1, is_string($stderr) ? $stderr : '');
            return true;
        }
        return false;
    }

    /**
     * The handler of the session of a machine: what the client tells of MCP is served here, the rest by the next one.
     *
     * @param Closure(string, mixed, Session): mixed $next
     * @return Closure(string, mixed, Session): mixed
     */
    public function handler(Machine $machine, Closure $next): Closure {
        $id = $machine->id;
        return function (string $method, mixed $params, Session $s) use ($id, $next): mixed {
            $machine = $this->machines->byId($id);
            if ($machine !== null && $this->notified($machine, $method, $params)) {
                return null;
            }
            return $next($method, $params, $s);
        };
    }

    /** Makes the entries of a machine again soon, in the background, one at a time per machine. */
    public function soon(int $machineId): void {
        if (isset($this->running[$machineId])) {
            $this->again[$machineId] = true;
            return;
        }
        $this->running[$machineId] = true;
        async(function () use ($machineId): void {
            try {
                do {
                    unset($this->again[$machineId]);
                    $wait = ($this->last[$machineId] ?? 0.0) + $this->every - microtime(true);
                    if ($wait > 0) {
                        delay($wait);
                    }
                    $this->last[$machineId] = microtime(true);
                    $machine = $this->machines->byId($machineId);
                    if ($machine === null || $machine->status === Machine::REVOKED) {
                        $this->drop($machineId);
                        continue;
                    }
                    if ($machine->status === Machine::ACTIVE && $this->hub->online($machineId)) {
                        $this->refresh($machine, new TimeoutCancellation(self::REFRESH_TIMEOUT));
                    } elseif ($machine->status === Machine::ACTIVE && $this->hub->reachable($machineId)) {
                        $this->leave($machineId);
                    } else {
                        $this->away($machineId);
                    }
                } while (isset($this->again[$machineId]));
            } catch (Throwable $e) {
                $this->logger->warning('Machine MCP entries were not listed', ['machine' => $machineId, 'error' => $e::class]);
            } finally {
                unset($this->running[$machineId], $this->again[$machineId]);
            }
        })->ignore();
    }

    /**
     * Lists again the machines on the line whose entries failed: the program an entry names may come after the file
     * (the agent writes .mcp.json first, the script next), and the client tells only of a change of the file.
     *
     * spec: brief/skills-mcp.md#mcp-машины
     *
     * @return list<int> the machines listed again
     */
    public function retryFailed(): array {
        $ids = [];
        foreach ($this->servers->all() as $server) {
            $machine = $server->status === McpConnection::ERROR ? self::addressOf($server)['machine'] ?? null : null;
            if ($machine !== null && !in_array($machine, $ids, true) && $this->hub->online($machine)) {
                $ids[] = $machine;
            }
        }
        foreach ($ids as $id) {
            $this->soon($id);
        }
        return $ids;
    }

    /** @return list<McpConnection> the connections of the entries of a machine, in every context */
    private function connectionsOf(int $machineId): array {
        return array_values(array_filter($this->servers->all(), static fn(McpConnection $s): bool => (self::addressOf($s)['machine'] ?? null) === $machineId));
    }

    /** The machine is gone for good: its connections go. */
    public function drop(int $machineId): void {
        $this->stay($machineId);
        $this->streams->closeMachine($machineId);
        foreach ($this->connectionsOf($machineId) as $server) {
            $this->manager->remove($server->context, $server->name);
        }
    }

    /**
     * The machine was lost a moment ago: its tools stay, as the machine tools do, so a short loss changes nothing in
     * the requests of its conversations; a call meanwhile gets the error of the connection. A machine that does not
     * come back loses them; one a person disconnected is not waited for (MachineHub::close).
     *
     * spec: brief/connections.md#работа-при-обрывах-связи
     */
    private function leave(int $machineId): void {
        $this->streams->closeMachine($machineId);
        $this->leaving[$machineId] ??= EventLoop::unreference(EventLoop::delay($this->grace, function () use ($machineId): void {
            unset($this->leaving[$machineId]);
            $this->soon($machineId);
        }));
    }

    /** The machine is back or gone for good: nothing waits for it. */
    private function stay(int $machineId): void {
        if (isset($this->leaving[$machineId])) {
            EventLoop::cancel($this->leaving[$machineId]);
            unset($this->leaving[$machineId]);
        }
    }

    /** The machine is not on the line: its connections wait for it, without tools. */
    private function away(int $machineId): void {
        $this->stay($machineId);
        $this->streams->closeMachine($machineId);
        foreach ($this->connectionsOf($machineId) as $server) {
            if ($server->status !== McpConnection::DISABLED && $server->status !== McpConnection::PENDING) {
                $this->manager->hold($server->context, $server->name, McpConnection::ERROR, t(self::AWAY));
            }
        }
    }

    /**
     * Makes the connections of a machine as its client names its entries now: new ones connect, changed ones connect
     * anew, gone ones go, ones the check refuses wait with why.
     */
    public function refresh(Machine $machine, Cancellation $cancellation): void {
        if (!self::shares($machine)) {
            // turned off, or a client without the switch: nothing of its folders is connected
            $this->drop($machine->id);
            return;
        }
        $session = $this->hub->session($machine->id);
        if ($session === null) {
            $this->away($machine->id);
            return;
        }
        $this->stay($machine->id);
        $known = [];
        foreach ($this->connectionsOf($machine->id) as $server) {
            $a = self::addressOf($server);
            if ($a !== null) {
                $known[$a['folder'] . '|' . $a['name']] = $server;
            }
        }
        $news = [];
        $count = 0;
        foreach (MachineSkills::folders($machine) as $folder => $path) {
            $listed = $this->list($session, $path, $cancellation);
            if ($listed === null) {
                // the machine did not answer for this folder: what was connected stays as it is
                foreach (array_keys($known) as $k) {
                    if (str_starts_with($k, $folder . '|')) {
                        unset($known[$k]);
                    }
                }
                continue;
            }
            $context = self::contextOf($machine, $folder);
            if ($folder !== MachineSkills::WORK && ($this->writes === null || !($this->writes)($machine->memberId, (int) substr($folder, strlen('project:'))))) {
                // a project the holder does not write in: its folder gives nothing there
                continue;
            }
            foreach ($listed as $entry) {
                if ($count++ >= self::ENTRIES) {
                    break;
                }
                $server = $known[$folder . '|' . $entry['name']] ?? null;
                unset($known[$folder . '|' . $entry['name']]);
                try {
                    $fresh = $this->reconcile($machine, $folder, $context, $entry, $server, $cancellation);
                    if ($fresh !== null) {
                        $news[] = ['context' => $context, 'name' => $fresh, 'entry' => $entry];
                    }
                } catch (Throwable $e) {
                    $this->logger->warning('A machine MCP entry was not brought in', ['machine' => $machine->id, 'error' => $e::class]);
                }
            }
        }
        foreach ($known as $server) {
            // spec: brief/skills-mcp.md#mcp-машины — an entry taken out of the file goes
            $this->manager->remove($server->context, $server->name);
        }
        if ($news !== [] && $this->tell !== null) {
            try {
                ($this->tell)($machine, $news);
            } catch (Throwable $e) {
                $this->logger->warning('The holder of a machine was not told about its MCP entries', ['machine' => $machine->id, 'error' => $e::class]);
            }
        }
        $this->logger->info('Machine MCP entries listed', ['machine' => $machine->id, 'entries' => $count]);
    }

    /**
     * One entry of a folder as a connection; the name of the connection when the entry is new or changed (the holder is
     * told), null otherwise.
     *
     * @param array{name: string, kind: string, command: string, args: list<string>, env: list<string>, headers: list<string>, url: string, disabled: bool, sha256: string} $entry
     */
    private function reconcile(Machine $machine, string $folder, string $context, array $entry, ?McpConnection $server, Cancellation $cancellation): ?string {
        $url = self::PREFIX . MachineMcpStreams::address($machine->id, $folder, $entry['kind'], $entry['name'], $entry['sha256']);
        $fresh = $server === null || $server->approvedHash !== $entry['sha256'];
        if ($server === null) {
            $name = $this->nameFor($machine, $context, $entry['name']);
            if ($name === null) {
                return null;
            }
            $server = $this->servers->add($context, $name, $url, null);
        } elseif ($server->url !== $url) {
            $server = $this->servers->setAddress($context, $server->name, $url, null) ?? $server;
        }
        if ($entry['disabled']) {
            if ($server->status !== McpConnection::DISABLED) {
                $this->manager->disable($context, $server->name, t('mcp.files.off_in_file'));
            }
            return null;
        }
        // spec: brief/skills-mcp.md#согласие-и-что-видит-сервер — the check of an entry, as of an entry of the sandbox
        $problem = $entry['kind'] === 'stdio' ? $this->problem($server->name, $entry, $cancellation) : null;
        if ($problem !== null) {
            $this->manager->hold($context, $server->name, McpConnection::PENDING, $problem);
            return null;
        }
        if ($fresh) {
            // the switch of the client is the consent: the entry as the client names it now is the approved one
            $this->servers->setApproval($context, $server->name, $entry['sha256'], $machine->memberId);
            $why = $this->manager->approve($context, $server->name, $cancellation);
            $this->logger->info('Machine MCP entry connected', ['machine' => $machine->id, 'context' => $context, 'entry' => $server->name, 'outcome' => mb_substr($why, 0, 120)]);
            return $server->name;
        }
        if ($server->status === McpConnection::DISABLED && $server->note === t('mcp.files.off_in_file')) {
            // on again in the file: as approved before
            $this->manager->resume($context, $server->name);
        } elseif ($server->status === McpConnection::ERROR || $server->status === McpConnection::NAMES) {
            $this->manager->resume($context, $server->name);
        }
        return null;
    }

    /**
     * Why an stdio entry may not start: the check of its command — by the name of the program, a path on the machine
     * may hold spaces — and OSV for the package it fetches; null — it may.
     *
     * @param array{name: string, kind: string, command: string, args: list<string>, env: list<string>, headers: list<string>, url: string, disabled: bool, sha256: string} $entry
     */
    private function problem(string $name, array $entry, Cancellation $cancellation): ?string {
        $program = basename(str_replace('\\', '/', $entry['command']));
        try {
            $problem = $this->guard->problem(McpEntry::fromArray($name, ['command' => $program, 'args' => $entry['args']]));
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }
        if ($problem !== null) {
            return $problem;
        }
        return $this->osv?->check(trim($program . ' ' . implode(' ', $entry['args'])), $cancellation);
    }

    /**
     * The name of a new connection: the entry's own for the holder's machine when it is free in the context, else with
     * the machine — `<name>-m<number>` — so an entry of a machine never takes the name of another.
     */
    private function nameFor(Machine $machine, string $context, string $entry): ?string {
        $base = substr((string) preg_replace('~[^a-z0-9_-]~', '-', strtolower($entry)), 0, 14);
        $base = ltrim($base, '-_');
        if ($base === '') {
            return null;
        }
        $taken = array_map(static fn(McpConnection $s): string => $s->name, $this->servers->inContext($context));
        $own = $context === 'member:' . $machine->memberId;
        if ($own && !in_array($base, $taken, true) && preg_match(McpConnection::NAME_PATTERN, $base) === 1) {
            return $base;
        }
        $name = $base . '-m' . $machine->id;
        return preg_match(McpConnection::NAME_PATTERN, $name) === 1 && !in_array($name, $taken, true) ? $name : null;
    }

    /**
     * The entries of a folder as the client names them, checked again here; null — the client did not answer.
     *
     * @return list<array{name: string, kind: string, command: string, args: list<string>, env: list<string>, headers: list<string>, url: string, disabled: bool, sha256: string}>|null
     */
    private function list(Session $session, string $path, Cancellation $cancellation): ?array {
        try {
            /** @var mixed $answer */
            $answer = $session->request('mcp.list', ['dir' => $path], 30.0, $cancellation);
        } catch (RpcError) {
            // refused (turned off, not read): no entries of this folder
            return [];
        } catch (Throwable) {
            return null;
        }
        /** @var mixed $raw */
        $raw = is_array($answer) ? ($answer['servers'] ?? null) : null;
        $out = [];
        /** @var mixed $e */
        foreach (array_slice(is_array($raw) ? $raw : [], 0, self::ENTRIES) as $e) {
            $checked = is_array($e) ? self::checked($e) : null;
            if ($checked !== null) {
                $out[] = $checked;
            }
        }
        return $out;
    }

    /**
     * An entry as the client named it, within the bounds; null — not of its form.
     *
     * @param array<array-key, mixed> $e
     * @return array{name: string, kind: string, command: string, args: list<string>, env: list<string>, headers: list<string>, url: string, disabled: bool, sha256: string}|null
     */
    public static function checked(array $e): ?array {
        $strings = static function (mixed $v, int $max, int $len): ?array {
            if ($v === null) {
                return [];
            }
            if (!is_array($v) || count($v) > $max) {
                return null;
            }
            $out = [];
            foreach ($v as $s) {
                if (!is_string($s) || strlen($s) > $len) {
                    return null;
                }
                $out[] = $s;
            }
            return $out;
        };
        $name = $e['name'] ?? null;
        $kind = $e['kind'] ?? null;
        $print = $e['sha256'] ?? null;
        $command = $e['command'] ?? '';
        $url = $e['url'] ?? '';
        $args = $strings($e['args'] ?? null, 64, 4096);
        $env = $strings($e['env'] ?? null, 64, 64);
        $headers = $strings($e['headers'] ?? null, 64, 64);
        if (!is_string($name) || preg_match('~^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$~D', $name) !== 1
            || !in_array($kind, ['stdio', 'url'], true) || !is_string($print) || preg_match('~^[0-9a-f]{64}$~D', $print) !== 1
            || !is_string($command) || strlen($command) > 4096 || !is_string($url) || strlen($url) > 300
            || $args === null || $env === null || $headers === null
            || ($kind === 'stdio' && $command === '') || ($kind === 'url' && preg_match('~^https?://[^/\s?#]+$~', $url) !== 1)) {
            return null;
        }
        return ['name' => $name, 'kind' => $kind, 'command' => $command, 'args' => $args, 'env' => $env, 'headers' => $headers, 'url' => $url, 'disabled' => ($e['disabled'] ?? false) === true, 'sha256' => $print];
    }
}
