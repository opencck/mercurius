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

    /**
     * @var array<string, array{member: Member, device: int, chat: string, ref: string, say: Closure(string): void,
     *   speech: ?SpeechStream, voices: ?VoiceprintStream, names: array<string, string>, own: ?string, first: ?int,
     *   samples: int, from: int, speaking: int, silence: int, quiet: int, before: string, at: float, idle: string, end: ?Closure(string): void}>
     */
    private array $talks = [];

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

    /** Whether voices are told apart now (the voiceprint module answers). */
    public function speakers(): bool {
        return ($this->voicesUp)();
    }

    /**
     * Starts a conversation of a device in a chat the caller checked; an earlier one of the device ends.
     *
     * @param Closure(string): void $say puts the text of an utterance into the chat as the member's message
     * @param ?Closure(string): void $end the conversation ended by itself: why (quiet, said, idle, broken, long)
     * @throws AppChatError forbidden (the member turned speech off), not_found (no model takes a stream)
     */
    public function open(Member $m, int $device, string $chat, Closure $say, ?Closure $end = null): string {
        if (!($this->allowed)($m)) {
            throw new AppChatError(AppChatError::FORBIDDEN);
        }
        $ref = ($this->model)() ?? throw new AppChatError(AppChatError::NOT_FOUND);
        foreach ($this->talks as $id => $c) {
            if ($c['device'] === $device) {
                $this->stop($id, 'replaced');
            }
        }
        $voices = null;
        try {
            $voices = ($this->voices)($m, $chat);
        } catch (Throwable $e) {
            $this->logger->warning('Conversation voices did not open', ['member' => $m->id, 'error' => $e::class]);
        }
        $id = 'c' . bin2hex(random_bytes(12));
        $this->talks[$id] = [
            'member' => $m, 'device' => $device, 'chat' => $chat, 'ref' => $ref, 'say' => $say,
            'speech' => null, 'voices' => $voices['stream'] ?? null, 'names' => $voices['names'] ?? [], 'own' => $voices['own'] ?? null, 'first' => null,
            'samples' => 0, 'from' => 0, 'speaking' => 0, 'silence' => 0, 'quiet' => 0, 'before' => '', 'at' => microtime(true), 'idle' => '', 'end' => $end,
        ];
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
        $c['voices']?->push($pcm);
        if ($c['speech'] === null && $loud) {
            try {
                $c['speech'] = ($this->open)($m, $c['ref']);
            } catch (Throwable $e) {
                $this->logger->warning('Conversation speech did not open', ['member' => $m->id, 'model' => $c['ref'], 'error' => $e::class]);
                $this->stop($id, 'broken');
                return ['text' => '', 'open' => false];
            }
            // the piece before the first loud one carries the start of the word
            $c['speech']->push($c['before']);
            $c['from'] = $c['samples'] - intdiv(strlen($c['before']), 2);
            $c['speaking'] = 0;
            $c['silence'] = 0;
        }
        if ($c['speech'] !== null) {
            $c['speech']->push($pcm);
            if ($loud) {
                $c['speaking'] += $ms;
                $c['silence'] = 0;
            } else {
                $c['silence'] += $ms;
            }
        }
        $c['quiet'] = $loud ? 0 : $c['quiet'] + $ms;
        $c['samples'] += $n;
        $c['before'] = $pcm;
        $text = $c['speech'] === null ? '' : self::shown($c['speech']->partial());
        $this->talks[$id] = $c;
        $long = ($c['samples'] - $c['from']) * 1000 / self::RATE >= self::UTTERANCE_MAX_MS;
        if ($c['speech'] !== null && (($c['silence'] >= self::PAUSE_MS && $c['speaking'] >= self::SPEECH_MIN_MS) || $long)) {
            $this->utterance($id);
            $text = '';
        } elseif ($c['speech'] !== null && $c['silence'] >= self::PAUSE_MS) {
            // a short noise: no utterance
            $c['speech']->cancel();
            $this->talks[$id]['speech'] = null;
            $text = '';
        }
        if ($c['quiet'] >= self::QUIET_SECONDS * 1000 && $c['speech'] === null) {
            $this->stop($id, 'quiet');
            return ['text' => '', 'open' => false];
        }
        if ($c['samples'] >= self::SECONDS_MAX * self::RATE) {
            $this->stop($id, 'long');
            return ['text' => '', 'open' => false];
        }
        return ['text' => $text, 'open' => isset($this->talks[$id])];
    }

    /**
     * Ends the conversation of the device; what is being said is still put into the chat.
     *
     * @throws AppChatError not_found
     */
    public function close(Member $m, int $device, string $id): void {
        $this->own($m, $device, $id);
        if ($this->talks[$id]['speech'] !== null && $this->talks[$id]['speaking'] >= self::SPEECH_MIN_MS) {
            $this->utterance($id);
        }
        $this->stop($id, 'closed', false);
    }

    /** Whether the device has this conversation open now. */
    public function has(Member $m, int $device, string $id): bool {
        $c = $this->talks[$id] ?? null;
        return $c !== null && $c['member']->id === $m->id && $c['device'] === $device;
    }

    /** The utterance under way ends: its text goes to the chat when the model gives it. */
    private function utterance(string $id): void {
        $c = $this->talks[$id];
        $speech = $c['speech'];
        if ($speech === null) {
            return;
        }
        $this->talks[$id]['speech'] = null;
        $from = (float) $c['from'] / (float) self::RATE;
        $to = (float) $c['samples'] / (float) self::RATE;
        $ms = (int) (($to - $from) * 1000.0);
        async(function () use ($id, $c, $speech, $from, $to, $ms): void {
            try {
                $text = $speech->finish(new TimeoutCancellation(self::FINISH_SECONDS));
                $error = null;
            } catch (SpeechStreamError $e) {
                $text = '';
                $error = $e->getMessage();
            }
            ($this->spent)($c['ref'], $ms, $error);
            $text = trim(SecretMasker::mask(mb_substr(trim($text), 0, self::TEXT_MAX)));
            if ($text === '') {
                return;
            }
            if (self::stopping($text)) {
                $this->stop($id, 'said');
                return;
            }
            $said = $this->signed($id, $c, $text, $from, $to);
            try {
                ($c['say'])($said);
            } catch (Throwable $e) {
                $this->logger->warning('Conversation utterance was not put into the chat', ['member' => $c['member']->id, 'error' => $e::class]);
            }
            // the lengths only: what was said stays out of the journal
            $this->logger->info('Conversation utterance', ['member' => $c['member']->id, 'ms' => $ms, 'chars' => mb_strlen($text), 'own' => $said === $text]);
        })->ignore();
    }

    /**
     * The text of an utterance as it goes into the chat: the member's words as they are; another voice — framed as
     * data from outside and signed with its name.
     *
     * @param array{voices: ?VoiceprintStream, names: array<string, string>, own: ?string, first: ?int, ...} $c
     */
    private function signed(string $id, array $c, string $text, float $from, float $to): string {
        $voices = $c['voices'];
        $who = $voices?->who($from, $to);
        if ($who === null) {
            return $text;
        }
        if ($who['id'] !== null && $who['id'] === $c['own']) {
            return $text;
        }
        if ($c['own'] === null) {
            // the member's own voice is not known: the voice that spoke first at their microphone is theirs
            $first = $this->talks[$id]['first'] ?? null;
            if ($first === null && isset($this->talks[$id])) {
                $this->talks[$id]['first'] = $who['voice'];
                $first = $who['voice'];
            }
            if ($first === $who['voice'] && $who['id'] === null) {
                return $text;
            }
        }
        $name = $who['id'] !== null && isset($c['names'][$who['id']]) ? $c['names'][$who['id']] : sprintf(t('conversation.voice_n'), $who['voice'] + 1);
        return sprintf(t('conversation.other_voice'), $name) . "\n" . UntrustedWrapper::wrap('voice:' . $name, $text);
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

    /** @return array{member: Member, device: int, chat: string, ref: string, say: Closure(string): void, speech: ?SpeechStream, voices: ?VoiceprintStream, names: array<string, string>, own: ?string, first: ?int, samples: int, from: int, speaking: int, silence: int, quiet: int, before: string, at: float, idle: string, end: ?Closure(string): void} */
    private function own(Member $m, int $device, string $id): array {
        $c = $this->talks[$id] ?? null;
        if ($c === null || $c['member']->id !== $m->id || $c['device'] !== $device) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        return $c;
    }

    /** The conversation ends by itself when the device stops sending. */
    private function watch(string $id): void {
        if ($this->talks[$id]['idle'] !== '') {
            EventLoop::cancel($this->talks[$id]['idle']);
        }
        $idle = EventLoop::delay(self::IDLE_SECONDS, fn() => $this->stop($id, 'idle'));
        EventLoop::unreference($idle);
        $this->talks[$id]['idle'] = $idle;
    }

    private function stop(string $id, string $why, bool $tell = true): void {
        $c = $this->talks[$id] ?? null;
        if ($c === null) {
            return;
        }
        unset($this->talks[$id]);
        if ($c['idle'] !== '') {
            EventLoop::cancel($c['idle']);
        }
        $c['speech']?->cancel();
        $c['voices']?->close();
        $this->logger->info('Conversation ended', ['member' => $c['member']->id, 'reason' => $why, 'seconds' => intdiv($c['samples'], self::RATE)]);
        if ($tell && $c['end'] !== null) {
            try {
                ($c['end'])($why);
            } catch (Throwable) {
                // the device is gone: it learns on its next call
            }
        }
    }

    private static function shown(string $text): string {
        return SecretMasker::mask(mb_substr(trim($text), 0, AppDictation::TEXT_MAX));
    }
}
