<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Media;

use Amp\Cancellation;
use Amp\Http\Client\Form;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Amp\Http\Client\StreamedContent;
use OpenCCK\Infrastructure\Services\ServiceModules;
use RuntimeException;
use Throwable;

/**
 * The media-video module (services/media-video): the frames and the sound of a video, by ffmpeg in its own container.
 *
 * spec: brief/skills-mcp.md#модули-сервисы-mcp-и-скиллы — media-video
 */
final class VideoService {
    public const MODULE = 'media-video';

    public function __construct(
        private readonly HttpClient $http,
        private readonly ServiceModules $modules,
        /** MEDIA_VIDEO_TIMEOUT of the module: an edit is waited for that long and a minute more for the transfer */
        private readonly int $timeout = 120,
    ) {}

    /**
     * Edits local files by a recipe of the module (files numbered by their order) into $outFile. The files go to the
     * module as a stream and the result comes back into the file the same way: none is held in memory.
     *
     * spec: brief/internet.md#монтаж-видео
     *
     * @param array<string, mixed> $recipe
     * @param list<string> $files local paths: file0, file1, …
     * @return array{seconds: float, width: int, height: int}
     * @throws RuntimeException with a message for the model
     */
    public function edit(array $recipe, array $files, string $outFile, Cancellation $cancellation): array {
        [$url, $token] = $this->address();
        $form = new Form();
        $form->addField('recipe', json_encode($recipe, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'application/json');
        foreach ($files as $k => $file) {
            $form->addFile('file' . $k, $file, 'application/octet-stream');
        }
        $request = new Request($url . '/edit', 'POST', $form);
        $request->setHeader('authorization', 'Bearer ' . $token);
        $request->setHeader('content-type', $form->getContentType());
        $request->setTransferTimeout($this->timeout + 60);
        $request->setInactivityTimeout($this->timeout + 60);
        $request->setBodySizeLimit(4_000_000_000);
        try {
            $response = $this->http->request($request, $cancellation);
            if ($response->getStatus() !== 200) {
                throw new RuntimeException(self::reason($response->getStatus(), $response->getBody()->buffer($cancellation, 100_000)));
            }
            $out = fopen($outFile, 'wb') ?: throw new RuntimeException('no room for the result');
            try {
                $body = $response->getBody();
                while (($chunk = $body->read($cancellation)) !== null) {
                    if (fwrite($out, $chunk) !== strlen($chunk)) {
                        throw new RuntimeException('no room for the result');
                    }
                }
            } finally {
                fclose($out);
            }
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RuntimeException('media-video did not answer: ' . (new \ReflectionClass($e))->getShortName());
        }
        return [
            'seconds' => (float) ($response->getHeader('x-media-seconds') ?? 0),
            'width' => (int) ($response->getHeader('x-media-width') ?? 0),
            'height' => (int) ($response->getHeader('x-media-height') ?? 0),
        ];
    }

    /**
     * What a local file is: length, frame, rate, codecs.
     *
     * @return array{seconds: float, width: int, height: int, fps: float, video: ?string, audio: ?string, bytes: int}
     * @throws RuntimeException with a message for the model
     */
    public function probe(string $file, Cancellation $cancellation): array {
        [$url, $token] = $this->address();
        $request = new Request($url . '/probe', 'POST', StreamedContent::fromFile($file, 'application/octet-stream'));
        $request->setHeader('authorization', 'Bearer ' . $token);
        $request->setTransferTimeout($this->timeout + 60);
        $request->setInactivityTimeout($this->timeout + 60);
        try {
            $response = $this->http->request($request, $cancellation);
            $text = $response->getBody()->buffer($cancellation, 100_000);
        } catch (Throwable $e) {
            throw new RuntimeException('media-video did not answer: ' . (new \ReflectionClass($e))->getShortName());
        }
        if ($response->getStatus() !== 200) {
            throw new RuntimeException(self::reason($response->getStatus(), $text));
        }
        /** @var mixed $data */
        $data = json_decode($text, true, 4);
        if (!is_array($data)) {
            throw new RuntimeException('media-video answered not JSON');
        }
        $number = static function (string $key) use ($data): float {
            /** @var mixed $value */
            $value = $data[$key] ?? 0;
            return is_int($value) || is_float($value) ? (float) $value : 0.0;
        };
        $name = static function (string $key) use ($data): ?string {
            /** @var mixed $value */
            $value = $data[$key] ?? null;
            return is_string($value) ? mb_substr($value, 0, 40) : null;
        };
        return ['seconds' => $number('seconds'), 'width' => (int) $number('width'), 'height' => (int) $number('height'),
            'fps' => $number('fps'), 'video' => $name('video'), 'audio' => $name('audio'), 'bytes' => (int) $number('bytes')];
    }

    /** @return array{string, string} */
    private function address(): array {
        $url = $this->modules->url(self::MODULE);
        $token = $this->modules->token(self::MODULE);
        if ($url === null || $token === null) {
            throw new RuntimeException('media-video is not set up');
        }
        return [$url, $token];
    }

    /** The error of the module as it said it (its text names the field), or the status. */
    private static function reason(int $status, string $text): string {
        /** @var mixed $data */
        $data = json_decode($text, true, 4);
        /** @var mixed $error */
        $error = is_array($data) ? ($data['error'] ?? null) : null;
        $error = is_string($error) ? $error : null;
        return $error === null ? sprintf('media-video answered HTTP %d', $status) : sprintf('media-video (%d): %s', $status, mb_substr($error, 0, 300));
    }

    public function up(): bool {
        return $this->modules->up(self::MODULE);
    }

    /**
     * A sound in another format (mp3, wav, ogg — Opus, m4a), mono 16 kHz.
     *
     * @throws RuntimeException with a message for the model
     */
    public function audio(string $sound, string $format, Cancellation $cancellation): string {
        $url = $this->modules->url(self::MODULE);
        $token = $this->modules->token(self::MODULE);
        if ($url === null || $token === null) {
            throw new RuntimeException('media-video is not set up');
        }
        $request = new Request($url . '/audio?format=' . rawurlencode($format), 'POST', $sound);
        $request->setHeader('authorization', 'Bearer ' . $token);
        $request->setHeader('content-type', 'application/octet-stream');
        $request->setTransferTimeout(120);
        $request->setInactivityTimeout(120);
        $request->setBodySizeLimit(60_000_000);
        try {
            $response = $this->http->request($request, $cancellation);
            $bytes = $response->getBody()->buffer($cancellation);
        } catch (Throwable $e) {
            throw new RuntimeException('media-video did not answer: ' . (new \ReflectionClass($e))->getShortName());
        }
        if ($response->getStatus() !== 200 || $bytes === '') {
            throw new RuntimeException(sprintf('media-video answered HTTP %d', $response->getStatus()));
        }
        return $bytes;
    }

    /**
     * @return array{seconds: float, frames: list<string>, audio: ?string} frames as JPEG bytes, sound as M4A
     * @throws RuntimeException with a message for the model
     */
    public function frames(string $video, int $count, Cancellation $cancellation): array {
        $url = $this->modules->url(self::MODULE);
        $token = $this->modules->token(self::MODULE);
        if ($url === null || $token === null) {
            throw new RuntimeException('media-video is not set up');
        }
        $request = new Request($url . '/frames?count=' . $count, 'POST', $video);
        $request->setHeader('authorization', 'Bearer ' . $token);
        $request->setHeader('content-type', 'application/octet-stream');
        $request->setTransferTimeout(180);
        $request->setInactivityTimeout(180);
        $request->setBodySizeLimit(60_000_000);
        try {
            $response = $this->http->request($request, $cancellation);
            $text = $response->getBody()->buffer($cancellation);
        } catch (Throwable $e) {
            throw new RuntimeException('media-video did not answer: ' . (new \ReflectionClass($e))->getShortName());
        }
        /** @var mixed $data */
        $data = json_decode($text, true, 8);
        if (!is_array($data)) {
            throw new RuntimeException(sprintf('media-video answered HTTP %d', $response->getStatus()));
        }
        if ($response->getStatus() !== 200) {
            throw new RuntimeException(isset($data['error']) && is_string($data['error']) ? mb_substr($data['error'], 0, 300) : sprintf('HTTP %d', $response->getStatus()));
        }
        $frames = [];
        /** @var mixed $list */
        $list = $data['frames'] ?? null;
        /** @var mixed $frame */
        foreach (is_array($list) ? $list : [] as $frame) {
            $bytes = is_string($frame) ? base64_decode($frame, true) : false;
            if ($bytes !== false && $bytes !== '') {
                $frames[] = $bytes;
            }
        }
        /** @var mixed $sound */
        $sound = $data['audio'] ?? null;
        $audio = is_string($sound) ? base64_decode($sound, true) : false;
        /** @var mixed $seconds */
        $seconds = $data['seconds'] ?? 0;
        return ['seconds' => is_int($seconds) || is_float($seconds) ? (float) $seconds : 0.0, 'frames' => $frames, 'audio' => $audio === false || $audio === '' ? null : $audio];
    }
}
