<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use Closure;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\SendResult;
use Mercurius\Messenger\SendErrorKind;
use Mercurius\Messenger\ParseMode;
use Mercurius\Messenger\TextSplitter;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\StopReason;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Revolt\EventLoop;

use function Amp\delay;

use function Mercurius\I18n\t;

/**
 * Shows a run in the chat with one status message: a placeholder, then the current step, then the streamed answer;
 * the final text replaces it, long text goes on in new messages. Edits are throttled as in the plain chat.
 *
 * spec: brief/agent-loop.md#сообщения-в-мессенджере — one status message edited as the run goes
 */
final class MessengerRunObserver implements RunObserver {
    public const PLACEHOLDER = '…';
    /** What the preview says when the answer of a long run comes as a new message. */
    public const ANSWER_BELOW = 'agent.channel_run_observer.answer_below';
    /** an answer of more parts than this goes as a file, the chat gets its beginning */
    private const MAX_PARTS = 8;
    /**
     * Seconds between edits of the status in a shared chat: a group takes about twenty messages a minute, edits counted,
     * and its people read the answer, not each step.
     *
     * spec: brief/agent-loop.md#пульс-и-долг-статуса
     */
    private const SHARED_INTERVAL = 4.0;
    /** the interval after refusals by rate */
    private const MAX_INTERVAL = 30.0;
    /** seconds of a call without a change of the status until it says how long it goes, and between two such edits */
    private const PULSE_AFTER = 30.0;
    private const PULSE_EVERY = 60.0;
    private const PULSE_EVERY_SHARED = 120.0;
    /** commands that go on, named under an answer */
    private const PENDING = 3;

    private ?string $messageId = null;
    /** the native stream of the run (Slack), when the channel opened one; null — the status message as before */
    private ?string $stream = null;
    private int $steps = 0;
    /** @var array{string, string}|null the step shown as running: id and title */
    private ?array $step = null;
    /** @var array<string, array{string, string, ?\Mercurius\Messenger\StepInfo}> calls that run now: id of the step, title, what it is */
    private array $calls = [];
    /** what the run did so far, counted as its calls end */
    private readonly \OpenCCK\App\Agent\Step\RunDigest $digest;
    private bool $started = false;
    /** the messenger was told the session works: it is told the end too */
    private bool $working = false;
    private string $text = '';
    /** bytes of $text already sent to a stream that shows the answer while it is written */
    private int $streamed = 0;
    /** when the stream of a chat of the client app last got a piece of the answer */
    private float $lastLive = 0.0;
    /**
     * seconds between pieces of the answer in a chat of the client app: every piece is an event the client may have
     * to catch up on, and a token each would push the earlier events out of the ring of the chat
     */
    private const LIVE_GAP = 0.25;
    private string $shown = '';
    private float $lastEdit = 0.0;
    /** until when the messenger takes no edits of the status message */
    private float $floodUntil = 0.0;
    /** seconds between edits now: it grows after a refusal by rate */
    private float $interval;
    /** @var array{string, ParseMode}|null the last status the chat has not seen: it came too soon or was refused */
    private ?array $owed = null;
    /** @var array<string, array{string, ParseMode, float}> the calls that run now: their status and when they began */
    private array $current = [];
    private bool $pulsed = false;
    private ?string $timer = null;
    private float $startedAt = 0.0;
    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @param (Closure(): float)|null $clock */
    public function __construct(
        private readonly Messenger $messenger,
        private readonly string $chatId,
        private readonly ?string $replyTo = null,
        private readonly float $editInterval = 1.5,
        ?Closure $clock = null,
        /** a run longer than this gets its answer as a new message: an edit does not notify */
        private readonly float $freshAfter = 60.0,
        /** the longest flood wait the final message sits out before going another way */
        private readonly float $maxFloodWait = 120.0,
        private readonly LoggerInterface $logger = new NullLogger(),
        /** the forum topic the conversation goes on in; every message of the run stays in it */
        private readonly ?string $threadId = null,
        /** remembers which run wrote each delivered message; null — not remembered */
        private readonly ?\OpenCCK\Domain\Repository\RunMessageRepository $messages = null,
        /** nobody waits for an answer (an unaddressed message of a free group): [SILENT] may end the run quietly */
        private bool $silenceAllowed = false,
        /** obligations to deliver the final answer, sent again after a restart; null — not kept */
        private readonly ?\OpenCCK\Domain\Repository\AnswerDeliveryRepository $deliveries = null,
        /** spec: brief/members.md#контекст-беседы-в-личном-чате — the first line of the answer outside one's own context */
        private readonly string $mark = '',
        /** the prefix of the data of the feedback buttons under an answer in a stream (`<prefix>:<run>:up`); null — none */
        private readonly ?string $feedback = null,
        /** the finished steps of a chat of the client app; null — not kept, so nothing can be asked about them */
        private readonly ?\OpenCCK\Domain\Repository\RunStepRepository $kept = null,
        /** spec: brief/channels.md#сводка-хода — when a line of what the run did goes under the answer: auto, always, off */
        private readonly string $summary = 'off',
        /** @var (Closure(int, ?int): string)|null the address of a run and of its step in the client app; null — no links */
        private readonly ?Closure $link = null,
        /** what the run did before this observer: it waited for a card, the process was started anew */
        ?\OpenCCK\App\Agent\Step\RunDigest $digest = null,
        /** the steps that run now, for who watches the run in the client app; null — not told */
        private readonly ?\OpenCCK\App\Agent\Step\RunningSteps $running = null,
        /** the clock of the people of the chat; null — the time is not said */
        private readonly ?\OpenCCK\App\Agent\Step\TurnClock $turn = null,
        /** @var (Closure(int): list<\OpenCCK\Domain\Agent\BackgroundCommand>)|null the commands of a run that go on and will give a turn */
        private readonly ?Closure $pending = null,
    ) {
        $this->clock = $clock ?? static fn(): float => microtime(true);
        $this->interval = $this->shared() && $editInterval > 0.0 ? max($editInterval, self::SHARED_INTERVAL) : $editInterval;
        $this->digest = $digest ?? new \OpenCCK\App\Agent\Step\RunDigest();
    }

