<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Media;

use Amp\Http\Client\HttpClient;
use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Infrastructure\Config\MediaSettings;
use OpenCCK\Infrastructure\Media\MediaCall;
use OpenCCK\Infrastructure\Media\MediaModels;
use OpenCCK\Test\Support\FakeHttpClient;
use OpenCCK\Test\Support\InMemoryLlmCallRepository;

/**
 * Vision, speech and video models over OpenAI-compatible APIs: OpenRouter, OpenAI or an endpoint of the owner's own;
 * the next model of the list when one fails; the spend recorded like any model call.
 */
final class MediaModelsTest extends AsyncTestCase {
    private InMemoryLlmCallRepository $calls;
    private FakeHttpClient $http;

    /** @param array<string, array{int, array<non-empty-string, string>, string}> $responses */
    private function models(array $responses = [], ?string $openAiKey = null): MediaModels {
        $http = $this->http = new FakeHttpClient($responses);
        $this->calls = new InMemoryLlmCallRepository();
        $settings = MediaSettings::fromEnv(['MEDIA_ENDPOINTS' => 'whisper=http://whisper:8000/v1']);
        return new MediaModels(new HttpClient($http, []), 'or-key', $openAiKey, $settings, static fn(string $name): ?string => $name === 'whisper' ? 'w-key' : null, $this->calls);
    }

    private static function call(): MediaCall {
        return new MediaCall(7, 70, new NullCancellation());
    }

    /** @return array{int, array<non-empty-string, string>, string} */
    private static function chat(string $text, float $cost = 0.0001): array {
        return [200, ['content-type' => 'application/json'], json_encode(['choices' => [['message' => ['content' => $text], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1200, 'completion_tokens' => 60, 'cost' => $cost]], JSON_THROW_ON_ERROR)];
    }

    public function testAPictureGoesAsAnImagePartAndTheSpendIsRecorded(): void {
        $models = $this->models(['https://openrouter.ai/api/v1/chat/completions' => self::chat('На фото кот.')]);

        $answer = $models->look('openrouter:z-ai/glm-5.3-flash', [['bytes' => 'JPEG', 'mime' => 'image/jpeg']], 'Опиши кратко.', self::call());

        self::assertSame(['На фото кот.', null], [$answer->text, $answer->error]);
        /** @var array{model: string, messages: list<array{content: list<array<string, mixed>>}>} $body */
        $body = json_decode($this->http->bodies[0], true, 16, JSON_THROW_ON_ERROR);
        self::assertSame('z-ai/glm-5.3-flash', $body['model']);
        self::assertSame(['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,' . base64_encode('JPEG')]], $body['messages'][0]['content'][1]);
        self::assertSame('Bearer or-key', $this->http->headers[0]['authorization'] ?? null);
        $record = $this->calls->calls[0];
        self::assertSame(['media-vision', 'openrouter:z-ai/glm-5.3-flash', 1200, 60, 0.0001, 7, 70], [$record->purpose, $record->model, $record->inputTokens, $record->outputTokens, $record->costUsd, $record->conversationId, $record->runId]);
    }

    private static function used(\OpenCCK\Domain\Repository\RunRepository $runs, int $id): ?int {
        return $runs->find($id)?->tokensUsed;
    }

    public function testAPictureARunLookedAtCountsInTheTokensOfThatRun(): void {
        // spec: brief/operations.md#расход-что-знает-агент — the tokens of a run are all the tokens its calls spent
        $models = $this->models(['https://openrouter.ai/api/v1/chat/completions' => self::chat('На фото кот.')]);
        $runs = new \OpenCCK\Test\Support\InMemoryRunRepository();
        $models->useRuns($runs);
        $run = $runs->start(7, 1, 'test/model', new \OpenCCK\Domain\Agent\RunLimits(30, 100_000, 900, 120)) ?? self::fail('no run');

        $models->look('openrouter:z-ai/glm-5.3-flash', [['bytes' => 'JPEG', 'mime' => 'image/jpeg']], 'Опиши кратко.', new MediaCall(7, $run->id, new NullCancellation()));
        self::assertSame(1260, self::used($runs, $run->id));

        // a picture that came before any run belongs to no run
        $models->look('openrouter:z-ai/glm-5.3-flash', [['bytes' => 'JPEG', 'mime' => 'image/jpeg']], 'Опиши кратко.', new MediaCall(7, null, new NullCancellation()));
        self::assertLessThan(2000, (int) self::used($runs, $run->id), 'the second picture was counted in no run');
    }

