<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Media;

use Amp\Http\Client\HttpClient;
use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use OpenCCK\App\Agent\Tool\Files\MediaMakeTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\Domain\Agent\ParticipantPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Infrastructure\Config\MediaSettings;
use OpenCCK\Infrastructure\Media\MediaModels;
use OpenCCK\Test\Support\FakeHttpClient;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryLlmCallRepository;

/**
 * Speech by a model of the voice category: a model of OpenRouter (its speech API) or of an MCP; the file goes into
 * the sandbox, the call is in the spend at the price of the catalog.
 *
 * spec: brief/models.md#генерация-речи
 */
final class SpeechGenerateTest extends AsyncTestCase {
    private const CARD = '{"id":"heygen/heygen-voice-1-turbo","output_modalities":[{"type":"speech","supported_parameters":{"voice":{"type":"enum","values":["nadine","bram"]},"response_format":{"type":"enum","values":["pcm"]}}}]}';

    private static function context(): ToolContext {
        return new ToolContext(3, 9, new Member(1, MemberType::Human, Role::admin(), null), new NullCancellation(), new ParticipantPolicy(null, new RunLimits(30, 1000, 900, 120), new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4), true));
    }

    /** @param list<string> $voice */
    private static function settings(array $voice): MediaSettings {
        $settings = MediaSettings::fromEnv([]);
        $settings->follow(static fn(string $kind): array => ['voice' => $voice][$kind] ?? []);
        return $settings;
    }

    public function testTheCategoryTakesOpenRouterAndMcp(): void {
        self::assertSame(
            ['openrouter:heygen/heygen-voice-1-turbo:free', 'elevenlabs/eleven-v3', 'mcp-gem:tts'],
            self::settings(['openrouter:heygen/heygen-voice-1-turbo:free', 'elevenlabs/eleven-v3', 'alibaba:cosyvoice', 'xai:x', 'mcp-gem:tts'])->models('voice'),
        );
    }

    public function testASpeechOfOpenRouterIsSavedWithTheCostOfItsCharacters(): void {
        $http = new FakeHttpClient([
            'https://openrouter.ai/api/v1/audio/speech/models/elevenlabs/eleven-v3' => [200, [], str_replace('heygen/heygen-voice-1-turbo', 'elevenlabs/eleven-v3', self::CARD)],
            'https://openrouter.ai/api/v1/audio/speech' => [200, ['content-type' => 'audio/pcm;rate=24000;channels=1'], "\x00\x00\x01\x00"],
        ]);
        $spend = new InMemoryLlmCallRepository();
        $settings = self::settings(['openrouter:elevenlabs/eleven-v3']);
        $media = new MediaModels(new HttpClient($http, []), 'sk-or', null, $settings, static fn(string $n): ?string => null, $spend);
        $media->useCatalog(static fn(string $ref): ?ModelInfo => $ref === 'openrouter:elevenlabs/eleven-v3' ? new ModelInfo('elevenlabs/eleven-v3', 'Eleven v3', null, 0.0001, 0.0, ['text'], ['speech']) : null);
        $sandbox = new FakeSandbox();

        $made = (new MediaMakeTool($sandbox, $media, $settings, 'voice'))->execute(['text' => 'Привет, мир', 'voice' => 'bram', 'name' => 'hello'], self::context());

        self::assertFalse($made->isError, $made->content);
        self::assertSame('RIFF', substr($sandbox->files[1]['audio/hello.wav'] ?? '', 0, 4), 'raw PCM is saved as WAV');
        self::assertStringContainsString('"voice":"bram"', $http->bodies[1] ?? '');
        self::assertSame('Bearer sk-or', $http->headers[1]['authorization'] ?? null);
        self::assertSame(['openrouter:elevenlabs/eleven-v3', 'media-voice'], [$spend->calls[0]->model ?? null, $spend->calls[0]->purpose ?? null]);
        self::assertEqualsWithDelta(0.0011, $spend->calls[0]->costUsd ?? 0.0, 1e-9, 'eleven characters at the price of one');
    }

    public function testAWavBecomesAVoiceMessageWhileTheConverterWorks(): void {
        $http = new FakeHttpClient([
            'https://openrouter.ai/api/v1/audio/speech/models/heygen/heygen-voice-1-turbo' => [200, [], self::CARD],
            'https://openrouter.ai/api/v1/audio/speech' => [200, ['content-type' => 'audio/pcm;rate=44100;channels=1'], "\x00\x00"],
        ]);
        $settings = self::settings(['heygen/heygen-voice-1-turbo:free']);
        $media = new MediaModels(new HttpClient($http, []), 'sk-or', null, $settings, static fn(string $n): ?string => null, new InMemoryLlmCallRepository());
        $media->useOpus(static fn(string $wav, \Amp\Cancellation $c): ?string => str_starts_with($wav, 'RIFF') ? 'OggS-opus' : null);
        $sandbox = new FakeSandbox();

        $made = (new MediaMakeTool($sandbox, $media, $settings, 'voice'))->execute(['text' => 'Тест', 'name' => 'hello'], self::context());

        self::assertFalse($made->isError, $made->content);
        self::assertSame('OggS-opus', $sandbox->files[1]['audio/hello.ogg'] ?? null);
        self::assertSame(\Mercurius\Messenger\MediaKind::Voice, \OpenCCK\App\Agent\Tool\Messaging\SendFileTool::kind('audio/hello.ogg', null));
        self::assertSame(\Mercurius\Messenger\MediaKind::Audio, \OpenCCK\App\Agent\Tool\Messaging\SendFileTool::kind('audio/hello.wav', 'voice'), 'a WAV is not played as a voice message');
    }

    public function testAModelOfAnotherProviderIsRefusedAndTheNextOneSpeaks(): void {
        $http = new FakeHttpClient([
            'https://openrouter.ai/api/v1/audio/speech/models/heygen/heygen-voice-1-turbo' => [200, [], self::CARD],
            'https://openrouter.ai/api/v1/audio/speech' => [200, ['content-type' => 'audio/mpeg'], 'MP3'],
        ]);
        $settings = self::settings(['heygen/heygen-voice-1-turbo:free']);
        $media = new MediaModels(new HttpClient($http, []), 'sk-or', null, $settings, static fn(string $n): ?string => null, new InMemoryLlmCallRepository());
        $sandbox = new FakeSandbox();

        [$file, $error] = $media->voice('alibaba:cosyvoice', 'x', new \OpenCCK\Infrastructure\Media\MediaCall(3, 9, new NullCancellation()));
        self::assertNull($file);
        self::assertSame(sprintf(\Mercurius\I18n\t('media.models.provider_no_kind'), 'alibaba', 'speech', 'groq, openai'), $error, 'a provider that does not speak in the form of OpenAI');

        $made = (new MediaMakeTool($sandbox, $media, $settings, 'voice'))->execute(['text' => 'Тест', 'name' => 'test'], self::context());

        self::assertFalse($made->isError, $made->content);
        self::assertSame('MP3', $sandbox->files[1]['audio/test.mp3'] ?? null);
        self::assertStringContainsString('"voice":"nadine"', $http->bodies[1] ?? '', 'the first voice of the model when none is named');
        self::assertStringContainsString(sprintf(\Mercurius\I18n\t('tool.media_make.voice_used'), 'nadine'), $made->content, 'the agent is told the voice it was said with');
    }
}
