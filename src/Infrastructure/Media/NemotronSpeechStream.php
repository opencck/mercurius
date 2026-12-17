<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Media;

use Amp\Cancellation;
use Amp\DeferredFuture;
use Throwable;

use function Amp\async;

/**
 * Speech recognised while it is spoken by a speech module of this host — nemotron or parakeet, which speak one
 * protocol: the sound goes as it is, 16 kHz PCM in binary frames, each event of the module carries the whole text heard
 * so far, and the end gives the whole text.
 *
 * spec: brief/internet.md#сервис-nemotron-без-настройки
 * spec: brief/internet.md#сервис-parakeet-без-настройки
 * ref: references/hermes-agent/tools/transcription_streaming.py@e96221fa:L87-L174 (StreamingSession) — push the sound,
 *      read the partial text, finalize, cancel; hermes has cloud models only, the protocol here is the module's own
 */
final class NemotronSpeechStream implements SpeechStream {
    /** the longest text kept, in bytes: five minutes of speech is far less */
    private const TEXT_MAX = 64_000;

    private string $text = '';
    private bool $sent = false;
    private bool $ended = false;
    /** @var DeferredFuture<string> */
    private DeferredFuture $done;

    /** @param ?string $language the language of the speech as the module names it (ru, en, zh…); null — the module decides */
    public function __construct(private readonly SpeechSocket $socket, ?string $language = null) {
        $this->done = new DeferredFuture();
        $start = ['type' => 'start'];
        if ($language !== null && $language !== '') {
            $start['language'] = $language;
        }
        $socket->send(self::json($start));
        async($this->read(...))->ignore();
    }

    /** The address of the stream for the address of the module (http://nemotron:8000). */
    public static function url(string $base): string {
        return (string) preg_replace('~^http~', 'ws', rtrim($base, '/')) . '/v1/stream';
    }

    public function push(string $pcm): void {
        if ($this->ended || $this->done->isComplete() || $pcm === '') {
            return;
        }
        $this->sent = true;
        try {
            $this->socket->sendBinary($pcm);
        } catch (Throwable $e) {
            $this->end(new SpeechStreamError('the link to the model broke: ' . $e::class));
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
                try {
                    $this->socket->send(self::json(['type' => 'end']));
                } catch (Throwable $e) {
                    $this->end(new SpeechStreamError('the link to the model broke: ' . $e::class));
                }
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
                if (!is_array($event)) {
                    continue;
                }
                /** @var mixed $kind */
                $kind = $event['type'] ?? null;
                /** @var mixed $text */
                $text = $event['text'] ?? null;
                if ($kind === 'partial' && is_string($text) && strlen($text) <= self::TEXT_MAX) {
                    $this->text = $text;
                } elseif ($kind === 'final') {
                    $this->end(trim(is_string($text) ? substr($text, 0, self::TEXT_MAX) : $this->text));
                    return;
                } elseif ($kind === 'error') {
                    /** @var mixed $message */
                    $message = $event['message'] ?? null;
                    $this->end(new SpeechStreamError(mb_substr(is_string($message) ? $message : 'the model refused', 0, 300)));
                    return;
                }
            }
            $this->end(new SpeechStreamError('the model closed the link'));
        } catch (Throwable $e) {
            $this->end(new SpeechStreamError('the link to the model broke: ' . $e::class));
        }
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

    /** @param array<string, mixed> $value */
    private static function json(array $value): string {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