    public function testAPictureIsDrawnByAnOpenRouterImageModelAndItsCostRecorded(): void {
        // spec: brief/models.md#генерация-картинок
        $models = $this->models(['https://openrouter.ai/api/v1/images' => [200, ['content-type' => 'application/json'], json_encode([
            'data' => [['b64_json' => base64_encode('PNG'), 'media_type' => 'image/png']],
            'usage' => ['prompt_tokens' => 0, 'completion_tokens' => 4175, 'cost' => 0.04],
        ], JSON_THROW_ON_ERROR)]]);

        $drawn = $models->draw('openrouter:bytedance-seed/seedream-4.5', 'кот в шляпе', '1:1', self::call());

        self::assertNull($drawn->error);
        self::assertSame('PNG', $drawn->images[0]->bytes ?? null);
        /** @var array<string, mixed> $body */
        $body = json_decode($this->http->bodies[0], true, 16, JSON_THROW_ON_ERROR);
        self::assertSame(['bytedance-seed/seedream-4.5', 'кот в шляпе', '1:1'], [$body['model'] ?? null, $body['prompt'] ?? null, $body['aspect_ratio'] ?? null]);
        $record = $this->calls->calls[0];
        self::assertSame(['media-image', 'openrouter:bytedance-seed/seedream-4.5', 4175, 0.04], [$record->purpose, $record->model, $record->outputTokens, $record->costUsd]);

        $failed = $this->models([])->draw('openrouter:x/y', 'кот', null, self::call());
        self::assertSame([], $failed->images);
        self::assertNotNull($failed->error, 'no answer queued: the error is the reason');
    }

    public function testAClaudeModelLooksThroughTheClientOfItsProvider(): void {
        $claude = new \OpenCCK\Test\Support\ScriptedLlm([\OpenCCK\Test\Support\ScriptedLlm::text('Кот.')]);
        $this->calls = new InMemoryLlmCallRepository();
        $models = new MediaModels(new HttpClient(new FakeHttpClient([]), []), null, null, MediaSettings::fromEnv([]), static fn(string $n): ?string => null, $this->calls, clients: ['anthropic' => $claude]);

        $answer = $models->look('anthropic:claude-haiku-5-5', [['bytes' => 'JPEG', 'mime' => 'image/jpeg']], 'Что на фото?', self::call());

        self::assertSame('Кот.', $answer->text);
        self::assertSame('claude-haiku-5-5', $claude->requests[0]->model);
        self::assertSame('image/jpeg', $claude->requests[0]->messages[0]->media[0]->mime ?? null);
        self::assertSame('media-vision', $this->calls->calls[0]->purpose);
    }

    /** spec: brief/operations.md#расход-что-знает-агент */
    public function testAPictureIsPricedByTheWayItsProviderIsPaid(): void {
        $catalog = new \OpenCCK\Test\Support\InMemoryModelStores();
        $catalog->replace('anthropic', [new \Mercurius\Llm\ModelCatalog\ModelInfo('claude-haiku-5-5', 'Haiku', 1000, 0.001, 0.01, cacheReadPricePerToken: 0.0001)]);
        foreach (['anthropic' => 0.05 + 0.005 + 0.1, 'claude' => 0.0] as $provider => $cost) {
            $this->calls = new InMemoryLlmCallRepository();
            $llm = new \OpenCCK\Test\Support\ScriptedLlm([new \Mercurius\Llm\ChatResponse('Кот', [], \Mercurius\Llm\FinishReason::Stop, new \Mercurius\Llm\Usage(50, 10, 50, 0, 6), 'claude-haiku-5-5', 'g')]);
            $models = new MediaModels(new HttpClient(new FakeHttpClient([]), []), null, null, MediaSettings::fromEnv([]), static fn(string $n): ?string => null, $this->calls, clients: [$provider => $llm]);
            $models->useCost(new \OpenCCK\App\Agent\Model\CallCost($catalog));

            $models->look($provider . ':claude-haiku-5-5', [['bytes' => 'JPEG', 'mime' => 'image/jpeg']], 'Что на фото?', self::call());

            self::assertEqualsWithDelta($cost, $this->calls->calls[0]->costUsd, 1e-9, $provider);
            self::assertSame([100, 6], [$this->calls->calls[0]->inputTokens, $this->calls->calls[0]->reasoningTokens]);
        }
    }