    /** spec: brief/channels.md#сводка-хода */
    public function digest(): \OpenCCK\App\Agent\Step\RunDigest {
        return $this->digest;
    }

    /**
     * The chat the steps are kept under: a chat of the client app as it is, a chat of another messenger as the app
     * addresses its place.
     */
    private function stepsChat(): string {
        return \OpenCCK\App\Service\RunLinks::chatOfSteps($this->chatId, $this->threadId);
    }

    /** What the run did, for the line under its answer; '' — nothing to say, or the chat shows the steps itself. */
    private function summary(Run $run, ParseMode $mode): string {
        if ($this->live() || !$this->digest->worthTelling($this->summary)) {
            return '';
        }
        $link = $this->link;
        $line = $this->digest->line($this->shared(), $link === null || $mode !== ParseMode::Markdown ? null : static fn(?int $step): string => $link($run->id, $step), $this->turn?->span(($this->clock)()) ?? '');
        return $mode === ParseMode::Markdown ? $line : str_replace('`', '', $line);
    }

    /**
     * The commands the run leaves going: who reads the answer sees that more will come. Written by the application, the
     * model neither sees nor writes it.
     *
     * spec: brief/agent-loop.md#фоновые-команды
     */
    private function goesOn(Run $run): string {
        $going = $this->pending === null ? [] : ($this->pending)($run->id);
        $lines = array_map(fn(\OpenCCK\Domain\Agent\BackgroundCommand $c): string => $this->turn === null
            ? sprintf(t('agent.background_command.pending_plain'), $c->id)
            : sprintf(t('agent.background_command.pending'), $c->id, $this->turn->at((float) $c->startedAt->getTimestamp())), array_slice($going, 0, self::PENDING));
        if (count($going) > self::PENDING) {
            $lines[] = t('run.digest.more', ['count' => count($going) - self::PENDING]);
        }
        return implode("\n", $lines);
    }

    /** Sends the placeholder; called when the run starts or resumes. */
    public function start(?string $notice = null): void {
        $this->started = true;
        $this->startedAt = ($this->clock)();
        $this->messenger->typing($this->chatId);
        // spec: brief/channels.md#slack-ответ-статус-и-стрим — a messenger with sessions shows that the agent works, and a
        //      native stream shows the steps and the answer instead of a status message edited again and again
        //      a run that may stay silent (a free group nobody addressed) shows its work from its first step or text
        if (!$this->silenceAllowed) {
            $this->working();
        }
        // spec: brief/client-app.md#устройство-протокола — a chat of the messenger ws has no threads: the chat
        //      itself is streamed; elsewhere a stream lives in a thread (Slack), so a chat without one is shown as before
        $streamable = $this->threadId !== null || str_starts_with($this->chatId, \Mercurius\Messenger\Websocket\WebsocketMessenger::PREFIX);
        if ($this->messenger instanceof \Mercurius\Messenger\AnswerStreamMessenger && $streamable) {
            $this->stream = $this->messenger->startStream($this->chatId, $this->threadId, '');
            if ($this->stream !== null) {
                $this->messageId = null;
                if ($notice !== null && !$this->messenger->appendStream($this->chatId, $this->stream, $notice . "\n\n")) {
                    $this->stream = null;
                }
            }
            if ($this->stream !== null) {
                return;
            }
        }
        // spec: brief/agent-loop.md#сообщения-в-мессенджере — a channel that cannot edit gets no status message, only what is final
        if (!$this->capabilities()->canEdit) {
            if ($notice !== null) {
                $this->messenger->send(new OutgoingMessage($this->chatId, $notice, $this->replyTo, threadId: $this->threadId));
            }
            $this->messageId = null;
            return;
        }
        $result = $this->messenger->send(new OutgoingMessage($this->chatId, $notice ?? self::PLACEHOLDER, $this->replyTo, threadId: $this->threadId));
        $this->messageId = $result->success ? $result->messageId : null;
        $this->watch();
    }

    /**
     * The run goes on after a decision in the status message it waited in: no second one appears.
     *
     * spec: brief/agent-loop.md#приостановленный-вызов-и-исход
     *
     * @param float|null $since when the run began to be shown, by the observer before; null — not known
     */
    public function goOn(string $messageId, string $text, ?float $since): void {
        $result = $this->messenger->edit($this->chatId, $messageId, $text);
        if (!$result->success && $result->errorKind !== SendErrorKind::RateLimited) {
            $this->start();
            return;
        }
        $this->started = true;
        $this->startedAt = $since ?? ($this->clock)();
        $this->messageId = $messageId;
        $this->lastEdit = ($this->clock)();
        $this->messenger->typing($this->chatId);
        $this->working();
        $this->watch();
    }

    /** The status message of the run; null — it is shown by a stream, or there is none. */
    public function statusMessage(): ?string {
        return $this->stream === null ? $this->messageId : null;
    }

