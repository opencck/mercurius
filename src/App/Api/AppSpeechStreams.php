<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Amp\TimeoutCancellation;
use Closure;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Infrastructure\Media\SpeechStream;
use OpenCCK\Infrastructure\Media\SpeechStreamError;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use Throwable;

/**
 * Dictations of the client app recognised while they are spoken, by a model of speech that takes a stream: the device
 * sends the sound of the microphone by pieces and gets back the text heard so far; the end gives the whole text for the
 * input. One stream a device; a stream is bounded in length and ends by itself when the device stops sending. Nothing
 * of it comes into a chat or to the agent; the texts are masked as the agent sees speech; the journal has lengths only.
 *
 * spec: brief/client-app.md#потоковая-диктовка
 * ref: references/hermes-agent/tools/transcription_streaming.py@e96221fa:L87-L174 (StreamingSession) — push the sound,
 *      read the partial text, finalize with a time limit, cancel; a failed stream falls back to the file there and
 *      here (the app records the dictation as before when the stream fails to open)
 */
final class AppSpeechStreams {
    /** the longest stream, as the longest dictation by file */
    public const SECONDS_MAX = 300;
    /** the largest piece of sound in one call: two seconds at 16 kHz */
    public const PIECE_MAX = 64_000;
    /** pieces a device sends a minute: four a second and room */
    public const PIECES_PER_MINUTE = 300;
    /** a stream the device stopped feeding ends by itself */
    public const IDLE_SECONDS = 20.0;
    /** the wait for the whole text after the end of the sound */
    private const FINISH_SECONDS = 20;
    private const BYTES_MAX = SpeechStream::RATE * 2 * self::SECONDS_MAX;

    /** @var array<string, array{member: int, device: int, stream: SpeechStream, ref: string, bytes: int, at: float, idle: string}> */
    private array $streams = [];

    /**
     * @param Closure(): ?string $model the model of speech that takes a stream now (openai:<model>); null — none
     * @param Closure(Member, string): SpeechStream $open opens a stream of that model
     * @param Closure(Member): bool $allowed whether the member's way for voice lets speech be recognised
     * @param Closure(string, int, ?string): void $spent a stream that ended: the model, the milliseconds of sound, the error
     */
    public function __construct(
        private readonly Closure $model,
        private readonly Closure $open,
        private readonly Closure $allowed,
        private readonly Closure $spent,
        private readonly LoggerInterface $logger,
    ) {}

    /** Whether a model of speech takes a stream now: the app offers the stream only then. */
    public function available(): bool {
        return ($this->model)() !== null;
    }

    /**
     * Opens the stream of a device; an earlier stream of the device is dropped.
     *
     * @throws AppChatError forbidden (the member turned speech off), not_found (no model takes a stream or it did not open)
     */
    public function open(Member $m, int $device, ?string $model = null): string {
        if (!($this->allowed)($m)) {
            throw new AppChatError(AppChatError::FORBIDDEN);
        }
        // spec: brief/client-app.md#выбор-модели-диктовки — the model the device chose, checked by the caller
        $ref = $model ?? ($this->model)() ?? throw new AppChatError(AppChatError::NOT_FOUND);
        foreach ($this->streams as $id => $s) {
            if ($s['device'] === $device) {
                $this->drop($id, 'replaced');
            }
        }
        try {
            $stream = ($this->open)($m, $ref);
        } catch (Throwable $e) {
            $this->logger->warning('App speech stream did not open', ['member' => $m->id, 'model' => $ref, 'error' => $e::class]);
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        $id = 's' . bin2hex(random_bytes(12));
        $this->streams[$id] = ['member' => $m->id, 'device' => $device, 'stream' => $stream, 'ref' => $ref, 'bytes' => 0, 'at' => microtime(true), 'idle' => ''];
        $this->watch($id);
        return $id;
    }

    /**
     * A piece of the sound (16 kHz mono PCM, signed 16-bit little-endian); the text heard so far.
     *
     * @throws AppChatError not_found (no such stream of the device), limit (the stream is past its length)
     */
    public function audio(Member $m, int $device, string $id, string $pcm): string {
        $s = $this->own($m, $device, $id);
        if (strlen($pcm) > self::PIECE_MAX || $s['bytes'] + strlen($pcm) > self::BYTES_MAX) {
            throw new AppChatError(AppChatError::LIMIT);
        }
        $this->streams[$id]['bytes'] += strlen($pcm);
        $this->watch($id);
        $s['stream']->push($pcm);
        return self::shown($s['stream']->partial());
    }

    /**
     * Ends the sound; the whole text, null — the model gave none.
     *
     * @throws AppChatError not_found
     */
    public function close(Member $m, int $device, string $id): ?string {
        $s = $this->own($m, $device, $id);
        $this->forget($id);
        try {
            $text = $s['stream']->finish(new TimeoutCancellation(self::FINISH_SECONDS));
            $error = null;
        } catch (SpeechStreamError $e) {
            $text = null;
            $error = $e->getMessage();
        }
        $ms = intdiv($s['bytes'] * 1000, SpeechStream::RATE * 2);
        ($this->spent)($s['ref'], $ms, $error);
        // the lengths only: what the member said stays out of the journal
        $this->logger->info('App speech stream', ['member' => $m->id, 'model' => $s['ref'], 'ms' => $ms, 'chars' => $text === null ? null : mb_strlen($text), 'error' => $error === null ? null : mb_substr($error, 0, 200)]);
        return $text === null ? null : self::shown($text);
    }

    /** Drops the stream of the device without its text. */
    public function cancel(Member $m, int $device, string $id): void {
        $this->own($m, $device, $id);
        $this->drop($id, 'cancelled');
    }

    /** @return array{member: int, device: int, stream: SpeechStream, ref: string, bytes: int, at: float, idle: string} */
    private function own(Member $m, int $device, string $id): array {
        $s = $this->streams[$id] ?? null;
        if ($s === null || $s['member'] !== $m->id || $s['device'] !== $device) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        if (microtime(true) - $s['at'] > (float) self::SECONDS_MAX + self::IDLE_SECONDS) {
            $this->drop($id, 'too long');
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        return $s;
    }

    /** The stream ends by itself when the device stops sending. */
    private function watch(string $id): void {
        if ($this->streams[$id]['idle'] !== '') {
            EventLoop::cancel($this->streams[$id]['idle']);
        }
        $idle = EventLoop::delay(self::IDLE_SECONDS, fn() => $this->drop($id, 'idle'));
        EventLoop::unreference($idle);
        $this->streams[$id]['idle'] = $idle;
    }

    private function forget(string $id): void {
        $idle = $this->streams[$id]['idle'] ?? '';
        if ($idle !== '') {
            EventLoop::cancel($idle);
        }
        unset($this->streams[$id]);
    }

    private function drop(string $id, string $why): void {
        $s = $this->streams[$id] ?? null;
        if ($s === null) {
            return;
        }
        $this->forget($id);
        $s['stream']->cancel();
        $ms = intdiv($s['bytes'] * 1000, SpeechStream::RATE * 2);
        ($this->spent)($s['ref'], $ms, $why);
        $this->logger->info('App speech stream dropped', ['member' => $s['member'], 'reason' => $why, 'ms' => $ms]);
    }

    private static function shown(string $text): string {
        return SecretMasker::mask(mb_substr(trim($text), 0, AppDictation::TEXT_MAX));
    }
}
