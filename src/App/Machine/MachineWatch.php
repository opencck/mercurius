<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Amp\CancelledException;
use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use Closure;
use Mercurius\Device\RpcError;
use Mercurius\Device\Session;
use OpenCCK\App\Api\AppChatError;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\CommandAuditRepository;
use OpenCCK\Domain\Repository\MachineRepository;
use OpenCCK\Domain\Repository\MachineWatcherRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function Amp\async;
use function Amp\delay;

/**
 * The live screen and sound of a machine for a person in the client app. The holder of the machine and the owner of
 * the agent look at once; the owner of a project and its members with the write level — after the holder's «yes» on a
 * card, once or for good. The device that opened a view asks for each next picture itself, so a picture never goes to
 * another device, a slow one gets the last picture, and one that went away is noticed. Nothing of a view is kept,
 * written to a log or given to a model: only who looked at what and for how long goes into the journal of commands.
 *
 * spec: brief/connections.md#живой-экран-и-звук
 */
final class MachineWatch {
    public const SCREEN = 'screen';
    public const AUDIO = 'audio';
    public const SOURCES = ['mic', 'system', 'both'];
    /** views of one kind a machine shows at once; the client holds the same bound */
    public const PER_MACHINE = 3;
    /** a view ends by itself after this: looking on is a new view, told again */
    public const SECONDS_MAX = 1800.0;
    /** a device that stopped asking is gone */
    private const GONE_AFTER = 20.0;
    /** the right is checked again this often while a view goes on */
    private const CHECK_EVERY = 30.0;
    /** the longest wait of one ask for the next picture or sound */
    private const WAIT = 10.0;
    /** a picture larger than this does not fit in one message to the device: it is left out */
    public const JPEG_MAX = 700_000;
    private const FRAME_MAX = 4 << 20;
    /** the sound held for a device that is late: one second */
    private const SOUND_MAX = 32_000;
    /** a card waits this long; the «yes» of it serves one start within the same time */
    private const ASK_SECONDS = 300.0;
    /** the holder is told of the same person and kind at most this often */
    private const TELL_EVERY = 300.0;
    private const SIDE = 1600;
    private const FPS = 5;

    /** @var array<string, MachineView> */
    private array $views = [];
    /** @var array<string, array{at: float, state: 'asked'|'yes'|'no'}> cards by machine:member:kind */
    private array $asks = [];
    /** @var array<string, float> */
    private array $told = [];
    /** @var (Closure(Machine, Member, string, ?int): bool)|null */
    private ?Closure $ask = null;
    /** @var (Closure(Machine, Member, string): void)|null */
    private ?Closure $tell = null;