    public function testAModelThatSpentTheAnswerOnReasoningIsAskedAgainWithMoreRoom(): void {
        $thinker = new \OpenCCK\Test\Support\ScriptedLlm([\OpenCCK\Test\Support\ScriptedLlm::cut(''), \OpenCCK\Test\Support\ScriptedLlm::text('Кот.')]);
        $this->calls = new InMemoryLlmCallRepository();
        $models = new MediaModels(new HttpClient(new FakeHttpClient([]), []), null, null, MediaSettings::fromEnv([]), static fn(string $n): ?string => null, $this->calls, clients: ['anthropic' => $thinker]);

        $answer = $models->look('anthropic:claude-haiku-5-5', [['bytes' => 'JPEG', 'mime' => 'image/jpeg']], 'Что на фото?', self::call());

        self::assertSame(['Кот.', null], [$answer->text, $answer->error]);
        self::assertSame([4000, 8000], [$thinker->requests[0]->maxTokens, $thinker->requests[1]->maxTokens]);
        // both calls were paid for: the spend holds the two
        self::assertSame([200, 20], [$this->calls->calls[0]->inputTokens, $this->calls->calls[0]->outputTokens]);
    }

    public function testAnAnswerCutTwiceSaysTheReasoningTookTheRoom(): void {
        $thinker = new \OpenCCK\Test\Support\ScriptedLlm([\OpenCCK\Test\Support\ScriptedLlm::cut(''), \OpenCCK\Test\Support\ScriptedLlm::cut('')]);
        $this->calls = new InMemoryLlmCallRepository();
        $models = new MediaModels(new HttpClient(new FakeHttpClient([]), []), null, null, MediaSettings::fromEnv([]), static fn(string $n): ?string => null, $this->calls, clients: ['anthropic' => $thinker]);

        $answer = $models->look('anthropic:claude-haiku-5-5', [['bytes' => 'JPEG', 'mime' => 'image/jpeg']], 'Что на фото?', self::call());

        self::assertNull($answer->text);
        self::assertSame('ответ не поместился в 8000 токенов: модель потратила их на размышление', $answer->error);
        self::assertCount(2, $thinker->requests);
    }

    public function testACutAnswerIsMarkedAndNotAskedAgain(): void {
        $llm = new \OpenCCK\Test\Support\ScriptedLlm([\OpenCCK\Test\Support\ScriptedLlm::cut('Кот и соб')]);
        $this->calls = new InMemoryLlmCallRepository();
        $models = new MediaModels(new HttpClient(new FakeHttpClient([]), []), null, null, MediaSettings::fromEnv([]), static fn(string $n): ?string => null, $this->calls, clients: ['anthropic' => $llm]);

        $answer = $models->look('anthropic:claude-haiku-5-5', [['bytes' => 'JPEG', 'mime' => 'image/jpeg']], 'Кто на фото?', self::call());

        self::assertCount(1, $llm->requests);
        self::assertSame(['Кот и соб', true], [$answer->text, $answer->cut]);
        self::assertSame($this->calls->calls[0]->outputTokens, $answer->outputTokens);
        self::assertSame('length', $this->calls->calls[0]->finishReason, 'the spend keeps how the answer ended');
        self::assertStringEndsWith("\nКот и соб", (string) $answer->marked());
    }

    public function testSpeechIsAFileUploadToItsEndpoint(): void {
        $models = $this->models(['http://whisper:8000/v1/audio/transcriptions' => [200, [], '{"text":"Привет, это голосовое."}']]);

        $answer = $models->transcribe('custom:whisper/large-v3', 'OGG', 'voice-7.ogg', self::call());

        self::assertSame('Привет, это голосовое.', $answer->text);
        self::assertSame('Bearer w-key', $this->http->headers[0]['authorization'] ?? null);
        self::assertStringContainsString('name="model"', $this->http->bodies[0]);
        self::assertStringContainsString('large-v3', $this->http->bodies[0]);
        self::assertStringContainsString('filename="voice-7.ogg"', $this->http->bodies[0]);
        self::assertSame('media-speech', $this->calls->calls[0]->purpose);
    }