    public function startedAt(): float {
        return $this->startedAt;
    }

    /** Another observer takes the status message of the run over. */
    public function handOver(): void {
        $this->rest();
        $this->messageId = null;
        $this->idle();
    }

    /** Someone asked while the run goes: it may not end in silence any more. */
    public function expectAnswer(): void {
        $this->silenceAllowed = false;
    }

    private function watch(): void {
        $this->rest();
        if ($this->messageId === null) {
            return;
        }
        $self = \WeakReference::create($this);
        $this->timer = EventLoop::unreference(EventLoop::repeat(1.0, static function (string $id) use ($self): void {
            $observer = $self->get();
            if ($observer === null) {
                EventLoop::cancel($id);
                return;
            }
            $observer->tick();
        }));
    }

    private function rest(): void {
        if ($this->timer !== null) {
            EventLoop::cancel($this->timer);
            $this->timer = null;
        }
        $this->owed = null;
        $this->current = [];
    }

    /**
     * What the chat has not seen is shown as soon as it may be; a long call moves the status by its length.
     *
     * spec: brief/agent-loop.md#пульс-и-долг-статуса
     * ref: references/hermes-agent/gateway/run_turn_progress.py@e96221fa:L45-L62, L914-L940 (_note_flood,
     *      _deliver_flood_pending_progress) — a refused edit stays owed and goes on an idle tick; there a queue of bubbles,
     *      here one cell: the status is one line
     * ref: references/hermes-agent/gateway/run_turn.py@e96221fa:L1968-L2030 (_run_agent_notify_long_running) — «still
     *      working, N min, the tool»; there a message of its own, here the same status message
     */
    public function tick(): void {
        $now = ($this->clock)();
        if ($this->messageId === null || $this->stream !== null || $now < $this->floodUntil || $now - $this->lastEdit < $this->interval) {
            return;
        }
        if ($this->owed !== null) {
            $this->show($this->owed[0], $this->owed[1]);
            return;
        }
        $call = end($this->current);
        if ($call === false || $this->text !== '') {
            return;
        }
        $wait = $this->pulsed ? ($this->shared() ? self::PULSE_EVERY_SHARED : self::PULSE_EVERY) : self::PULSE_AFTER;
        if ($now - $this->lastEdit < $wait) {
            return;
        }
        $this->pulsed = true;
        $long = \OpenCCK\App\Agent\Step\TurnClock::long($now - $call[2]);
        if ($this->turn === null) {
            return;
        }
        $lines = explode("\n", $call[0], 2);
        $lines[0] = $long === ''
            ? sprintf(t('agent.channel_run_observer.pulse'), $lines[0], $this->turn->at($call[2]))
            : sprintf(t('agent.channel_run_observer.pulse_long'), $lines[0], $this->turn->at($call[2]), $long);
        $this->show(implode("\n", $lines), $call[1]);
    }

    /**
     * The status message keeps the commentary as it is; the run goes on in a new status message below it, so the
     * answer comes after what was said before it.
     */
    public function commentary(Run $run, string $text): void {
        $this->text = '';
        $this->streamed = 0;
        $this->shown = '';
        if (trim($text) === '' || Silence::opens($text) || !$this->started) {
            return;
        }
        $this->working();
        $stream = $this->stream;
        if ($stream !== null && $this->messenger instanceof \Mercurius\Messenger\AnswerStreamMessenger) {
            $this->closeStep();
            if ($this->live() ? $this->thought($run, trim($text)) : $this->messenger->appendStream($this->chatId, $stream, trim($text) . "\n\n")) {
                return;
            }
            $this->sendPart($run, trim($text), ParseMode::Markdown);
            return;
        }
        $messageId = $this->messageId;
        $parts = (new TextSplitter($this->capabilities()->maxMessageLength))->split(trim($text));
        $first = array_shift($parts) ?? trim($text);
        // a commentary sitting out a flood counts as kept: it is not sent a second time
        $kept = $messageId !== null && $this->delivered(fn(): SendResult => $this->messenger->edit($this->chatId, $messageId, $first, ParseMode::Markdown)) !== false;
        if ($kept) {
            $this->remember($run, $messageId);
        } else {
            array_unshift($parts, $first);
        }
        foreach ($parts as $part) {
            $this->sendPart($run, $part, ParseMode::Markdown);
        }
        $this->owed = null;
        $result = $this->capabilities()->canEdit ? $this->messenger->send(new OutgoingMessage($this->chatId, self::PLACEHOLDER, threadId: $this->threadId)) : null;
        $this->messageId = $result !== null && $result->success ? $result->messageId : null;
        $this->lastEdit = 0.0;
    }

    /**
     * What the agent said before it acts, in a chat of the client app: a step among its actions, kept as they are. The
     * step takes the place of the text written so far, which the chat has shown while it was written.
     *
     * spec: brief/client-app.md#мысли-агента
     */
    private function thought(Run $run, string $text): bool {
        $info = \Mercurius\Messenger\StepInfo::thought(\OpenCCK\App\Agent\Tool\Guard\SecretMasker::mask($text));
        $call = 'thought:' . bin2hex(random_bytes(8));
        if ($this->kept !== null) {
            try {
                $this->kept->add($run->id, $call, $this->stepsChat(), $this->stream ?? '', false, $info->toArray(), null, null);
            } catch (\Throwable $e) {
                $this->logger->warning('A thought was not kept', ['run' => $run->id, 'error' => $e::class]);
            }
        }
        $title = trim(preg_replace('/\s+/u', ' ', mb_substr($info->text, 0, 100)) ?? '');
        return $this->tellStep(\OpenCCK\App\Agent\Step\StepKey::of($run->id, $call), $title, \Mercurius\Messenger\StepState::Done, $info->ofRun($run->id));
    }

