<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Config;

/**
 * What a model of speech can do, told by its reference: recognise a whole sound, recognise speech while it is spoken,
 * tell the voices of several people apart. The agent picks a model for a task by these: a voice message goes to a
 * model that takes a file, a dictation of the client app as a stream goes to one that takes a stream.
 *
 * spec: brief/internet.md#модели-речи-и-их-признаки
 */
final class SpeechTraits {
    /** a whole recording in, its text out */
    public const FILE = 'file';
    /** the sound by pieces in, the text heard so far out */
    public const STREAM = 'stream';
    /** the text says who of several people spoke */
    public const SPEAKERS = 'speakers';
    public const ALL = [self::FILE, self::STREAM, self::SPEAKERS];

    /**
     * The known models, by a pattern of the reference; the first that matches tells. A model that is not here takes a
     * file: that is what the speech API of every provider gives.
     */
    private const KNOWN = [
        // the module of this host: a stream and a whole file
        '~^(?:custom:)?nemotron[:/]~' => [self::FILE, self::STREAM],
        // spec: brief/internet.md#сервис-parakeet-без-настройки — the Unified model: a whole file and a stream
        '~^(?:custom:)?parakeet[:/]~' => [self::FILE, self::STREAM],
        // the Realtime API of OpenAI: a stream only
        '~^openai:gpt-live-transcribe~' => [self::STREAM],
        '~^openai:.*realtime~' => [self::STREAM],
        // a model that labels the speakers in its text
        '~diariz~i' => [self::FILE, self::SPEAKERS],
    ];

    /** @return list<string> */
    public static function of(string $ref): array {
        foreach (self::KNOWN as $pattern => $traits) {
            if (preg_match($pattern, $ref) === 1) {
                return $traits;
            }
        }
        return [self::FILE];
    }

    public static function has(string $ref, string $trait): bool {
        return in_array($trait, self::of($ref), true);
    }

    /** The reference with its traits: `nemotron:asr-streaming-0.6b (file, stream)`. */
    public static function label(string $ref): string {
        return $ref . ' (' . implode(', ', self::of($ref)) . ')';
    }
}
