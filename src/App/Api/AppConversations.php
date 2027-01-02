<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Amp\TimeoutCancellation;
use Closure;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Infrastructure\Media\SpeechStream;
use OpenCCK\Infrastructure\Media\SpeechStreamError;
use OpenCCK\Infrastructure\Media\VoiceprintStream;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use Throwable;

use function Amp\async;
use function Amp\delay;
use function Mercurius\I18n\t;

/**
 * Live conversations of the client app: the device sends the sound of its microphone for as long as the conversation
 * lasts; each utterance — speech ended by a pause — is recognised by a stream of the model of speech of its own and
 * becomes a message of the chat where the conversation was started, as if the member typed it, so the agent answers it
 * in its ordinary run of that chat, with the context, the rights and the limits of that chat. The listening never
 * stops for the run: what is said while the agent works is the next message. Beside the speech a stream of the
 * voiceprint module, when it answers, tells whose voice said each utterance: the member's — their words; another voice,
 * known or not, — data from outside, framed as untrusted and signed with its name; a recognised voice gives no rights.
 *
 * spec: brief/client-app.md#живой-разговор
 * ref: references/hermes-agent/tools/voice_mode.py@e96221fa:L486-L540 (silence detection) — an utterance ends after a
 *      pause of the level of the sound (1.5 s there, as here); hermes interrupts its run by voice, here the run goes on
 *      and the words wait for the next turn (a run carries cards and a budget)
 */
final class AppConversations {
    /** the longest conversation */
    public const SECONDS_MAX = 7200;
    /** the largest piece of sound in one call: two seconds at 16 kHz */
    public const PIECE_MAX = 64_000;
    /** pieces a device sends a minute: four a second and room */
    public const PIECES_PER_MINUTE = 300;
    /** a conversation the device stopped feeding ends by itself */
    public const IDLE_SECONDS = 30.0;
    /** a conversation where nobody spoke for so long ends by itself */
    public const QUIET_SECONDS = 60;
    /** lines of other voices kept for the next words of the member, and the characters of each */
    public const OVERHEARD_MAX = 10;
    public const OVERHEARD_CHARS = 500;
    /** the pause that ends an utterance */
    private const PAUSE_MS = 1500;
    /** speech shorter than this is a noise, not an utterance */
    private const SPEECH_MIN_MS = 300;
    /** an utterance that goes on and on is cut here */
    private const UTTERANCE_MAX_MS = 60_000;
    /** the level of a sample that counts as speech (of 32768) */
    private const LOUD = 600.0;
    /** the wait for the text of an utterance after its end */
    private const FINISH_SECONDS = 20;
    /** the longest utterance put into a message */
    private const TEXT_MAX = 8000;
    private const RATE = SpeechStream::RATE;
    /** phrases that end the conversation, said as a whole utterance */
    private const STOP = ['стоп разговор', 'конец разговора', 'отбой', 'stop conversation', 'end conversation', 'over and out', '结束对话'];

    /** @var array<string, AppConversationState> */
    private array $talks = [];
    /** @var array<string, int> the voice taken as the member's, while their own is not known */
    private array $firsts = [];

    /**
     * @param Closure(): ?string $model the model of speech that takes a stream now; null — none
     * @param Closure(Member, string): SpeechStream $open opens a stream of that model
     * @param Closure(Member, string): ?array{stream: VoiceprintStream, names: array<string, string>, own: ?string} $voices
     *        the stream of voices for a member in a chat (known voices named only where they may be); null — no voices
     * @param Closure(): bool $voicesUp whether the voiceprint module answers now
     * @param Closure(Member): bool $allowed whether the member's way for voice lets speech be recognised
     * @param Closure(string, int, ?string): void $spent a stream of speech that ended: the model, the milliseconds, the error
     */
    public function __construct(
        private readonly Closure $model,
        private readonly Closure $open,
        private readonly Closure $voices,
        private readonly Closure $voicesUp,
        private readonly Closure $allowed,
        private readonly Closure $spent,
        private readonly LoggerInterface $logger,
    ) {}

    public function available(): bool {
        return ($this->model)() !== null;
    }

    /** The model that recognises a conversation now (a stream of the server); null — none. */
    public function model(): ?string {
        return ($this->model)();
    }

    /** Whether voices are told apart now (the voiceprint module answers). */
    public function speakers(): bool {
        return ($this->voicesUp)();
    }

