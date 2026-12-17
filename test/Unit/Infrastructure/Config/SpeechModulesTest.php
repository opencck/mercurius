<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Config;

use OpenCCK\Infrastructure\Config\MediaSettings;
use OpenCCK\Infrastructure\Config\SpeechTraits;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/internet.md#модели-речи-и-их-признаки
 * spec: brief/internet.md#сервис-nemotron-без-настройки
 * spec: brief/internet.md#сервис-parakeet-без-настройки
 */
final class SpeechModulesTest extends TestCase {
    private const TOKEN = 'nnnnnnnnnnnnnnnnnnnnnnnn';

    /**
     * @param array<string, string> $env
     * @param list<string> $up the modules that answer
     * @param ?list<string> $named the list of speech the owner named in the dialog
     */
    private static function media(array $env, array $up, ?array $named = null): MediaSettings {
        $media = MediaSettings::fromEnv($env);
        $media->useLocal(static fn(string $module): bool => in_array($module, $up, true));
        if ($named !== null) {
            $media->follow(static fn(string $kind): array => $kind === 'speech' ? $named : []);
        }
        return $media;
    }

    public function testTraitsOfAModelAreToldByItsReference(): void {
        self::assertSame(['file', 'stream'], SpeechTraits::of('nemotron:asr-streaming-0.6b'));
        self::assertSame(['file'], SpeechTraits::of('whisper:small'));
        self::assertSame(['file'], SpeechTraits::of('groq:whisper-large-v3-turbo'));
        self::assertSame(['stream'], SpeechTraits::of('openai:gpt-live-transcribe'));
        self::assertSame(['file', 'speakers'], SpeechTraits::of('openai:gpt-4o-transcribe-diarize'));
        self::assertSame(['file'], SpeechTraits::of('openai:gpt-4o-transcribe'));
        self::assertTrue(SpeechTraits::has('nemotron:asr-streaming-0.6b', SpeechTraits::STREAM));
        self::assertFalse(SpeechTraits::has('whisper:small', SpeechTraits::STREAM));
        self::assertSame('whisper:small (file)', SpeechTraits::label('whisper:small'));
    }

    public function testAModuleWithATokenIsAnEndpointAndAProviderOfItsModel(): void {
        $media = self::media(['NEMOTRON_TOKEN' => self::TOKEN], []);
        self::assertSame(['nemotron' => 'http://nemotron:8000/v1'], $media->endpoints);
        self::assertSame(['nemotron' => 'asr-streaming-0.6b'], $media->localModels());
        // it does not answer: nothing recognises speech
        self::assertNull($media->localSpeech());
        self::assertNull($media->localStream());
        self::assertSame([], $media->models('speech'));
        self::assertSame([], $media->speechStreams());
        self::assertSame('http://speech:9000', MediaSettings::moduleUrl(['NEMOTRON_URL' => 'http://speech:9000/'], 'nemotron'));
    }

    public function testTheModuleThatTakesAStreamIsTakenFirstByItself(): void {
        $env = ['NEMOTRON_TOKEN' => self::TOKEN, 'WHISPER_TOKEN' => self::TOKEN, 'WHISPER_MODEL' => 'medium'];
        $both = self::media($env, ['nemotron', 'whisper']);
        self::assertSame(['nemotron:asr-streaming-0.6b'], $both->models('speech'));
        self::assertSame('nemotron:asr-streaming-0.6b', $both->localStream());
        self::assertSame(['nemotron:asr-streaming-0.6b'], $both->speechStreams());

        // nemotron fell: whisper recognises the files, nothing takes a stream
        $whisper = self::media($env, ['whisper']);
        self::assertSame(['whisper:medium'], $whisper->models('speech'));
        self::assertSame([], $whisper->speechStreams());
    }

