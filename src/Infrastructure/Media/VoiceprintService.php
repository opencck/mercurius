<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Media;

use Amp\Cancellation;
use Amp\Http\Client\Form;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Amp\Http\Client\BufferedContent;
use OpenCCK\Infrastructure\Services\ServiceModules;
use RuntimeException;
use Throwable;

/**
 * The voiceprint module (services/voiceprint): who speaks when in a recording, and the voiceprint of a sample. The
 * service keeps nothing: known voices go with each request; their prints never reach the log here either.
 *
 * spec: brief/internet.md#сервис-voiceprint-без-настройки
 * spec: services/voiceprint/BRIEF.md#как-устроено — the routes and their answers
 */
final class VoiceprintService {
    public const MODULE = 'voiceprint';
    /** The voiceprint model of the service: a print of another one does not compare. */
    public const EMBEDDING = 'campplus-zh-en-advanced';
    /** The most stretches of voices taken from an answer: more is not a recording of people talking. */
    public const SEGMENTS_MAX = 20_000;
    /** The size of a print of the service's model. */
    public const DIMENSION = 192;

    /** @param ?\Closure(): bool $enabled whether the owner keeps the voices on (MEDIA_SPEAKERS); null — always */
    public function __construct(
        private readonly HttpClient $http,
        private readonly ServiceModules $modules,
        private readonly ?\Closure $enabled = null,
    ) {}

    /** Whether voices are told apart now: the owner keeps them on and the module answers. */
    public function up(): bool {
        return ($this->enabled === null || ($this->enabled)()) && $this->modules->up(self::MODULE);
    }

    /** Whether the owner turned the voices off (MEDIA_SPEAKERS off): the reason to name instead of a module that is down. */
    public function off(): bool {
        return $this->enabled !== null && !($this->enabled)();
    }

    /** The word of the setting MEDIA_SPEAKERS: only off turns the voices off; empty and anything else keep them. */
    public static function enabledBy(?string $value): bool {
        return strtolower(trim((string) $value)) !== 'off';
    }

    /**
     * Stretches of voices in the sound, voices numbered from 0 by first appearance; a stretch of a known voice carries
     * its id.
     *
     * @param list<array{id: string, vector: list<float>}> $known
     * @return list<array{start: float, end: float, voice: int, id: ?string}>
     * @throws RuntimeException the module is not set up, did not answer, or refused (the reason, without the input)
     */
    public function diarize(string $bytes, string $name, array $known, Cancellation $cancellation): array {
        $form = new Form();
        $form->addStream('file', BufferedContent::fromString($bytes, 'application/octet-stream'), $name);
        if ($known !== []) {
            $form->addField('speakers', json_encode($known, JSON_THROW_ON_ERROR));
        }
        $data = $this->post('/v1/diarize', $form, $cancellation);
        $segments = [];
        /** @var mixed $s */
        foreach (is_array($data['segments'] ?? null) ? $data['segments'] : [] as $s) {
            $voiceNumber = is_array($s) ? ($s['speaker'] ?? null) : null;
            if (!is_array($s) || !is_numeric($s['start'] ?? null) || !is_numeric($s['end'] ?? null) || !is_int($voiceNumber)
                || !is_finite((float) $s['start']) || !is_finite((float) $s['end']) || $voiceNumber < 0 || $voiceNumber > 64) {
                continue;
            }
            if (count($segments) >= self::SEGMENTS_MAX) {
                break;
            }
            $segments[] = [
                'start' => (float) $s['start'],
                'end' => (float) $s['end'],
                'voice' => $voiceNumber,
                'id' => isset($s['id']) && is_string($s['id']) ? $s['id'] : null,
            ];
        }
        return $segments;
    }

    /**
     * The print of a sample of one voice and the seconds of its speech.
     *
     * @return array{list<float>, float}|string the print, or the code of the reason the sample is refused
     *         (no_speech, too_short, several_voices, unreadable_audio)
     * @throws RuntimeException the module is not set up or did not answer
     */
    public function embed(string $bytes, string $name, Cancellation $cancellation): array|string {
        $form = new Form();
        $form->addStream('file', BufferedContent::fromString($bytes, 'application/octet-stream'), $name);
        try {
            $data = $this->post('/v1/embed', $form, $cancellation);
        } catch (VoiceprintRefusal $e) {
            return $e->reason;
        }
        /** @var mixed $raw */
        $raw = $data['vector'] ?? null;
        $vector = is_array($raw) ? array_values(array_filter($raw, static fn(mixed $x): bool => is_numeric($x) && is_finite((float) $x))) : [];
        if (count($vector) !== self::DIMENSION) {
            throw new RuntimeException('voiceprint gave no print');
        }
        return [array_map(floatval(...), $vector), is_numeric($data['speech'] ?? null) ? (float) $data['speech'] : 0.0];
    }

    /**
     * @return array<array-key, mixed>
     * @throws VoiceprintRefusal the service refused the sound (422) with a reason
     */
    private function post(string $path, Form $form, Cancellation $cancellation): array {
        $url = $this->modules->url(self::MODULE);
        $token = $this->modules->token(self::MODULE);
        if ($url === null || $token === null) {
            throw new RuntimeException('voiceprint is not set up');
        }
        $request = new Request($url . $path, 'POST');
        $request->setBody($form);
        $request->setHeader('authorization', 'Bearer ' . $token);
        $request->setTransferTimeout(600);
        $request->setInactivityTimeout(600);
        $request->setBodySizeLimit(4_000_000);
        try {
            $response = $this->http->request($request, $cancellation);
            $body = $response->getBody()->buffer($cancellation, 4_000_000);
        } catch (\Amp\CancelledException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RuntimeException('voiceprint did not answer: ' . (new \ReflectionClass($e))->getShortName());
        }
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $decoded = [];
        }
        $data = is_array($decoded) ? $decoded : [];
        $status = $response->getStatus();
        if ($status === 200) {
            return $data;
        }
        /** @var mixed $code */
        $code = is_array($data['error'] ?? null) ? ($data['error']['code'] ?? null) : null;
        if ($status === 422 && is_string($code)) {
            throw new VoiceprintRefusal(mb_substr($code, 0, 40));
        }
        throw new RuntimeException(sprintf('voiceprint answered HTTP %d%s', $status, is_string($code) ? ' ' . mb_substr($code, 0, 40) : ''));
    }
}