    /** @param array<string, array{int, array<non-empty-string, string>, string}> $responses */
    private function withProviders(array $responses, bool $keys = true): MediaModels {
        $http = $this->http = new FakeHttpClient($responses);
        $this->calls = new InMemoryLlmCallRepository();
        $access = static fn(string $provider): ?array => $keys && in_array($provider, ['groq', 'xai', 'nvidia'], true)
            ? ['base' => \Mercurius\Llm\Provider\MediaApis::address($provider) ?? '', 'key' => $provider . '-key']
            : null;
        return new MediaModels(new HttpClient($http, []), 'or-key', null, MediaSettings::fromEnv([]), static fn(string $n): ?string => null, $this->calls, providerAccess: $access, version: '2.0.1');
    }

    /** spec: brief/models.md#медиа-у-провайдеров-по-ключу — Groq Whisper by the key of Groq at its address */
    public function testSpeechOfGroqIsHeardAtItsAddressWithItsKey(): void {
        $models = $this->withProviders(['https://api.groq.com/openai/v1/audio/transcriptions' => [200, [], '{"text":"Голос через Groq."}']]);

        $answer = $models->transcribe('groq:whisper-large-v3-turbo', 'OGG', 'voice-1.ogg', self::call());

        self::assertSame('Голос через Groq.', $answer->text);
        self::assertSame('Bearer groq-key', $this->http->headers[0]['authorization'] ?? null);
        self::assertStringContainsString('whisper-large-v3-turbo', $this->http->bodies[0]);
        self::assertStringNotContainsString('groq:', $this->http->bodies[0], 'the model goes without the provider');
        self::assertSame(['media-speech', 'groq:whisper-large-v3-turbo'], [$this->calls->calls[0]->purpose, $this->calls->calls[0]->model]);
    }

    public function testSpeechOfGroqIsSaidAsWavWithItsVoice(): void {
        $wav = 'RIFF' . pack('V', 40) . 'WAVE' . 'fmt ' . pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16) . 'data' . pack('V', 4) . 'ABCD';
        $models = $this->withProviders(['https://api.groq.com/openai/v1/audio/speech' => [200, ['content-type' => 'audio/wav'], $wav]]);

        [$file, $error] = $models->voice('groq:canopylabs/orpheus-v1-english', 'Hello there.', self::call());