    public function toolStarted(Run $run, string $name, string $argsPreview, string $callId = '', ?\Mercurius\Messenger\StepInfo $info = null): void {
        // Text the model wrote before calling a tool is a thought, not the answer: the next call streams anew. In a chat
        // of the client app the thought is already on the screen: what it has not shown yet goes with a break after it.
        $head = ltrim($this->text);
        if ($head !== '' && !str_starts_with($head, '[SILENT]')) {
            $this->flushLive("\n\n");
        }
        $this->text = '';
        $this->streamed = 0;
        // ref: references/hermes-agent/gateway/display_config.py@e96221fa:L36-L37 (live_status "verb") — paths and arguments
        //      stay out of a shared chat; a group is told only which tool runs
        $this->working();
        $info = $info?->startedAt((int) ($this->clock)());
        if ($callId !== '' && $info !== null) {
            $this->running?->began($run->id, $callId, $info, $this->stepsChat(), $this->digest->steps());
        }
        $what = $this->shared() ? sprintf(t('agent.channel_run_observer.running_tool'), $name) : sprintf(t('agent.channel_run_observer.vypolnyayu'), $name, $argsPreview);
        if ($this->stream !== null) {
            if ($callId === '') {
                $this->openStep('c', $what);
                return;
            }
            $this->closeStep();
            $info = $info === null || !$this->shared() ? $info : $info->forEveryone();
            $info = $info?->ofRun($run->id);
            $id = \OpenCCK\App\Agent\Step\StepKey::of($run->id, $callId);
            if ($this->tellStep($id, $what, \Mercurius\Messenger\StepState::Running, $info)) {
                $this->calls[$callId] = [$id, $what, $info];
            }
            return;
        }
        if ($this->link !== null) {
            $this->began($callId, $this->statusWithLink($name, $argsPreview, ($this->link)($run->id, null)), ParseMode::Markdown);
            return;
        }
        // how far the run is, from its second step on
        $this->began($callId, $this->digest->steps() === 0 ? $what : $what . "\n" . $this->digest->progress(1), ParseMode::Plain);
    }

    private function began(string $callId, string $status, ParseMode $mode): void {
        $this->current[$callId] = [$status, $mode, ($this->clock)()];
        $this->pulsed = false;
        $this->show($status, $mode, force: true);
    }

    /**
     * The status of a run that goes on, with the way to its steps from the first one on. The name and the arguments are
     * what the model wrote: they stand as code, where no messenger reads markup or a link, and give way to the line with
     * the link when the message is too short for both.
     *
     * spec: brief/channels.md#сводка-хода
     */
    private function statusWithLink(string $name, string $argsPreview, string $address): string {
        $code = static function (string $text, int $max): string {
            $line = trim(preg_replace('/[\s\p{Cc}]+/u', ' ', str_replace('`', "'", $text)) ?? '');
            $line = mb_strlen($line) > $max ? rtrim(mb_substr($line, 0, max(0, $max - 1))) . '…' : $line;
            return $line === '' ? '' : '`' . $line . '`';
        };
        $name = $code($name, 64);
        $progress = "\n" . $this->digest->progress(1, $address);
        $bare = sprintf(t('agent.channel_run_observer.running_tool'), $name);
        if ($this->shared()) {
            return $bare . $progress;
        }
        $told = t('agent.channel_run_observer.vypolnyayu');
        $room = $this->capabilities()->maxMessageLength - mb_strlen(sprintf($told, $name, '``') . $progress);
        $args = $room < 2 ? '' : $code($argsPreview, $room);
        return ($args === '' ? $bare : sprintf($told, $name, $args)) . $progress;
    }