    /**
     * @param Closure(int, int): bool $writes whether a member has the write level in a project
     * @param Closure(int): ?Member $memberOf
     * @param Closure(): float $clock
     */
    public function __construct(
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
        private readonly MachineWatcherRepository $watchers,
        private readonly CommandAuditRepository $audit,
        private readonly Closure $writes,
        private readonly Closure $memberOf,
        private readonly Closure $clock,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * @param Closure(Machine, Member, string, ?int): bool $ask sends the holder a card; false — it did not go
     * @param Closure(Machine, Member, string): void $tell tells the holder that a person looks or listens now
     */
    public function useHolder(Closure $ask, Closure $tell): void {
        $this->ask = $ask;
        $this->tell = $tell;
    }

    /**
     * What of a machine may be looked at live, as its client named it: `screen`, `mic`, `system`, `both`.
     *
     * @return list<string>
     */
    public static function offers(Machine $machine): array {
        $out = in_array('watch', $machine->capabilities, true) ? [self::SCREEN] : [];
        foreach (self::SOURCES as $source) {
            if (in_array('listen:' . $source, $machine->capabilities, true)) {
                $out[] = $source;
            }
        }
        return $out;
    }

    /**
     * How a member may look at a machine: `direct`, `ask` — by the holder's card, null — not at all.
     *
     * @return 'direct'|'ask'|null
     */
    public function way(Member $m, Machine $machine, ?int $project): ?string {
        if ($machine->type !== Machine::TYPE_MACHINE || $machine->status !== Machine::ACTIVE || $m->status !== \OpenCCK\Domain\Entity\MemberStatus::Active) {
            return null;
        }
        if ($machine->memberId === $m->id || $m->isAgentOwner()) {
            return 'direct';
        }
        if ($project === null || !($this->writes)($m->id, $project)) {
            return null;
        }
        $in = $machine->projectId === null
            ? isset($machine->projectFolders[$project]) && ($this->writes)($machine->memberId, $project)
            : $machine->projectId === $project;
        return $in ? 'ask' : null;
    }

    /**
     * The screens of a machine and its sounds.
     *
     * @return array{displays: list<array{n: int, w: int, h: int, primary: bool}>, sources: list<string>}
     * @throws AppChatError
     * @throws RpcError
     */
    public function displays(Member $m, int $machineId, ?int $project): array {
        [$machine, $way] = $this->machine($m, $machineId, $project);
        $offers = self::offers($machine);
        $displays = [];
        // the monitors are told only to who may see them now
        $may = $way === 'direct' || $this->watchers->decision($machineId, $m->id, self::SCREEN) === 'always'
            || array_filter($this->views, static fn(MachineView $v): bool => $v->machine === $machineId && $v->member === $m->id && $v->kind === self::SCREEN && $v->ended === null) !== [];
        if ($may && in_array(self::SCREEN, $offers, true)) {
            /** @var mixed $answer */
            $answer = $this->session($machine)->request('watch.displays', (object) [], 15.0);
            /** @var mixed $list */
            $list = is_array($answer) ? $answer['displays'] ?? [] : [];
            /** @var mixed $d */
            foreach (is_array($list) ? array_slice($list, 0, 16) : [] as $d) {
                /** @var mixed $n */
                $n = is_array($d) ? $d['n'] ?? null : null;
                /** @var mixed $w */
                $w = is_array($d) ? $d['w'] ?? null : null;
                /** @var mixed $h */
                $h = is_array($d) ? $d['h'] ?? null : null;
                if (is_array($d) && is_int($n) && is_int($w) && is_int($h)) {
                    $displays[] = ['n' => $n, 'w' => $w, 'h' => $h, 'primary' => ($d['primary'] ?? false) === true];
                }
            }
        }
        return ['displays' => $displays, 'sources' => array_values(array_diff($offers, [self::SCREEN]))];
    }

    /**
     * Opens a view for a device; `asked` — the holder has a card, the device asks again until it is decided.
     *
     * @param string $target a source of sound, or the number of a screen
     * @return array{state: 'live', watch: string}|array{state: 'asked'}
     * @throws AppChatError not_found, forbidden (the holder said no), limit
     * @throws RpcError what the machine answered
     */
    public function open(Member $m, int $device, int $machineId, ?int $project, string $kind, string $target): array {
        [$machine, $way] = $this->machine($m, $machineId, $project);
        $display = 0;
        if ($kind === self::SCREEN) {
            $display = preg_match('/^[1-9]\d?$/D', $target) === 1 ? (int) $target : 1;
        }
        if (!in_array($kind === self::SCREEN ? self::SCREEN : $target, self::offers($machine), true) || !in_array($kind, [self::SCREEN, self::AUDIO], true)) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        $word = $way === 'ask' ? $this->allowed($machine, $m, $kind, $project) : 'always';
        if ($word === 'asked') {
            return ['state' => 'asked'];
        }
        $busy = 0;
        foreach ($this->views as $id => $v) {
            if ($v->device === $device && $v->kind === $kind) {
                // one view of a kind a device: a new one takes the place of the one before
                $this->end($v, 'replaced');
                unset($this->views[$id]);
            } elseif ($v->machine === $machineId && $v->kind === $kind && $v->ended === null) {
                $busy++;
            }
        }
        if ($busy >= self::PER_MACHINE) {
            throw new AppChatError(AppChatError::LIMIT);
        }
        $record = ['member' => $m->id, 'run' => null, 'server' => 'machine:' . $machineId, 'command' => $kind === self::SCREEN ? 'watch screen ' . $display : 'watch sound ' . $target, 'class' => 'read', 'exit' => null, 'ms' => null, 'error' => null];
        // spec: brief/connections.md#команды-на-машине — what is not in the journal does not happen
        $this->audit->append(['event' => 'start'] + $record);
        $session = $this->session($machine);
        $stream = $this->hub->openStream($session);
        try {
            $session->request(
                $kind === self::SCREEN ? 'watch.screen' : 'watch.audio',
                ['stream' => $stream->id, 'viewer' => mb_substr($m->displayName ?? '', 0, 48) . ' (#' . $m->id . ')'] + ($kind === self::SCREEN ? ['display' => $display, 'side' => self::SIDE, 'fps' => self::FPS] : ['source' => $target]),
                20.0,
            );
        } catch (Throwable $e) {
            $stream->reset('refused');
            $this->journal(['event' => 'refused', 'error' => mb_substr($e->getMessage(), 0, 300)] + $record);
            throw $e instanceof RpcError ? new RpcError(mb_substr($e->getMessage(), 0, 300), \OpenCCK\App\Api\AppProtocol::NOT_FOUND) : $e;
        }
        $now = ($this->clock)();
        $id = bin2hex(random_bytes(16));
        $view = $this->views[$id] = new MachineView($id, $m->id, $device, $machineId, $project, $kind, $stream, $now, $record, $now, $now, $word === 'once');
        // the word may be taken back while the journal and the machine answered
        if (!$this->still($view)) {
            $this->end($view, 'right');
            unset($this->views[$id]);
            throw new AppChatError(AppChatError::FORBIDDEN);
        }
        async(fn() => $this->read($view))->ignore();
        $this->logger->info('Machine watched live', ['machine' => $machineId, 'member' => $m->id, 'kind' => $kind]);
        $key = $machineId . ':' . $m->id . ':' . $kind;
        if ($machine->memberId !== $m->id && $this->tell !== null && $now - ($this->told[$key] ?? -INF) >= self::TELL_EVERY) {
            $this->told[$key] = $now;
            ($this->tell)($machine, $m, $kind);
        }
        return ['state' => 'live', 'watch' => $id];
    }

    /**
     * The next picture after `after`, or the sound since the last ask; waits for it a while. Only the device that
     * opened the view is answered.
     *
     * @return array<string, mixed> `seq` with a picture (`w`, `h`, `jpeg`) or a sound (`pcm`); `seq` alone — nothing new
     *         yet; `ended` with why
     * @throws AppChatError not_found
     */
    public function next(Member $m, int $device, string $id, int $after): array {
        $v = $this->own($m, $device, $id);
        $v->asked = ($this->clock)();
        if (!$v->news($after)) {
            // a second ask of the same view lets the first one go
            $v->wake();
            /** @var DeferredFuture<null> $wait */
            $wait = new DeferredFuture();
            $v->wait = $wait;
            try {
                $wait->getFuture()->await(new TimeoutCancellation(self::WAIT));
            } catch (CancelledException) {
                // nothing new for a while: the device asks again
            }
            $v->asked = ($this->clock)();
        }
        if ($v->ended !== null && $v->sound === '') {
            unset($this->views[$id]);
            return ['ended' => $v->ended];
        }
        if ($v->kind === self::AUDIO) {
            $sound = $v->sound;
            $v->sound = '';
            return ['seq' => $v->seq] + ($sound === '' ? [] : ['pcm' => base64_encode($sound)]);
        }
        return $v->frame === null || $v->seq <= $after ? ['seq' => $v->seq]
            : ['seq' => $v->seq, 'w' => $v->frame['w'], 'h' => $v->frame['h'], 'jpeg' => base64_encode($v->frame['jpeg'])];
    }

    /** The device looks no more. */
    public function close(Member $m, int $device, string $id): void {
        $v = $this->views[$id] ?? null;
        if ($v !== null && $v->device === $device && $v->member === $m->id) {
            $this->end($v, 'closed');
            unset($this->views[$id]);
        }
    }

    /** Ends what is over: a device gone, a right lost, the longest time reached. Called every few seconds. */
    public function sweep(): void {
        $now = ($this->clock)();
        foreach ($this->views as $id => $v) {
            if ($now - $v->asked > self::GONE_AFTER) {
                $this->end($v, 'gone');
                unset($this->views[$id]);
                continue;
            }
            if ($v->ended !== null) {
                continue;
            }
            if ($now - $v->started > self::SECONDS_MAX) {
                $this->end($v, 'time');
            } elseif ($now - $v->checked > self::CHECK_EVERY) {
                $v->checked = $now;
                if (!$this->still($v)) {
                    $this->end($v, 'right');
                }
            }
        }
        $this->asks = array_filter($this->asks, static fn(array $a): bool => $now - $a['at'] < self::ASK_SECONDS);
        $this->told = array_filter($this->told, static fn(float $at): bool => $now - $at < self::TELL_EVERY);
    }

    /** A machine was disconnected, forgotten or taken from a project: its views go on only for who may look still. */
    public function changed(Machine $machine): void {
        foreach ($this->views as $v) {
            if ($v->machine === $machine->id && !$this->still($v)) {
                $this->end($v, 'right');
            }
        }
    }

    /**
     * What the holder pressed on the card.
     *
     * @param 'once'|'always'|'no'|'never' $decision
     * @return bool false — the card is out of date
     */
    public function decide(Machine $machine, int $memberId, string $kind, string $decision): bool {
        $key = $machine->id . ':' . $memberId . ':' . $kind;
        $asked = $this->asks[$key] ?? null;
        if ($asked === null || $asked['state'] !== 'asked' || ($this->clock)() - $asked['at'] >= self::ASK_SECONDS) {
            return false;
        }
        if ($decision === 'always' || $decision === 'never') {
            $this->watchers->decide($machine->id, $memberId, $kind, $decision);
            unset($this->asks[$key]);
            return true;
        }
        $this->asks[$key] = ['at' => ($this->clock)(), 'state' => $decision === 'once' ? 'yes' : 'no'];
        return true;
    }

    /**
     * Whom the holder let look or refused for good.
     *
     * @return list<array{member: int, kind: string, decision: string}>
     */
    public function watchers(Machine $machine): array {
        return $this->watchers->of($machine->id);
    }

    /**
     * The holder takes a decision back: the view of that person ends, the next one asks again.
     */
    public function forget(Member $m, int $machineId, int $memberId, string $kind): bool {
        $machine = $this->machines->byId($machineId);
        if ($machine === null || $machine->memberId !== $m->id || !$this->watchers->forget($machineId, $memberId, $kind)) {
            return false;
        }
        foreach ($this->views as $v) {
            if ($v->machine === $machineId && $v->member === $memberId && $v->kind === $kind) {
                $this->end($v, 'right');
            }
        }
        return true;
    }

    /** Views open now, for the metrics. */
    public function count(): int {
        return count(array_filter($this->views, static fn(MachineView $v): bool => $v->ended === null));
    }

    /**
     * The handler of the session of a machine: the client tells why a view ended.
     *
     * @param Closure(string, mixed, Session): mixed $next
     * @return Closure(string, mixed, Session): mixed
     */
    public function handler(Machine $machine, Closure $next): Closure {
        $machineId = $machine->id;
        return function (string $method, mixed $params, Session $s) use ($machineId, $next): mixed {
            if ($method !== 'watch.ended') {
                return $next($method, $params, $s);
            }
            /** @var mixed $why */
            $why = is_array($params) ? $params['why'] ?? '' : '';
            foreach ($this->views as $v) {
                if ($v->machine === $machineId && is_array($params) && $v->stream->id === ($params['stream'] ?? null) && is_string($why)) {
                    $v->why = mb_substr($why, 0, 200);
                }
            }
            return null;
        };
    }

    /**
     * @return array{Machine, 'direct'|'ask'}
     * @throws AppChatError not_found — not a machine this member may look at here, or it is off the line
     */
    private function machine(Member $m, int $machineId, ?int $project): array {
        $machine = $this->machines->byId($machineId);
        $way = $machine === null ? null : $this->way($m, $machine, $project);
        if ($machine === null || $way === null || !$this->hub->online($machineId)) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        return [$machine, $way];
    }

    private function session(Machine $machine): Session {
        return $this->hub->session($machine->id) ?? throw new AppChatError(AppChatError::NOT_FOUND);
    }

    /**
     * The word of the holder; asks with a card when nothing was said.
     *
     * @return 'always'|'once'|'asked'
     * @throws AppChatError forbidden
     */
    private function allowed(Machine $machine, Member $m, string $kind, ?int $project): string {
        $saved = $this->watchers->decision($machine->id, $m->id, $kind);
        if ($saved !== null) {
            return $saved === 'always' ? 'always' : throw new AppChatError(AppChatError::FORBIDDEN);
        }
        $key = $machine->id . ':' . $m->id . ':' . $kind;
        $now = ($this->clock)();
        $asked = $this->asks[$key] ?? null;
        if ($asked !== null && $now - $asked['at'] < self::ASK_SECONDS) {
            if ($asked['state'] === 'yes') {
                // one «yes» is one start
                unset($this->asks[$key]);
                return 'once';
            }
            return $asked['state'] === 'asked' ? 'asked' : throw new AppChatError(AppChatError::FORBIDDEN);
        }
        // before the card goes: a second start meanwhile sends no second card
        $this->asks[$key] = ['at' => $now, 'state' => 'asked'];
        if ($this->ask === null || !($this->ask)($machine, $m, $kind, $project)) {
            unset($this->asks[$key]);
            throw new AppChatError(AppChatError::FORBIDDEN);
        }
        return 'asked';
    }

    /** Whether a view that goes on may go on: the person, the machine, the project and the holder's «never». */
    private function still(MachineView $v): bool {
        $machine = $this->machines->byId($v->machine);
        $member = ($this->memberOf)($v->member);
        if ($machine === null || $member === null) {
            return false;
        }
        $way = $this->way($member, $machine, $v->project);
        if ($way !== 'ask') {
            return $way === 'direct';
        }
        $word = $this->watchers->decision($v->machine, $v->member, $v->kind);
        return $word === 'always' || ($v->once && $word === null);
    }

    /** @throws AppChatError not_found — not a view of this device */
    private function own(Member $m, int $device, string $id): MachineView {
        $v = $this->views[$id] ?? null;
        if ($v === null || $v->device !== $device || $v->member !== $m->id) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        return $v;
    }

    /** Takes what the machine sends until the stream ends. */
    private function read(MachineView $v): void {
        $buffer = '';
        try {
            while (($chunk = $v->stream->read()) !== null) {
                if ($v->ended !== null) {
                    return;
                }
                if ($v->kind === self::AUDIO) {
                    $sound = $v->sound . $chunk;
                    // live sound does not lag: of a late device the oldest is dropped, whole samples
                    $over = strlen($sound) - self::SOUND_MAX;
                    $v->sound = $over > 0 ? substr($sound, $over + ($over % 2)) : $sound;
                    $v->seq++;
                    $v->wake();
                    continue;
                }
                $buffer .= $chunk;
                // the place in the buffer moves; it is cut once a chunk, however many pictures the chunk has
                for ($at = 0; strlen($buffer) - $at >= 4;) {
                    /** @var array{1: int} $n */
                    $n = unpack('N', $buffer, $at);
                    if ($n[1] < 8 || $n[1] > self::FRAME_MAX) {
                        $this->end($v, 'broken');
                        return;
                    }
                    if (strlen($buffer) - $at < 4 + $n[1]) {
                        break;
                    }
                    /** @var array{1: int, 2: int} $wh */
                    $wh = unpack('n2', $buffer, $at + 4);
                    if (substr($buffer, $at + 8, 2) !== "\xff\xd8" || $wh[1] < 1 || $wh[2] < 1) {
                        $this->end($v, 'broken');
                        return;
                    }
                    if ($n[1] - 4 <= self::JPEG_MAX) {
                        $v->frame = ['w' => $wh[1], 'h' => $wh[2], 'jpeg' => substr($buffer, $at + 8, $n[1] - 4)];
                        $v->seq++;
                    }
                    $at += 4 + $n[1];
                }
                if ($at > 0) {
                    $buffer = substr($buffer, $at);
                    $v->wake();
                }
            }
        } catch (Throwable) {
            // the machine or this side ended the stream; why comes beside it
        }
        // the machine tells why just after it ends the stream
        delay(0.3);
        $this->end($v, 'machine');
    }

    private function end(MachineView $v, string $why): void {
        if ($v->ended !== null) {
            return;
        }
        $v->ended = $why === 'machine' && $v->why !== '' ? 'machine: ' . $v->why : $why;
        $v->frame = null;
        $v->stream->reset('closed');
        $this->journal(['event' => 'done', 'exit' => 0, 'ms' => (int) round((($this->clock)() - $v->started) * 1000.0)] + $v->record);
        $this->logger->info('Machine no longer watched', ['machine' => $v->machine, 'member' => $v->member, 'kind' => $v->kind, 'why' => $why]);
        $v->wake();
    }

    /** @param array{member: ?int, run: ?int, server: string, command: string, class: string, event: string, exit: ?int, ms: ?int, error: ?string} $record */
    private function journal(array $record): void {
        try {
            $this->audit->append($record);
        } catch (Throwable $e) {
            $this->logger->error('Command journal record lost', ['server' => $record['server'], 'event' => $record['event'], 'error' => $e::class]);
        }
    }
}
