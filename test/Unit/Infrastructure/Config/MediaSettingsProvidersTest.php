<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Config;

use OpenCCK\Infrastructure\Config\ConfigException;
use OpenCCK\Infrastructure\Config\MediaSettings;
use PHPUnit\Framework\TestCase;

/**
 * A model of a provider with a key stands in a category of media when the provider gives that kind in the form of the
 * OpenAI API.
 *
 * spec: brief/models.md#медиа-у-провайдеров-по-ключу
 */
final class MediaSettingsProvidersTest extends TestCase {
    public function testAProviderStandsInTheKindsItGives(): void {
        $media = MediaSettings::fromEnv([
            'MEDIA_SPEECH_MODELS' => 'groq:whisper-large-v3-turbo',
            'MEDIA_IMAGE_MODELS' => 'xai:grok-imagine-image,openai:gpt-image-2,openrouter:a/b',
        ]);
        self::assertSame(['groq:whisper-large-v3-turbo'], $media->models('speech'));
        self::assertSame(['xai:grok-imagine-image', 'openai:gpt-image-2', 'openrouter:a/b'], $media->models('image'));
        self::assertTrue(MediaSettings::voiceMaker('groq:canopylabs/orpheus-v1-english'));
        self::assertTrue(MediaSettings::voiceMaker('openai:gpt-4o-mini-tts'));
        self::assertTrue(MediaSettings::voiceMaker('heygen/heygen-voice-1-turbo:free'), 'a bare model of OpenRouter with a variant');
        self::assertFalse(MediaSettings::voiceMaker('xai:grok-voice'), 'xAI speaks by its own protocol');
    }

    public function testAProviderWithoutTheKindIsRefused(): void {
        $refused = [];
        foreach ([['MEDIA_IMAGE_MODELS', 'groq:flux'], ['MEDIA_SPEECH_MODELS', 'anthropic:claude-haiku-5-5'], ['MEDIA_SPEECH_MODELS', 'xai:grok-stt']] as [$setting, $ref]) {
            try {
                MediaSettings::fromEnv([$setting => $ref]);
            } catch (ConfigException) {
                $refused[] = $ref;
            }
        }
        self::assertSame(['groq:flux', 'anthropic:claude-haiku-5-5', 'xai:grok-stt'], $refused);
        self::assertSame(['openai:whisper-1'], MediaSettings::fromEnv(['MEDIA_SPEECH_MODELS' => 'openai:whisper-1'])->models('speech'), 'OpenAI hears as before');
    }
}