    public function testAListOfTheOwnerComesFirstAndTheModuleStillTakesTheStream(): void {
        $env = ['NEMOTRON_TOKEN' => self::TOKEN, 'WHISPER_TOKEN' => self::TOKEN, 'OPENAI_API_KEY' => 'k'];
        $media = self::media($env, ['nemotron', 'whisper'], ['whisper:small', 'openai:gpt-live-transcribe']);
        // a whole sound does not go to a model that takes a stream only
        self::assertSame(['whisper:small'], $media->models('speech'));
        // the stream: the owner's model first, the module after it
        self::assertSame(['openai:gpt-live-transcribe', 'nemotron:asr-streaming-0.6b'], $media->speechStreams());

        $named = self::media($env, ['nemotron'], ['nemotron:asr-streaming-0.6b']);
        self::assertSame(['nemotron:asr-streaming-0.6b'], $named->models('speech'));
        self::assertSame(['nemotron:asr-streaming-0.6b'], $named->speechStreams());
    }

    public function testParakeetTakesTheStreamAndTheFilesBeforeTheOthers(): void {
        self::assertSame(['file', 'stream'], SpeechTraits::of('parakeet:unified-asr-0.6b'));
        $env = ['PARAKEET_TOKEN' => self::TOKEN, 'NEMOTRON_TOKEN' => self::TOKEN, 'WHISPER_TOKEN' => self::TOKEN];
        $all = self::media($env, ['parakeet', 'nemotron', 'whisper']);
        self::assertSame(['parakeet' => 'unified-asr-0.6b', 'nemotron' => 'asr-streaming-0.6b', 'whisper' => 'small'], $all->localModels());
        self::assertSame(['parakeet:unified-asr-0.6b'], $all->models('speech'));
        self::assertSame('parakeet:unified-asr-0.6b', $all->localStream());
        self::assertSame('http://parakeet:8000/v1', $all->endpoints['parakeet']);

        // parakeet fell: nemotron takes the stream and the files
        $nemotron = self::media($env, ['nemotron', 'whisper']);
        self::assertSame('nemotron:asr-streaming-0.6b', $nemotron->localStream());
        self::assertSame(['nemotron:asr-streaming-0.6b'], $nemotron->models('speech'));
        self::assertSame('parakeet:big', self::media(['PARAKEET_TOKEN' => self::TOKEN, 'PARAKEET_MODEL' => 'big'], ['parakeet'])->localStream());
    }

    /** spec: brief/client-app.md#живой-разговор — the owner may name either module of this host that answers for the stream */
    public function testAnyModuleThatAnswersMayBeNamedForTheStream(): void {
        $env = ['PARAKEET_TOKEN' => self::TOKEN, 'NEMOTRON_TOKEN' => self::TOKEN, 'WHISPER_TOKEN' => self::TOKEN];
        $all = self::media($env, ['parakeet', 'nemotron', 'whisper']);
        self::assertTrue($all->localStreamUp('nemotron:asr-streaming-0.6b'), 'the second module answers too');
        self::assertTrue($all->localStreamUp('parakeet:unified-asr-0.6b'));
        self::assertFalse($all->localStreamUp('nemotron:other'), 'not the model it serves');
        self::assertFalse($all->localStreamUp('whisper:small'), 'whisper takes no stream');
        self::assertFalse(self::media($env, ['parakeet'])->localStreamUp('nemotron:asr-streaming-0.6b'), 'a module that fell');
    }

    /** A module is a provider of the registry under its own name: a word a provider of models already has would be refused. */
    public function testTheNamesOfTheModulesAreFreeInTheRegistryOfProviders(): void {
        $taken = [...\Mercurius\Llm\Provider\Providers::takenWords(), ...\OpenCCK\App\Agent\Model\ModelCatalogView::known()];
        foreach (array_keys(MediaSettings::MODULES) as $module) {
            self::assertNotContains($module, $taken);
            $registry = new \OpenCCK\App\Agent\Model\ProviderRegistry($taken);
            \OpenCCK\App\Agent\Model\ModuleProviders::sync($registry, $module, MediaSettings::MODULES[$module], true, 'about');
            self::assertSame([$module], $registry->available());
        }
    }

    public function testAModuleNameIsAModelOfSpeechOnly(): void {
        $this->expectException(\OpenCCK\Infrastructure\Config\ConfigException::class);
        MediaSettings::fromEnv(['NEMOTRON_TOKEN' => self::TOKEN, 'MEDIA_VISION_MODELS' => 'nemotron:asr-streaming-0.6b']);
    }
}