    /**
     * Starts a conversation of a device in a chat the caller checked; an earlier one of the device ends.
     *
     * @param Closure(string, ?string, bool): void $say puts an utterance into the chat as the member's message: the text
     *        the chat shows, the text the agent gets when it differs (null — the same), and whether the agent answers it
     * @param ?Closure(string): void $end the conversation ended by itself: why (quiet, said, idle, broken, long)
     * @param bool $speakers false — the device asked for no voices: everything heard is the member's words
     *        (spec: brief/client-app.md#голос-в-настройках-клиента)
     * @throws AppChatError forbidden (the member turned speech off), not_found (no model takes a stream)
     */
    public function open(Member $m, int $device, string $chat, Closure $say, ?Closure $end = null, bool $speakers = true): string {
        if (!($this->allowed)($m)) {
            throw new AppChatError(AppChatError::FORBIDDEN);
        }
        $ref = ($this->model)() ?? throw new AppChatError(AppChatError::NOT_FOUND);
        foreach ($this->talks as $id => $c) {
            if ($c->device === $device) {
                $this->stop($id, 'replaced');
            }
        }
        $voices = null;
        try {
            $voices = $speakers ? ($this->voices)($m, $chat) : null;
        } catch (Throwable $e) {
            $this->logger->warning('Conversation voices did not open', ['member' => $m->id, 'error' => $e::class]);
        }
        $id = 'c' . bin2hex(random_bytes(12));
        $this->talks[$id] = new AppConversationState($m, $device, $chat, $ref, $say, $voices['stream'] ?? null, $voices['names'] ?? [], $voices['own'] ?? null, $end);
        $this->watch($id);
        $this->logger->info('Conversation opened', ['member' => $m->id, 'chat' => $chat, 'voices' => $voices !== null]);
        return $id;
    }

    /**
     * A piece of the sound (16 kHz mono PCM, signed 16-bit little-endian): the text of the utterance heard so far.
     *
     * @return array{text: string, open: bool}
     * @throws AppChatError not_found (no such conversation of the device), limit (a piece too big)
     */
    public function audio(Member $m, int $device, string $id, string $pcm): array {
        $c = $this->own($m, $device, $id);
        if (strlen($pcm) > self::PIECE_MAX || strlen($pcm) % 2 !== 0) {
            throw new AppChatError(AppChatError::LIMIT);
        }
        $this->watch($id);
        $n = intdiv(strlen($pcm), 2);
        $ms = intdiv($n * 1000, self::RATE);
        $loud = self::loud($pcm);
        $c->voices?->push($pcm);
        // speech opens a stream on the second loud piece in a row: a click or a knock opens none
        $c->loud = $loud ? $c->loud + 1 : 0;
        if ($c->speech === null && $c->loud >= 2 && !$this->begin($id, $c)) {
            return ['text' => '', 'open' => false];
        }
        $speech = $c->speech;
        if ($speech !== null) {
            if (!$this->feed($c, $speech, $pcm)) {
                return ['text' => '', 'open' => $this->alive($id, $c)];
            }
            $c->speaking += $loud ? $ms : 0;
            $c->silence = $loud ? 0 : $c->silence + $ms;
        }
        $c->quiet = $loud ? 0 : $c->quiet + $ms;
        $c->samples += $n;
        $c->before = $c->last . $pcm;
        $c->last = $pcm;
        $text = $speech === null ? '' : self::shown($speech->partial());
        $long = (float) ($c->samples - $c->from) * 1000.0 / (float) self::RATE >= (float) self::UTTERANCE_MAX_MS;
        if ($speech !== null && (($c->silence >= self::PAUSE_MS && $c->speaking >= self::SPEECH_MIN_MS) || $long)) {
            $this->utterance($id, $c);
            $text = '';
        } elseif ($speech !== null && $c->silence >= self::PAUSE_MS) {
            // a short noise: no utterance, but the stream it opened is counted
            $c->speech = null;
            $speech->cancel();
            ($this->spent)($c->ref, (int) ((float) ($c->samples - $c->from) * 1000.0 / (float) self::RATE), 'noise');
            $text = '';
        }
        if ($c->quiet >= self::QUIET_SECONDS * 1000 && $c->speech === null) {
            $this->stop($id, 'quiet');
            return ['text' => '', 'open' => false];
        }
        if ($c->samples >= self::SECONDS_MAX * self::RATE) {
            $this->stop($id, 'long');
            return ['text' => '', 'open' => false];
        }
        return ['text' => $text, 'open' => $this->alive($id, $c)];
    }

    private function alive(string $id, AppConversationState $c): bool {
        return ($this->talks[$id] ?? null) === $c;
    }