    /**
     * The step of a call ends with the outcome of the call; in a chat of the client app it is kept for the history, and
     * what is behind its line is asked by its number (spec: brief/client-app.md#подробности-шага).
     */
    public function toolFinished(Run $run, string $callId, \OpenCCK\App\Agent\Step\StepOutcome $outcome): void {
        $call = $this->calls[$callId] ?? null;
        unset($this->calls[$callId], $this->current[$callId]);
        $parts = $this->running?->partsOf($run->id, $callId) ?? [];
        $info = $outcome->info->withParts($parts);
        $number = null;
        // kept in any chat: the app reads the steps of a run of another messenger by the number of the run
        if ($this->kept !== null && $callId !== '') {
            try {
                $number = $this->kept->add($run->id, $callId, $this->stepsChat(), $this->stream ?? '', $outcome->failed, $info->toArray(), $outcome->detail?->scope, $outcome->detail?->toArray());
                $info = $number !== null && $outcome->detail !== null ? $info->withDetail($number) : $info;
                // spec: brief/client-app.md#ход-субагента — a part moved on while the step was being kept
                $now = $this->running?->partsOf($run->id, $callId) ?? [];
                if ($now !== $parts) {
                    $this->kept->setParts($run->id, $callId, $now);
                    $info = $info->withParts($now);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('A step was not kept', ['run' => $run->id, 'error' => $e::class]);
            }
        }
        // only once it is kept: who watches the run sees the step running or finished, never neither
        $this->running?->ended($run->id, $callId);
        $this->digest->add($outcome->failed, $info, $outcome->detail, $outcome->detail === null ? null : $number);
        if ($call === null || $this->stream === null) {
            return;
        }
        $state = $outcome->failed ? \Mercurius\Messenger\StepState::Failed : \Mercurius\Messenger\StepState::Done;
        $this->tellStep($call[0], $call[1], $state, ($this->shared() ? $info->forEveryone() : $info)->ofRun($run->id));
    }

    private function tellStep(string $id, string $title, \Mercurius\Messenger\StepState $state, ?\Mercurius\Messenger\StepInfo $info): bool {
        if ($this->stream === null || !$this->messenger instanceof \Mercurius\Messenger\AnswerStreamMessenger) {
            return false;
        }
        return $info !== null && $this->messenger instanceof \Mercurius\Messenger\StepDetailMessenger
            ? $this->messenger->streamStepInfo($this->chatId, $this->stream, $id, $title, $state, $info)
            : $this->messenger->streamStep($this->chatId, $this->stream, $id, $title, $state);
    }

    /** Calls the run left without an end (it was stopped, it broke) are not shown as running for ever. */
    private function closeCalls(): void {
        foreach ($this->calls as [$id, $title, $info]) {
            $this->tellStep($id, $title, \Mercurius\Messenger\StepState::Failed, $info);
        }
        $this->calls = [];
    }

    /**
     * Sends what the stream of a chat of the client app has not shown yet, with $tail after it (a break after a thought).
     */
    private function flushLive(string $tail): void {
        if ($this->stream === null || !$this->live() || !$this->messenger instanceof \Mercurius\Messenger\AnswerStreamMessenger) {
            return;
        }
        $rest = substr($this->text, $this->streamed);
        if ($rest === '' && ($tail === '' || $this->streamed === 0)) {
            return;
        }
        if ($this->messenger->appendStream($this->chatId, $this->stream, $rest . $tail)) {
            $this->streamed = strlen($this->text);
            $this->lastLive = ($this->clock)();
        }
    }

    /** A chat of the messenger ws: its stream shows the answer as it is written. */
    private function live(): bool {
        return str_starts_with($this->chatId, \Mercurius\Messenger\Websocket\WebsocketMessenger::PREFIX);
    }

    /** What a chat has shown stays until the next text takes its place; in a live stream a break parts the two. */
    public function retracted(Run $run): void {
        if ($this->streamed > 0) {
            $this->flushLive("\n\n");
        }
        $this->text = '';
        $this->streamed = 0;
    }

    public function textDelta(Run $run, string $text): void {
        $this->text .= $text;
        $head = ltrim($this->text);
        // A silent answer is not shown while it streams either: "[SILENT]" or the start of it.
        $silent = str_starts_with($head, '[SILENT]') || ($head !== '' && strncmp('[SILENT]', $head, strlen($head)) === 0);
        if (str_starts_with($this->step[0] ?? '', 'b')) {
            $this->closeStep();
        }
        if ($this->stream !== null) {
            // spec: brief/client-app.md#рендер-ответа-и-быстродействие — a chat of the client app shows the answer while it is
            //      written; the final text of the stop replaces the draft. Elsewhere (Slack) the stream gets the answer
            //      whole at the end: a draft streamed in pieces may differ from what is final there.
            if (!$silent && ($this->clock)() - $this->lastLive >= self::LIVE_GAP) {
                $this->flushLive('');
            }
            return;
        }
        if (!$silent && trim($this->text) !== '') {
            $this->working();
        }
        if (!$silent && trim($this->text) !== '' && $this->text !== $this->shown) {
            $this->show($this->text . ' ' . self::PLACEHOLDER, ParseMode::Markdown);
        }
    }

    /**
     * The status message of a waiting run goes: the outcome is on the card, and the run goes on below it. One that cannot
     * be taken away says the decision came, so «waiting for the owner» does not stay forever.
     *
     * spec: brief/agent-loop.md#приостановленный-вызов-и-исход
     */
    public function settled(string $text): void {
        try {
            $stream = $this->stream;
            if ($stream !== null) {
                $this->closeStep();
                // the run goes on in a stream of its own: this one ends, or the chat shows work that never stops
                if ($this->messenger instanceof \Mercurius\Messenger\AnswerStreamMessenger) {
                    $this->messenger->stopStream($this->chatId, $stream);
                }
                $this->stream = null;
            } elseif ($this->messageId !== null && !$this->messenger->delete($this->chatId, $this->messageId)) {
                $this->messenger->edit($this->chatId, $this->messageId, $text);
            }
            $this->messageId = null;
        } finally {
            $this->rest();
            // the run goes on with another observer, which tells its own beginning
            $this->idle();
        }
    }

    /** spec: brief/agent-loop.md#сжатие-контекста — a step of its own; what is already written stays */
    public function busy(Run $run, string $text): void {
        $this->working();
        if ($this->stream !== null) {
            $this->openStep('b', $text);
        } elseif ($this->text === '') {
            $this->show($text, ParseMode::Plain, force: true);
        }
    }

    public function waiting(Run $run, string $text): void {
        $this->text = '';
        $this->streamed = 0;
        $this->current = [];
        $this->working();
        // spec: brief/client-app.md#ход-ждёт-решения — the chat says a person has to decide, not that the agent works
        $this->status(\Mercurius\Messenger\SessionStatus::Waiting);
        if ($this->stream !== null) {
            $this->openStep('w', $text);
            return;
        }
        $this->show($text, ParseMode::Plain, force: true);
    }

    public function finished(Run $run, string $finalText, ?StopReason $reason): void {
        try {
            $this->rest();
            $this->running?->over($run->id);
            $this->closeCalls();
            $this->finish($run, $finalText, $reason);
        } finally {
            $this->idle();
        }
    }

    private function finish(Run $run, string $finalText, ?StopReason $reason): void {
        // spec: brief/channels.md#на-что-агент-отвечает-и-когда-молчит — in a free group the agent may stay silent
        // ref: references/hermes-agent/gateway/response_filters.py@e96221fa:L241-L256 (silence_allowed) — only a turn nobody
        //      waits for may vanish; someone who asked gets a visible answer
        if ($reason === StopReason::Answered && Silence::opens($finalText) && !$this->silenceAllowed) {
            $rest = trim(substr(ltrim($finalText), strlen('[SILENT]')));
            $finalText = $rest === '' ? t('agent.channel_run_observer.nothing_to_add') : $rest;
        }
        if ($reason === StopReason::Answered && Silence::opens($finalText)) {
            $stream = $this->stream;
            if ($stream !== null && $this->messenger instanceof \Mercurius\Messenger\AnswerStreamMessenger) {
                $this->closeStep();
                $this->messenger->stopStream($this->chatId, $stream);
                $this->stream = null;
            }
            if ($this->messageId !== null) {
                $this->messenger->delete($this->chatId, $this->messageId);
            }
            $this->logger->info('Run stayed silent', ['run' => $run->id, 'chat' => $this->chatId]);
            return;
        }
        if (!$this->started) {
            $this->start();
        }
        if ($this->mark !== '') {
            $finalText = $this->mark . "\n\n" . $finalText;
        }
        $mode = $reason === StopReason::Answered ? ParseMode::Markdown : ParseMode::Plain;
        $summary = implode("\n", array_filter([$this->summary($run, $mode), $reason === StopReason::Answered ? $this->goesOn($run) : ''], static fn(string $line): bool => $line !== ''));
        if ($this->stream !== null && $this->streamed($run, $summary === '' ? $finalText : $finalText . "\n\n" . $summary, $mode, $reason)) {
            return;
        }
        $splitter = new TextSplitter($this->capabilities()->maxMessageLength);
        $parts = $splitter->split($finalText);
        // spec: brief/channels.md#мессенджер-необязательные-возможности-и-разрезанные-тексты — more than 8 parts go as a file: a flood
        //       of messages is hard to read and hits the messenger's limits; the references have no such rule
        if (count($parts) > self::MAX_PARTS) {
            $file = $this->messenger->sendFile($this->chatId, sprintf('answer-%d.md', $run->id), $finalText, null, $this->threadId);
            if ($file->success) {
                $finalText = $parts[0] . "\n\n" . t('agent.channel_run_observer.answer_in_file');
                $parts = $splitter->split($finalText);
            } else {
                $this->logger->notice('The long answer did not go as a file; it goes in parts', ['run' => $run->id, 'kind' => $file->errorKind?->value]);
            }
        }
        if ($summary !== '') {
            // under the last part when it fits there, else a message of its own: the answer is never cut for it
            $last = array_pop($parts) ?? '';
            $together = $last . "\n\n" . $summary;
            $parts = [...$parts, ...($last === '' ? [$summary] : (count($splitter->split($together)) === 1 ? [$together] : [$last, $summary]))];
            $finalText .= "\n\n" . $summary;
        }
        $first = array_shift($parts) ?? $finalText;
        // spec: brief/agent-loop.md#доставка-итогового-ответа — the answer is an obligation before it is sent
        $obligation = $this->obligation($run, $finalText, $mode);
        $messageId = $this->messageId;
        // ref: references/hermes-agent/gateway/stream_consumer_transport.py@e96221fa:L247-L255 (_should_send_fresh_final)
        //      — the answer of a long run goes as a new message, so the owner is notified
        $fresh = $messageId !== null && ($this->clock)() - $this->startedAt >= $this->freshAfter;
        if ($messageId !== null && !$fresh) {
            $then = function (bool $ok) use ($run, $messageId, $parts, $mode, $obligation): void {
                $ok ? $this->firstDelivered($run, $messageId, null, $parts, $mode, $obligation) : $this->notDelivered($run, $obligation);
            };
            $edited = $this->delivered(fn(): SendResult => $this->messenger->edit($this->chatId, $messageId, $first, $mode), $then);
            if ($edited === null) {
                return;
            }
            if ($edited) {
                $this->firstDelivered($run, $messageId, null, $parts, $mode, $obligation);
                return;
            }
        }
        // The preview points below only once something is below.
        $preview = $fresh ? $messageId : null;
        $then = function (bool $ok) use ($run, $preview, $parts, $mode, $obligation): void {
            $ok ? $this->firstDelivered($run, null, $preview, $parts, $mode, $obligation) : $this->notDelivered($run, $obligation);
        };
        $sent = $this->sendPart($run, $first, $mode, $this->replyTo, $then);
        if ($sent !== null) {
            $then($sent);
        }
    }

    /**
     * The first part of the answer is in the chat: the rest follows it in order.
     *
     * @param list<string> $parts the parts after the first
     */
    private function firstDelivered(Run $run, ?string $edited, ?string $preview, array $parts, ParseMode $mode, ?int $obligation): void {
        if ($edited !== null) {
            $this->remember($run, $edited);
        }
        $this->logger->info('Run answer delivered', ['run' => $run->id, 'chat' => $this->chatId, 'how' => $edited !== null ? 'edit' : 'send'] + ($edited !== null ? ['message' => $edited] : []));
        if ($preview !== null) {
            $this->messenger->edit($this->chatId, $preview, \Mercurius\I18n\t(self::ANSWER_BELOW), ParseMode::Plain);
        }
        $this->note($obligation, fn(int $id) => $this->deliveries?->progress($id, 1));
        $this->sendRest($run, $parts, $mode, $obligation, 1);
    }

    /**
     * Parts go in order: after a lost part the rest waits for the redelivery, which goes on from it. A part that sits
     * out a long flood carries the rest with it, and the obligation is closed only after the last one is really sent.
     *
     * @param list<string> $left
     */
    private function sendRest(Run $run, array $left, ParseMode $mode, ?int $obligation, int $sent): void {
        while ($left !== []) {
            $part = array_shift($left);
            $rest = $left;
            $done = $sent + 1;
            $later = function (bool $ok) use ($run, $rest, $mode, $obligation, $done): void {
                if (!$ok) {
                    $this->notDelivered($run, $obligation);
                    return;
                }
                $this->note($obligation, fn(int $id) => $this->deliveries?->progress($id, $done));
                $this->sendRest($run, $rest, $mode, $obligation, $done);
            };
            $result = $this->sendPart($run, $part, $mode, null, $later);
            if ($result === null) {
                return;
            }
            if (!$result) {
                $this->notDelivered($run, $obligation);
                return;
            }
            $this->note($obligation, fn(int $id) => $this->deliveries?->progress($id, $done));
            $sent = $done;
        }
        $this->note($obligation, fn(int $id) => $this->deliveries?->delivered($id));
    }

    private function notDelivered(Run $run, ?int $obligation): void {
        $this->logger->warning('Run answer was not delivered', ['run' => $run->id, 'chat' => $this->chatId]);
        $this->note($obligation, fn(int $id) => $this->deliveries?->failed($id, 'not delivered'));
    }

    /** The obligation of this answer; null when none is kept or it could not be written. */
    private function obligation(Run $run, string $text, ParseMode $mode): ?int {
        if ($this->deliveries === null) {
            return null;
        }
        try {
            $id = $this->deliveries->open($run->id, $this->messenger->name(), $this->chatId, $this->threadId, $this->replyTo, $text, $mode->value);
            $this->deliveries->attempting($id);
            return $id;
        } catch (\Throwable $e) {
            $this->logger->warning('Delivery obligation was not recorded', ['run' => $run->id, 'error' => $e::class]);
            return null;
        }
    }

    /** @param \Closure(int): mixed $write a ledger write: best effort, never blocks the answer */
    private function note(?int $obligation, \Closure $write): void {
        if ($obligation === null) {
            return;
        }
        try {
            $write($obligation);
        } catch (\Throwable $e) {
            $this->logger->warning('Delivery obligation was not updated', ['error' => $e::class]);
        }
    }

    /**
     * The answer as the last piece of the stream, with the feedback buttons; false — the stream could not take it (too
     * long, refused): it goes as messages, as without a stream.
     */
    private function streamed(Run $run, string $finalText, ParseMode $mode, ?StopReason $reason): bool {
        $this->closeStep();
        $stream = $this->stream;
        $this->stream = null;
        if ($stream === null || !$this->messenger instanceof \Mercurius\Messenger\AnswerStreamMessenger) {
            return false;
        }
        $feedback = $reason === StopReason::Answered && $this->feedback !== null ? $this->feedback . ':' . $run->id : null;
        if (!$this->messenger->stopStream($this->chatId, $stream, $finalText, $feedback)) {
            $this->logger->info('The answer did not fit the stream; it goes as messages', ['run' => $run->id]);
            return false;
        }
        $obligation = $this->obligation($run, $finalText, $mode);
        $this->note($obligation, fn(int $id) => $this->deliveries?->delivered($id));
        $this->logger->info('Run answer delivered', ['run' => $run->id, 'chat' => $this->chatId, 'how' => 'stream']);
        return true;
    }

    /** A new step of the run in the stream; the one before it is done. */
    private function openStep(string $kind, string $title): void {
        $this->closeStep();
        if ($this->stream === null || !$this->messenger instanceof \Mercurius\Messenger\AnswerStreamMessenger) {
            return;
        }
        $id = $kind . ++$this->steps;
        if ($this->messenger->streamStep($this->chatId, $this->stream, $id, $title, \Mercurius\Messenger\StepState::Running)) {
            $this->step = [$id, $title];
        }
    }

    private function closeStep(): void {
        $step = $this->step;
        $this->step = null;
        if ($step !== null && $this->stream !== null && $this->messenger instanceof \Mercurius\Messenger\AnswerStreamMessenger) {
            $this->messenger->streamStep($this->chatId, $this->stream, $step[0], $step[1], \Mercurius\Messenger\StepState::Done);
        }
    }

    /** The messenger shows that the session works, once a run. */
    private function working(): void {
        if (!$this->working) {
            $this->working = true;
            $this->status(\Mercurius\Messenger\SessionStatus::Working);
        }
    }

    /** Each beginning of the work has one end. */
    private function idle(): void {
        if ($this->working) {
            $this->working = false;
            $this->status(\Mercurius\Messenger\SessionStatus::Idle);
        }
    }

    /** The state of the session where the messenger shows it; best effort. */
    private function status(\Mercurius\Messenger\SessionStatus $status): void {
        if ($this->messenger instanceof \Mercurius\Messenger\SessionStatusMessenger) {
            $this->messenger->setStatus($this->chatId, $this->threadId, $status);
        }
    }

    /** What the channel of this chat can do: a chat of the WebSocket API has its own limits. */
    private function capabilities(): \Mercurius\Messenger\Capabilities {
        return \OpenCCK\App\Service\MessengerLimits::of($this->messenger, $this->chatId);
    }

    /** A group or a channel: the channel of the chat tells it. spec: brief/channels.md#место-и-вид-чата */
    private function shared(): bool {
        return \OpenCCK\App\Service\PlaceKind::shared($this->chatId);
    }

    /**
     * Sends one message of the run and remembers that the run wrote it.
     *
     * @param (Closure(bool): void)|null $later gets the result when the message goes after a long flood
     * @return bool|null null — goes after a long flood
     */
    private function sendPart(Run $run, string $text, ParseMode $mode, ?string $replyTo = null, ?Closure $later = null): ?bool {
        /** @var \ArrayObject<int, string> $id the id of the sent message, once there is one */
        $id = new \ArrayObject();
        $sent = $this->delivered(function () use ($text, $mode, $replyTo, $id): SendResult {
            $result = $this->messenger->send(new OutgoingMessage($this->chatId, $text, $replyTo, $mode, threadId: $this->threadId));
            if ($result->messageId !== null) {
                $id[0] = $result->messageId;
            }
            return $result;
        }, function (bool $ok) use ($run, $id, $later): void {
            if ($ok && isset($id[0])) {
                $this->remember($run, $id[0]);
            }
            if ($later !== null) {
                $later($ok);
            }
        });
        if ($sent === true && isset($id[0])) {
            $this->remember($run, $id[0]);
        }
        return $sent;
    }

    private function remember(Run $run, ?string $messageId): void {
        if ($messageId === null || $this->messages === null) {
            return;
        }
        try {
            $this->messages->record($run->id, $this->messenger->name(), $this->chatId, $messageId);
        } catch (\Throwable $e) {
            $this->logger->warning('Run message was not remembered', ['run' => $run->id, 'error' => $e::class]);
        }
    }

    /**
     * The final message must not be lost: a short flood is waited out once, then the caller tries another way.
     *
     * ref: references/hermes-agent/gateway/stream_consumer_fallback.py@e96221fa:L206 (_send_fallback_final) — the unseen
     *      answer goes as a new message; a flood up to a few seconds is waited out (L475-L487)
     *
     * @param Closure(): SendResult $attempt
     * @param (Closure(bool): void)|null $later gets the result of the attempt made after a long flood
     * @return bool|null null — the attempt is made after a long flood
     */
    private function delivered(Closure $attempt, ?Closure $later = null): ?bool {
        $result = $attempt();
        if ($result->success) {
            return true;
        }
        if ($result->errorKind === SendErrorKind::RateLimited && $result->retryAfter !== null) {
            if ($result->retryAfter <= $this->maxFloodWait) {
                delay((float) $result->retryAfter);
                return $attempt()->success;
            }
            // A long flood: the answer still goes, once the chat may be written to again.
            // Unreferenced: a pending answer does not keep a stopping process alive.
            $this->logger->notice('Run answer waits out a flood', ['chat' => $this->chatId, 'seconds' => $result->retryAfter]);
            $logger = $this->logger;
            $chatId = $this->chatId;
            // The obligation stays open meanwhile: a restart before the timer redelivers the answer.
            EventLoop::unreference(EventLoop::delay((float) $result->retryAfter + 1.0, static function () use ($attempt, $logger, $chatId, $later): void {
                $ok = $attempt()->success;
                if (!$ok) {
                    $logger->warning('Run answer was not delivered after a flood', ['chat' => $chatId]);
                }
                if ($later !== null) {
                    $later($ok);
                }
            }));
            return null;
        }
        return false;
    }

    private function show(string $text, ParseMode $mode, bool $force = false): void {
        $messageId = $this->messageId;
        if ($messageId === null) {
            return;
        }
        $now = ($this->clock)();
        // the messenger said how long it takes no edits: asking it before every step only makes the flood longer
        // a step in a private chat is shown at once; in a shared one it waits its turn with the rest
        if ($now < $this->floodUntil || ((!$force || $this->shared()) && $now - $this->lastEdit < $this->interval)) {
            $this->owed = [$text, $mode];
            return;
        }
        $this->owed = null;
        // While streaming the text is cut, not split: continuations would multiply with every edit.
        $limit = $this->capabilities()->maxMessageLength;
        $result = $this->messenger->edit($this->chatId, $messageId, mb_strlen($text) > $limit ? mb_substr($text, 0, $limit - 2) . ' ' . self::PLACEHOLDER : $text, $mode);
        if (!$result->success) {
            $this->logger->notice('Run status was not shown', ['chat' => $this->chatId, 'message' => $messageId, 'kind' => $result->errorKind?->value]);
            if ($result->errorKind === SendErrorKind::RateLimited && $result->retryAfter !== null) {
                // ref: references/hermes-agent/gateway/stream_consumer_transport.py@e96221fa:L20-L23, L668-L684 — the interval
                //      grows to the term of the messenger, 30 s at most; edits are not turned off after three refusals here
                $this->floodUntil = $now + (float) $result->retryAfter;
                $this->interval = min(max($this->interval * 2.0, (float) $result->retryAfter), self::MAX_INTERVAL);
                $this->owed = [$text, $mode];
            }
        }
        $this->shown = $this->text;
        $this->lastEdit = $now;
    }
}
