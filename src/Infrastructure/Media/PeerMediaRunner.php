<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Media;

use Amp\Cancellation;
use DomainException;
use Mercurius\Llm\MediaPart;
use OpenCCK\App\Peer\Models\MediaRunner;

use function Mercurius\I18n\t;

/**
 * The models of media of this agent called for a neighbour by the same methods its own tools call: the call is kept in
 * the spend of this agent as its own, and its price comes back for the account of the neighbour.
 *
 * spec: brief/network.md#виды-моделей-и-файлы-соседа
 */
final class PeerMediaRunner implements MediaRunner {
    public function __construct(private readonly MediaModels $models) {}

    public function run(string $kind, string $ref, array $args, Cancellation $cancellation): array {
        $usd = null;
        $tokens = [0, 0];
        $call = new MediaCall(null, null, $cancellation, static function (?float $cost, int $input, int $output) use (&$usd, &$tokens): void {
            $usd = $cost;
            $tokens = [$input, $output];
        });
        $text = null;
        $files = [];
        $error = null;
        switch ($kind) {
            case 'image':
                $drawing = $this->models->draw($ref, self::text($args, 'prompt'), self::option($args, 'aspect_ratio'), $call);
                foreach ($drawing->images as $i => $image) {
                    $files[] = ['name' => sprintf('image-%d.%s', $i + 1, self::extension($image->mime)), 'type' => $image->mime, 'bytes' => $image->bytes];
                }
                $error = $drawing->error;
                break;
            case 'voice':
                [$file, $error] = $this->models->voice($ref, self::text($args, 'text'), $call, self::option($args, 'voice'), self::option($args, 'instructions'));
                $files = $file === null ? [] : [['name' => $file['name'], 'type' => $file['type'], 'bytes' => $file['bytes']]];
                break;
            case 'film':
                /** @var mixed $duration */
                $duration = $args['duration'] ?? null;
                $frame = self::files($args, 'first_frame')[0] ?? null;
                [$file, $error] = $this->models->film(
                    $ref,
                    self::text($args, 'prompt'),
                    self::option($args, 'aspect_ratio'),
                    $call,
                    is_int($duration) ? $duration : null,
                    self::option($args, 'resolution'),
                    $frame === null ? null : MediaPart::image($frame['mime'], $frame['bytes']),
                );
                if ($file !== null) {
                    // the network takes the bytes of a file: a video on the disk is read and removed
                    $bytes = $file['bytes'];
                    if (isset($file['file'])) {
                        $bytes = (string) @file_get_contents($file['file']);
                        @unlink($file['file']);
                    }
                    $files = [['name' => $file['name'], 'type' => $file['type'], 'bytes' => $bytes]];
                }
                break;
            case 'speech':
                $sound = self::files($args, 'files')[0] ?? throw new DomainException(t('media.mcp.no_file'));
                $answer = $this->models->transcribe($ref, $sound['bytes'], $sound['name'], $call);
                [$text, $error] = [$answer->text, $answer->error];
                break;
            case 'vision':
                $images = array_map(static fn(array $f): array => ['bytes' => $f['bytes'], 'mime' => $f['mime']], self::files($args, 'files'));
                $answer = $this->models->look($ref, $images, self::text($args, 'question'), $call);
                [$text, $error] = [$answer->text, $answer->error];
                break;
            case 'video':
                $clip = self::files($args, 'files')[0] ?? throw new DomainException(t('media.mcp.no_file'));
                $answer = $this->models->video($ref, $clip['bytes'], $clip['mime'], self::text($args, 'question'), $call);
                [$text, $error] = [$answer->text, $answer->error];
                break;
            default:
                throw new DomainException(sprintf(t('peer.models.bad_request'), 'kind'));
        }
        if ($error !== null) {
            throw new DomainException($error);
        }
        if ($text === null && $files === []) {
            throw new DomainException(t('media.mcp.no_file'));
        }
        /** @var ?float $usd set by the record of the call */
        return ['text' => $text, 'files' => $files, 'usd' => $usd, 'input' => $tokens[0], 'output' => $tokens[1]];
    }

    /** @param array<string, mixed> $args */
    private static function text(array $args, string $name): string {
        /** @var mixed $value */
        $value = $args[$name] ?? null;
        return is_string($value) ? $value : '';
    }

    /** @param array<string, mixed> $args */
    private static function option(array $args, string $name): ?string {
        /** @var mixed $value */
        $value = $args[$name] ?? null;
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array<string, mixed> $args
     * @return list<array{name: string, mime: string, bytes: string}>
     */
    private static function files(array $args, string $name): array {
        /** @var mixed $value */
        $value = $args[$name] ?? null;
        if ($name === 'first_frame') {
            $value = $value === null ? [] : [$value];
        }
        $out = [];
        /** @var mixed $file */
        foreach (is_array($value) ? $value : [] as $file) {
            if (!is_array($file)) {
                continue;
            }
            /** @var mixed $fileName */
            $fileName = $file['name'] ?? null;
            /** @var mixed $mime */
            $mime = $file['mime'] ?? null;
            /** @var mixed $bytes */
            $bytes = $file['bytes'] ?? null;
            if (is_string($fileName) && is_string($mime) && is_string($bytes)) {
                $out[] = ['name' => $fileName, 'mime' => $mime, 'bytes' => $bytes];
            }
        }
        return $out;
    }

    private static function extension(string $mime): string {
        $sub = explode('/', $mime)[1] ?? 'bin';
        return $sub === 'jpeg' ? 'jpg' : $sub;
    }
}