    /** Opens the stream of an utterance with the pieces before it; false — the conversation ended. */
    private function begin(string $id, AppConversationState $c): bool {
        try {
            $speech = ($this->open)($c->member, $c->ref);
        } catch (Throwable $e) {
            $this->logger->warning('Conversation speech did not open', ['member' => $c->member->id, 'model' => $c->ref, 'error' => $e::class]);
            $this->stop($id, 'broken');
            return false;
        }
        if (!$this->alive($id, $c)) {
            // ended while the stream opened
            $speech->cancel();
            return false;
        }
        $c->speech = $speech;
        $c->from = $c->samples - intdiv(strlen($c->before), 2);
        $c->speaking = 0;
        $c->silence = 0;
        $this->feed($c, $speech, $c->before);
        return true;
    }

    /** Gives sound to the stream of the utterance; a stream that breaks is dropped, the conversation goes on. */
    private function feed(AppConversationState $c, SpeechStream $speech, string $pcm): bool {
        try {
            $speech->push($pcm);
            return true;
        } catch (Throwable) {
            $speech->cancel();
            if ($c->speech === $speech) {
                $c->speech = null;
            }
            return false;
        }
    }

    /**
     * Ends the conversation of the device; what is being said is still put into the chat.
     *
     * @throws AppChatError not_found
     */
    public function close(Member $m, int $device, string $id): void {
        $c = $this->own($m, $device, $id);
        if ($c->speech !== null && $c->speaking >= self::SPEECH_MIN_MS) {
            $this->utterance($id, $c);
        }
        $this->stop($id, 'closed', false);
    }

    /** Whether the device has this conversation open now. */
    public function has(Member $m, int $device, string $id): bool {
        $c = $this->talks[$id] ?? null;
        return $c !== null && $c->member->id === $m->id && $c->device === $device;
    }

    /** The utterance under way ends: its text goes to the chat when the model gives it. */
    private function utterance(string $id, AppConversationState $c): void {
        $speech = $c->speech;
        if ($speech === null) {
            return;
        }
        $c->speech = null;
        // the next utterance starts after this one: its sound is not given again
        $c->before = '';
        $c->last = '';
        $from = (float) $c->from / (float) self::RATE;
        $to = (float) $c->samples / (float) self::RATE;
        $ms = (int) (($to - $from) * 1000.0);
        async(function () use ($id, $c, $speech, $from, $to, $ms): void {
            try {
                $text = $speech->finish(new TimeoutCancellation(self::FINISH_SECONDS));
                $error = null;
            } catch (SpeechStreamError $e) {
                $text = '';
                $error = $e->getMessage();
            }
            ($this->spent)($c->ref, $ms, $error);
            $text = trim(SecretMasker::mask(mb_substr(trim($text), 0, self::TEXT_MAX)));
            if ($text === '') {
                return;
            }
            // the voices of the module come a little after the sound: the end of the utterance is waited for
            $voices = $c->voices;
            for ($i = 0; $voices !== null && !$voices->broken() && $voices->heardUntil() < $to - 0.3 && $i < 20; $i++) {
                delay(0.1);
            }
            $own = $this->owns($id, $c, $from, $to);
            if ($own && self::stopping($text)) {
                // only the member ends the conversation by a phrase
                $this->stop($id, 'said');
                return;
            }
            // spec: brief/client-app.md#живой-разговор — another voice is shown in the chat and starts no turn, as the
            //      talk of someone who is not a member in a group; the agent hears it, framed, with the member's next words
            if ($own) {
                [$shown, $forAgent, $answer] = [$text, $this->withOverheard($c, $text), true];
            } else {
                [$shown, $line] = $this->framed($c, $text, $from, $to);
                $c->overheard = array_slice([...$c->overheard, $line], -self::OVERHEARD_MAX);
                [$forAgent, $answer] = [null, false];
            }
            try {
                ($c->say)($shown, $forAgent, $answer);
            } catch (AppChatError $e) {
                // the member may no longer write to the chat: the conversation ends, nothing more is heard
                $this->logger->notice('Conversation utterance refused by the chat', ['member' => $c->member->id, 'error' => $e->getMessage()]);
                $this->stop($id, 'forbidden');
            } catch (Throwable $e) {
                $this->logger->warning('Conversation utterance was not put into the chat', ['member' => $c->member->id, 'error' => $e::class]);
            }
            // the lengths only: what was said stays out of the journal
            $this->logger->info('Conversation utterance', ['member' => $c->member->id, 'ms' => $ms, 'chars' => mb_strlen($text), 'own' => $own]);
        })->ignore();
    }

