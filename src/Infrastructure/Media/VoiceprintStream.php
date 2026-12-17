<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Media;

use SensitiveParameter;
use Throwable;

use function Amp\async;

/**
 * Who speaks when in a stream of sound, from the voiceprint module: the sound goes as it is (16 kHz PCM in binary
 * frames), the module answers with stretches of voices as it hears them, a stretch of a known voice with its id. A
 * live conversation asks it, beside the stream of speech, whose voice said each utterance.
 *
 * spec: brief/client-app.md#живой-разговор — голоса
 * spec: services/voiceprint/BRIEF.md#как-устроено — `GET /v1/stream`: start with the known voices, sound, end; events
 *       `segment` and `speaker`
 */
final class VoiceprintStream {
    /** the most stretches kept: two hours of people talking is far less */
    public const SEGMENTS_MAX = 20_000;

    /** @var list<array{start: float, end: float, voice: int}> */
    private array $segments = [];
    /** @var array<int, string> the id of a known voice by the number of a voice of this stream */
    private array $known = [];
    private bool $broken = false;
    private float $until = 0.0;

    /** @param list<array{id: string, vector: list<float>}> $known the known voices to name */
    public function __construct(private readonly SpeechSocket $socket, #[SensitiveParameter] array $known = []) {
        $start = ['type' => 'start'];
        if ($known !== []) {
            $start['speakers'] = $known;
        }
        $socket->send(json_encode($start, JSON_THROW_ON_ERROR));
        async($this->read(...))->ignore();
    }

    /** The address of the stream for the address of the module (http://voiceprint:8000). */
    public static function url(string $base): string {
        return (string) preg_replace('~^http~', 'ws', rtrim($base, '/')) . '/v1/stream';
    }

    public function push(string $pcm): void {
        if ($this->broken || $pcm === '') {
            return;
        }
        try {
            $this->socket->sendBinary($pcm);
        } catch (Throwable) {
            $this->broken = true;
        }
    }

    /** Whether the link to the module broke: the conversation goes on without voices. */
    public function broken(): bool {
        return $this->broken;
    }

    /**
     * The voice that spoke most between two moments of the stream (seconds from its start): its number and the id of
     * the known voice it is; null — no voice was heard then.
     *
     * @return ?array{voice: int, id: ?string}
     */
    public function who(float $from, float $to): ?array {
        $spoken = [];
        foreach ($this->segments as $s) {
            $overlap = min($to, $s['end']) - max($from, $s['start']);
            if ($overlap > 0) {
                $spoken[$s['voice']] = ($spoken[$s['voice']] ?? 0.0) + $overlap;
            }
        }
        if ($spoken === []) {
            return null;
        }
        arsort($spoken);
        $voice = array_key_first($spoken);
        return ['voice' => $voice, 'id' => $this->known[$voice] ?? null];
    }

    /** How far into the stream the module has told the voices (seconds). */
    public function heardUntil(): float {
        return $this->until;
    }

    /** The end of the stream; what the module still says is not waited for. */
    public function close(): void {
        if (!$this->broken) {
            try {
                $this->socket->send('{"type":"end"}');
            } catch (Throwable) {
                // the module is gone: nothing to end
            }
        }
        $this->broken = true;
        $this->socket->close();
    }

    private function read(): void {
        try {
            while (($frame = $this->socket->receive()) !== null) {
                $this->take($frame);
            }
        } catch (Throwable) {
            // a broken link ends the voices, not the conversation
        }
        $this->broken = true;
    }

    /** One event of the module; what does not fit is left out. */
    public function take(string $frame): void {
        try {
            $e = json_decode($frame, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return;
        }
        $voice = is_array($e) ? ($e['speaker'] ?? null) : null;
        if (!is_array($e) || !is_int($voice) || $voice < 0 || $voice > 64) {
            return;
        }
        $id = isset($e['id']) && is_string($e['id']) && strlen($e['id']) <= 64 ? $e['id'] : null;
        if ($id !== null) {
            $this->known[$voice] = $id;
        }
        if (($e['type'] ?? null) === 'segment' && is_numeric($e['start'] ?? null) && is_numeric($e['end'] ?? null) && count($this->segments) < self::SEGMENTS_MAX) {
            $start = (float) $e['start'];
            $end = (float) $e['end'];
            if (is_finite($start) && is_finite($end) && $end > $start && $start >= 0) {
                $this->segments[] = ['start' => $start, 'end' => $end, 'voice' => $voice];
                $this->until = max($this->until, $end);
            }
        }
    }
}
