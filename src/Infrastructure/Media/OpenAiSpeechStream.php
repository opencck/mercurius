<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Media;

use Amp\Cancellation;
use Amp\DeferredFuture;
use Throwable;

use function Amp\async;

/**
 * Speech recognised while it is spoken by the Realtime API of OpenAI: a session of the kind `transcription`, the sound
 * at 24 kHz appended by pieces, the deltas of the text read as they come, a commit at the end and the completed text.
 * The turns are not cut by the model (turn_detection null): the person ends the dictation by letting the space bar go.
 *
 * spec: brief/client-app.md#потоковая-диктовка
 * ref: references/hermes-agent/tools/transcription_streaming.py@e96221fa:L260-L317 (OpenAIRealtimeSession) — the url
 *      with intent=transcription, session.update, 16 kHz resampled to 24 kHz, append, commit, the delta and completed
 *      events, «buffer too small» as nothing said; the worker thread of hermes is a fiber here
 */
final class OpenAiSpeechStream implements SpeechStream {
    /** the model hermes found to give deltas before the turn is committed */
    public const DEFAULT_MODEL = 'gpt-live-transcribe';
    private const RATE_OUT = 24000;
    /** the longest text kept, in bytes: five minutes of speech is far less */
    private const TEXT_MAX = 64_000;

    private string $text = '';
    private bool $sent = false;
    private bool $ended = false;
    /** @var DeferredFuture<string> */
    private DeferredFuture $done;
    private PcmResampler $resample;

    public function __construct(private readonly SpeechSocket $socket, string $model, ?string $language = null) {
        $this->done = new DeferredFuture();
        $this->resample = new PcmResampler(self::RATE, self::RATE_OUT);
        $transcription = ['model' => $model];
        if ($language !== null && $language !== '') {
            // gpt-live-transcribe takes a list of languages and refuses the single field
            $transcription[$model === self::DEFAULT_MODEL ? 'languages' : 'language'] = $model === self::DEFAULT_MODEL ? [$language] : $language;
        }
        $socket->send(self::json(['type' => 'session.update', 'session' => ['type' => 'transcription', 'audio' => ['input' => [
            'format' => ['type' => 'audio/pcm', 'rate' => self::RATE_OUT],
            'transcription' => $transcription,
            'turn_detection' => null,
        ]]]]));
        async($this->read(...))->ignore();
    }

    /** The url of the Realtime API for a base of the API of OpenAI (https://api.openai.com/v1). */
    public static function url(string $base): string {
        return (string) preg_replace('~^http~', 'ws', rtrim($base, '/')) . '/realtime?intent=transcription';
    }

    public function push(string $pcm): void {
        if ($this->ended || $this->done->isComplete()) {
            return;
        }
        $out = ($this->resample)($pcm);
        if ($out !== '') {
            $this->sent = true;
            $this->socket->send(self::json(['type' => 'input_audio_buffer.append', 'audio' => base64_encode($out)]));
        }
    }

    public function partial(): string {
        return trim($this->text);
    }

    public function finish(Cancellation $cancellation): string {
        if (!$this->ended) {
            $this->ended = true;
            if (!$this->sent) {
                $this->socket->close();
                return '';
            }
            if (!$this->done->isComplete()) {
                $this->socket->send(self::json(['type' => 'input_audio_buffer.commit']));
            }
        }
        try {
            return $this->done->getFuture()->await($cancellation);
        } catch (\Amp\CancelledException) {
            throw new SpeechStreamError('the model gave no text in time');
        } finally {
            $this->socket->close();
        }
    }

    public function cancel(): void {
        $this->ended = true;
        $this->socket->close();
        $this->end(new SpeechStreamError('cancelled'));
    }

    private function read(): void {
        try {
            while (($raw = $this->socket->receive()) !== null) {
                /** @var mixed $event */
                $event = json_decode($raw, true);
                if (!is_array($event) || $this->event($event)) {
                    continue;
                }
                return;
            }
            $this->end(new SpeechStreamError('the model closed the link'));
        } catch (Throwable $e) {
            $this->end(new SpeechStreamError('the link to the model broke: ' . $e::class));
        }
    }

    /**
     * @param array<array-key, mixed> $event
     * @return bool whether to read on
     */
    private function event(array $event): bool {
        $kind = self::text($event, 'type') ?? '';
        if (str_ends_with($kind, 'input_audio_transcription.delta')) {
            $delta = self::text($event, 'delta');
            if ($delta !== null && strlen($this->text) < self::TEXT_MAX) {
                $this->text .= $delta;
            }
            return true;
        }
        if (str_ends_with($kind, 'input_audio_transcription.completed')) {
            $this->end(trim(self::text($event, 'transcript') ?? $this->text));
            return false;
        }
        if ($kind === 'error') {
            /** @var mixed $error */
            $error = $event['error'] ?? null;
            $message = (is_array($error) ? self::text($error, 'message') : null) ?? 'the model refused';
            // a commit of less than 100 ms of sound: nothing was said
            $this->end(stripos($message, 'buffer too small') !== false ? '' : new SpeechStreamError(mb_substr($message, 0, 300)));
            return false;
        }
        return true;
    }

    private function end(string|SpeechStreamError $result): void {
        if ($this->done->isComplete()) {
            return;
        }
        if ($result instanceof SpeechStreamError) {
            $this->done->error($result);
            // the error is the caller's, if it waits; nobody waiting is no failure
            $this->done->getFuture()->ignore();
        } else {
            $this->done->complete($result);
        }
    }

    /** @param array<array-key, mixed> $event */
    private static function text(array $event, string $key): ?string {
        /** @var mixed $value */
        $value = $event[$key] ?? null;
        return is_string($value) ? $value : null;
    }

    /** @param array<string, mixed> $value */
    private static function json(array $value): string {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