        self::assertNull($error);
        self::assertSame(['speech.wav', 'audio/wav', 'autumn'], [$file['name'] ?? null, $file['type'] ?? null, $file['voice'] ?? null]);
        /** @var array<string, mixed> $body */
        $body = json_decode($this->http->bodies[0], true, 16, JSON_THROW_ON_ERROR);
        self::assertSame(['model' => 'canopylabs/orpheus-v1-english', 'input' => 'Hello there.', 'response_format' => 'wav', 'voice' => 'autumn'], $body);
        self::assertSame('media-voice', $this->calls->calls[0]->purpose);
    }

    /** spec: brief/models.md#медиа-у-провайдеров-по-ключу — a priced speech of a provider costs its characters, for the limits of peers */
    public function testSpeechOfAProviderCostsItsCharactersByTheCatalog(): void {
        $wav = 'RIFF' . pack('V', 40) . 'WAVE' . 'fmt ' . pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16) . 'data' . pack('V', 4) . 'ABCD';
        $models = $this->withProviders(['https://api.groq.com/openai/v1/audio/speech' => [200, ['content-type' => 'audio/wav'], $wav]]);
        $models->useCatalog(static fn(string $ref): ?\Mercurius\Llm\ModelCatalog\ModelInfo => $ref === 'groq:canopylabs/orpheus-v1-english'
            ? new \Mercurius\Llm\ModelCatalog\ModelInfo('canopylabs/orpheus-v1-english', 'Orpheus', 4000, 0.000022, 0.0, ['text'], ['speech'])
            : null);

        $models->voice('groq:canopylabs/orpheus-v1-english', 'Hello there.', self::call());

        self::assertEqualsWithDelta(12.0 * 0.000022, $this->calls->calls[0]->costUsd, 1e-12);
    }

    public function testAPictureOfXaiIsDrawnByItsImagesApi(): void {
        $models = $this->withProviders(['https://api.x.ai/v1/images/generations' => [200, ['content-type' => 'application/json'], '{"data":[{"b64_json":"' . base64_encode('PNG') . '"}]}']]);

        $drawn = $models->draw('xai:grok-imagine-image', 'кот', '1:1', self::call());

        self::assertNull($drawn->error);
        self::assertSame('PNG', $drawn->images[0]->bytes ?? null);
        self::assertSame('Bearer xai-key', $this->http->headers[0]['authorization'] ?? null);
        self::assertSame('media-image', $this->calls->calls[0]->purpose);
    }

    /** spec: brief/models.md#провайдер-nvidia — a picture of NVIDIA goes to the address of its model, in its own form */
    public function testAPictureOfNvidiaIsDrawnAtTheAddressOfItsModel(): void {
        $models = $this->withProviders(['https://ai.api.nvidia.com/v1/genai/black-forest-labs/flux-3-image-klein' => [200, ['content-type' => 'application/json'], '{"artifacts":[{"base64":"' . base64_encode("\xFF\xD8JPEG") . '","finishReason":"SUCCESS"}]}']]);

        $drawn = $models->draw('nvidia:black-forest-labs/flux-3-image-klein', 'кот', '16:9', self::call());

        self::assertNull($drawn->error);
        self::assertSame(["\xFF\xD8JPEG", 'image/jpeg'], [$drawn->images[0]->bytes ?? null, $drawn->images[0]->mime ?? null]);
        self::assertSame('Bearer nvidia-key', $this->http->headers[0]['authorization'] ?? null);
        self::assertSame('Mercurius/2.0.1', $this->http->headers[0]['user-agent'] ?? null);
        self::assertSame(['prompt' => 'кот', 'width' => 1344, 'height' => 768], json_decode($this->http->bodies[0], true), 'the schema of the model takes nothing else');
        self::assertSame(['media-image', 'nvidia:black-forest-labs/flux-3-image-klein'], [$this->calls->calls[0]->purpose, $this->calls->calls[0]->model]);
        self::assertSame(0.0, $this->calls->calls[0]->costUsd, 'NVIDIA is free: the call costs nothing, not an unknown price');

        $models = $this->withProviders([]);
        $refused = $models->draw('nvidia:../../v1/chat/completions', 'кот', null, self::call());
        self::assertNotNull($refused->error, 'a model that is no author/name never becomes an address');
        self::assertSame([], $this->http->bodies);
    }

    public function testAProviderWithoutItsKeyOrWithoutTheKindSaysSo(): void {
        $models = $this->withProviders([], keys: false);
        $answer = $models->transcribe('groq:whisper-large-v3', 'OGG', 'v.ogg', self::call());
        self::assertStringContainsString('GROQ_API_KEY', (string) $answer->error);
        self::assertSame([], $this->http->requested, 'nothing went anywhere');

        $models = $this->withProviders([]);
        $answer = $models->transcribe('anthropic:claude-haiku-5-5', 'OGG', 'v.ogg', self::call());
        self::assertNotNull($answer->error);
        self::assertSame([], $this->http->requested, 'not to OpenRouter under the name of another provider');
        $drawn = $models->draw('groq:flux', 'кот', null, self::call());
        self::assertNotNull($drawn->error);
        self::assertSame([], $this->http->requested);
    }

    /** spec: brief/internet.md#сервис-whisper-без-настройки — the model of the module by the name of its provider */
    public function testTheModelOfTheWhisperModuleIsHeardAtItsAddress(): void {
        $models = $this->models(['http://whisper:8000/v1/audio/transcriptions' => [200, [], '{"text":"Модуль слышит."}']]);

        $answer = $models->transcribe('whisper:small', 'OGG', 'voice-2.ogg', self::call());

        self::assertSame('Модуль слышит.', $answer->text);
        self::assertSame('Bearer w-key', $this->http->headers[0]['authorization'] ?? null);
        self::assertStringContainsString("\r\n\r\nsmall\r\n", $this->http->bodies[0]);
    }

    public function testAnEndpointInsideTheHostNetworkIsReachedDirectlyAndTheRestByTheModelsRoute(): void {
        $routed = new FakeHttpClient(['https://openrouter.ai/api/v1/audio/transcriptions' => [200, [], '{"text":"через маршрут"}']]);
        $direct = new FakeHttpClient([
            'http://whisper:8000/v1/audio/transcriptions' => [200, [], '{"text":"напрямую"}'],
            'http://10.0.0.5:9000/v1/audio/transcriptions' => [200, [], '{"text":"частный адрес"}'],
        ]);
        $settings = MediaSettings::fromEnv(['MEDIA_ENDPOINTS' => 'whisper=http://whisper:8000/v1,lan=http://10.0.0.5:9000/v1']);
        $models = new MediaModels(new HttpClient($routed, []), 'or-key', null, $settings, static fn(string $n): ?string => null, new InMemoryLlmCallRepository(), localHttp: new HttpClient($direct, []));

        self::assertSame('напрямую', $models->transcribe('custom:whisper/small', 'OGG', 'v.ogg', self::call())->text);
        self::assertSame('частный адрес', $models->transcribe('custom:lan/whisper', 'OGG', 'v.ogg', self::call())->text);
        self::assertSame('через маршрут', $models->transcribe('openrouter:openai/whisper-1', 'OGG', 'v.ogg', self::call())->text);
        self::assertCount(2, $direct->bodies);
        self::assertCount(1, $routed->bodies);
        self::assertArrayNotHasKey('authorization', $direct->headers[0]);
    }

    public function testTheNextModelWhenOneFailsAndEveryReasonWhenAllDo(): void {
        $models = $this->models([
            'https://openrouter.ai/api/v1/chat/completions' => [400, [], '{"error":{"message":"No endpoints found that support image input"}}'],
            'https://api.openai.com/v1/chat/completions' => self::chat('Чек на 1200 ₽.'),
        ], 'oa-key');

        $answer = $models->first(['openrouter:x/text-only', 'openai:gpt-6-luna'], static fn(string $ref) => $models->look($ref, [['bytes' => 'J', 'mime' => 'image/png']], 'Что тут?', self::call()));

        self::assertSame(['Чек на 1200 ₽.', 'openai:gpt-6-luna'], [$answer->text, $answer->model]);
        /** @var array<string, mixed> $openAi */
        $openAi = json_decode($this->http->bodies[1], true, 16, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('max_completion_tokens', $openAi, 'OpenAI takes max_completion_tokens');

        $models = $this->models(['https://openrouter.ai/api/v1/chat/completions' => [500, [], 'oops']]);
        $failed = $models->first(['openrouter:a/b', 'openai:gpt-6-luna'], static fn(string $ref) => $models->look($ref, [['bytes' => 'J', 'mime' => 'image/png']], 'Что тут?', self::call()));
        self::assertNull($failed->text);
        self::assertStringContainsString('HTTP 500', $failed->error ?? '');
        self::assertStringContainsString('OPENAI_API_KEY', $failed->error ?? '', 'no key — no request, and the reason says so');
        self::assertCount(2, $this->http->bodies, 'a server error is asked once more, as for the text models');
    }

    public function testAVideoGoesAsAVideoPart(): void {
        $models = $this->models(['https://openrouter.ai/api/v1/chat/completions' => self::chat('На видео собака бежит.')]);

        $answer = $models->video('google/gemini-3.8-flash', 'MP4', 'video/mp4', 'Что происходит?', self::call());

        self::assertSame('На видео собака бежит.', $answer->text);
        /** @var array{messages: list<array{content: list<array{type: string}>}>} $body */
        $body = json_decode($this->http->bodies[0], true, 16, JSON_THROW_ON_ERROR);
        self::assertSame('video_url', $body['messages'][0]['content'][1]['type']);
        self::assertSame('media-video', $this->calls->calls[0]->purpose);
    }

    /** spec: brief/network.md#расход-и-стоимость-моделей-соседа — a picture by a model of a peer costs 0 here, its price there is kept apart */
    public function testPeerMediaKeepsTheRemotePrice(): void {
        $models = $this->models();
        $models->useMedia(new class implements \OpenCCK\Infrastructure\Media\RegistryMedia {
            public function owns(string $ref): bool {
                return str_starts_with($ref, 'peer-');
            }

            public function call(string $ref, string $kind, array $args, \Amp\Cancellation $cancellation): array {
                return ['text' => '', 'files' => [['name' => 'a.png', 'type' => 'image/png', 'bytes' => 'PNG']], 'cost' => 0.0, 'remote' => 0.04];
            }
        });

        $drawing = $models->draw('peer-north:openrouter:g/imagen', 'a cat', null, self::call());

        self::assertCount(1, $drawing->images);
        self::assertSame(0.0, $this->calls->calls[0]->costUsd);
        self::assertSame(0.04, $this->calls->calls[0]->remoteUsd);
    }
}