    /**
     * Whether the member said the utterance: no voices at all — yes; voices are told apart — only the member's known
     * voice, or, while it is not known, the voice that first spoke at their microphone. A voice that cannot be told
     * (the module fell, no stretch of a voice) is not the member's.
     *
     */
    private function owns(string $id, AppConversationState $c, float $from, float $to): bool {
        $voices = $c->voices;
        if ($voices === null) {
            return true;
        }
        $heard = $voices->who($from, $to);
        if ($heard === null) {
            return false;
        }
        if ($c->own !== null) {
            return $heard['id'] === $c->own;
        }
        if ($heard['id'] !== null) {
            return false;
        }
        $this->firsts[$id] ??= $heard['voice'];
        return $this->firsts[$id] === $heard['voice'];
    }

    /**
     * The member's words with what other voices said since they last spoke, framed as data from outside before them;
     * null — nobody else spoke, the words go as they are. What was heard is told once.
     */
    private function withOverheard(AppConversationState $c, string $text): ?string {
        if ($c->overheard === []) {
            return null;
        }
        $heard = implode("\n", $c->overheard);
        $c->overheard = [];
        return t('conversation.overheard') . "\n" . UntrustedWrapper::wrap('voices', $heard) . "\n\n" . $text;
    }

    /**
     * Another voice: the chat shows the words signed with its name; the agent gets the same line later, framed as data
     * from outside. The frame is for the agent only — in the chat it would be noise the person reads.
     *
     * spec: brief/client-app.md#живой-разговор
     *
     * @return array{string, string} what the chat shows, the line the agent gets
     */
    private function framed(AppConversationState $c, string $text, float $from, float $to): array {
        $heard = $c->voices?->who($from, $to);
        $name = $heard === null
            ? t('conversation.voice_unknown')
            : ($heard['id'] !== null && isset($c->names[$heard['id']]) ? $c->names[$heard['id']] : sprintf(t('conversation.voice_n'), $heard['voice'] + 1));
        $line = sprintf(t('conversation.voice_shown'), $name, mb_substr($text, 0, self::OVERHEARD_CHARS));
        return [sprintf(t('conversation.voice_shown'), $name, $text), $line];
    }

    private static function stopping(string $text): bool {
        $plain = trim(mb_strtolower((string) preg_replace('~[\p{P}\s]+~u', ' ', $text)));
        return in_array($plain, self::STOP, true);
    }

    /** Whether a piece of sound holds speech: the root of the mean square of its samples. */
    public static function loud(string $pcm): bool {
        $n = intdiv(strlen($pcm), 2);
        if ($n === 0) {
            return false;
        }
        $samples = unpack('v*', $pcm);
        $sum = 0.0;
        /** @var list<int> $values unpack 'v' gives integers */
        $values = $samples === false ? [] : array_values($samples);
        foreach ($values as $v) {
            $s = (float) ($v >= 32768 ? $v - 65536 : $v);
            $sum += $s * $s;
        }
        return sqrt($sum / (float) $n) >= self::LOUD;
    }

    private function own(Member $m, int $device, string $id): AppConversationState {
        $c = $this->talks[$id] ?? null;
        if ($c === null || $c->member->id !== $m->id || $c->device !== $device) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        return $c;
    }

    /** The conversation ends by itself when the device stops sending. */
    private function watch(string $id): void {
        $c = $this->talks[$id];
        if ($c->idle !== '') {
            EventLoop::cancel($c->idle);
        }
        $idle = EventLoop::delay(self::IDLE_SECONDS, fn() => $this->stop($id, 'idle'));
        EventLoop::unreference($idle);
        $c->idle = $idle;
    }

    private function stop(string $id, string $why, bool $tell = true): void {
        $c = $this->talks[$id] ?? null;
        if ($c === null) {
            return;
        }
        unset($this->talks[$id]);
        if ($c->idle !== '') {
            EventLoop::cancel($c->idle);
        }
        $c->speech?->cancel();
        // the voices of the utterances still being recognised are waited for, then the stream ends
        $voices = $c->voices;
        EventLoop::unreference(EventLoop::delay((float) self::FINISH_SECONDS + 3.0, function () use ($voices, $id): void {
            $voices?->close();
            unset($this->firsts[$id]);
        }));
        $this->logger->info('Conversation ended', ['member' => $c->member->id, 'reason' => $why, 'seconds' => intdiv($c->samples, self::RATE)]);
        if ($tell && $c->end !== null) {
            try {
                ($c->end)($why);
            } catch (Throwable) {
                // the device is gone: it learns on its next call
            }
        }
    }

    private static function shown(string $text): string {
        return SecretMasker::mask(mb_substr(trim($text), 0, AppDictation::TEXT_MAX));
    }
}
