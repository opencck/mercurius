<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use Amp\Http\Client\HttpClient;
use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Media\MediaPrefs;
use OpenCCK\App\Agent\Tool\Files\MediaTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Infrastructure\Config\MediaSettings;
use OpenCCK\Infrastructure\Media\DocsService;
use OpenCCK\Infrastructure\Media\VoiceprintService;
use OpenCCK\Infrastructure\Media\MediaModels;
use OpenCCK\Infrastructure\Media\VideoService;
use OpenCCK\Infrastructure\Services\ServiceModules;
use OpenCCK\Test\Support\FakeHttpClient;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryLlmCallRepository;
use OpenCCK\Test\Support\InMemoryMediaPrefRepository;

/**
 * The agent asks about details of a file in its sandbox: a question to a picture, the text of speech, a question to a
 * video (by a video model, or by frames and speech), the text of a document from where it stopped; with the model the
 * principles call for, only among the owner's.
 */
final class MediaToolTest extends AsyncTestCase {
    private FakeSandbox $sandbox;
    private FakeHttpClient $http;

    /**
     * @param array<string, string> $env
     * @param array<string, array{int, array<non-empty-string, string>, string}> $responses
     */
    private function tool(array $env, array $responses = [], bool $video = false, bool $docs = false, bool $voices = false, bool $voicesOn = true): MediaTool {
        $this->sandbox = new FakeSandbox();
        $this->http = new FakeHttpClient($responses);
        $settings = MediaSettings::fromEnv($env);
        $client = new HttpClient($this->http, []);
        $models = new MediaModels($client, 'or-key', null, $settings, static fn(string $n): ?string => null, new InMemoryLlmCallRepository());
        $modules = new ServiceModules($client);
        if ($video) {
            $modules->add(VideoService::MODULE, 'http://media-video:8091', 'token-0123456789abcdef');
        }
        if ($docs) {
            $modules->add(DocsService::MODULE, 'http://media-docs:8092', 'token-0123456789abcdef');
        }
        if ($voices) {
            $modules->add(VoiceprintService::MODULE, 'http://voiceprint:8000', 'token-0123456789abcdef');
        }
        $modules->check();
        $known = static fn(int $member): array => [[['id' => 'voice:5', 'vector' => array_fill(0, 192, 0.1)]], ['voice:5' => 'Анна']];
        return new MediaTool($this->sandbox, $models, new MediaPrefs(new InMemoryMediaPrefRepository(), $settings), new VideoService($client, $modules), new DocsService($client, $modules), new VoiceprintService($client, $modules, static fn(): bool => $voicesOn), $known);
    }

    private static function context(string $chat = 'member:1'): ToolContext {
        return new ToolContext(3, 9, new Member(1, MemberType::Human, Role::admin(), null), new NullCancellation(), new MemberPolicy(null, new RunLimits(30, 1000, 900, 120), new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4), true, mcpContext: $chat));
    }

    /** @return array{int, array<non-empty-string, string>, string} */
    private static function chat(string $text): array {
        return [200, [], json_encode(['choices' => [['message' => ['content' => $text]]]], JSON_THROW_ON_ERROR)];
    }

    public function testAQuestionToAPictureWithTheModelThePrinciplesCallFor(): void {
        $tool = $this->tool(['MEDIA_VISION_MODELS' => 'openrouter:z-ai/glm-5.3-flash, openrouter:anthropic/claude-haiku-5.5'], ['https://openrouter.ai/api/v1/chat/completions' => self::chat('Итого: 1200 ₽.')]);
        $this->sandbox->files[1]['inbox/2026-11-17/receipt.jpg'] = 'JPEG';

        $result = $tool->execute(['action' => 'look', 'path' => 'inbox/2026-11-17/receipt.jpg', 'question' => 'Какая сумма в чеке?', 'model' => 'openrouter:anthropic/claude-haiku-5.5'], self::context());

        self::assertFalse($result->isError, $result->content);
        self::assertStringContainsString('Итого: 1200 ₽.', $result->content);
        self::assertStringContainsString('anthropic/claude-haiku-5.5', $this->http->bodies[0], 'the model asked for goes first');
        self::assertStringContainsString('Какая сумма в чеке?', $this->http->bodies[0]);
        self::assertSame(DangerClass::Read, $tool->danger(['action' => 'look']));
        self::assertTrue($tool->untrusted());
    }

    public function testOnlyTheAgentOwnersModels(): void {
        $tool = $this->tool(['MEDIA_VISION_MODELS' => 'openrouter:z-ai/glm-5.3-flash']);
        $this->sandbox->files[1]['a.jpg'] = 'JPEG';

        self::assertTrue($tool->execute(['action' => 'look', 'path' => 'a.jpg', 'question' => '?', 'model' => 'openai:gpt-9'], self::context())->isError);
        self::assertSame([], $this->http->bodies);
    }

    public function testSpeechOfAFile(): void {
        $tool = $this->tool(['MEDIA_SPEECH_MODELS' => 'openrouter:openai/whisper-1'], ['https://openrouter.ai/api/v1/audio/transcriptions' => [200, [], '{"text":"Длинная лекция о котах."}']]);
        $this->sandbox->files[1]['inbox/lecture.mp3'] = 'MP3';

        self::assertStringContainsString('Длинная лекция о котах.', $tool->execute(['action' => 'transcribe', 'path' => 'inbox/lecture.mp3'], self::context())->content);
    }

    public function testSpeechBySpeakersWithAKnownVoiceNamed(): void {
        $heard = ['text' => 'Привет всем. Здравствуй.', 'words' => [
            ['word' => 'Привет', 'start' => 0.1, 'end' => 0.5], ['word' => 'всем.', 'start' => 0.6, 'end' => 0.9],
            ['word' => 'Здравствуй.', 'start' => 1.3, 'end' => 1.9],
        ]];
        $voices = ['duration' => 2.0, 'speakers' => 2, 'segments' => [
            ['start' => 0.0, 'end' => 1.0, 'speaker' => 0, 'id' => 'voice:5', 'score' => 0.8],
            ['start' => 1.2, 'end' => 2.0, 'speaker' => 1],
        ]];
        $tool = $this->tool(['PARAKEET_TOKEN' => 'token-0123456789abcdef', 'MEDIA_SPEECH_MODELS' => 'parakeet:unified-asr-0.6b'], [
            'http://parakeet:8000/v1/audio/transcriptions' => [200, [], json_encode($heard, JSON_THROW_ON_ERROR)],
            'http://voiceprint:8000/health' => [200, [], '{"status":"ok"}'],
            'http://voiceprint:8000/v1/diarize' => [200, [], json_encode($voices, JSON_THROW_ON_ERROR)],
        ], voices: true);
        $this->sandbox->files[1]['inbox/talk.ogg'] = 'OGG';

        $result = $tool->execute(['action' => 'transcribe', 'path' => 'inbox/talk.ogg', 'speakers' => true], self::context());

        self::assertFalse($result->isError, $result->content);
        self::assertStringContainsString("[00:00] Анна: Привет всем.\n[00:01] ", $result->content);
        self::assertStringContainsString(': Здравствуй.', $result->content);
        $toSpeech = array_search('POST http://parakeet:8000/v1/audio/transcriptions', $this->http->requested, true);
        self::assertIsInt($toSpeech);
        self::assertStringContainsString('verbose_json', $this->http->bodies[$toSpeech]);
        $toVoices = array_search('POST http://voiceprint:8000/v1/diarize', $this->http->requested, true);
        self::assertIsInt($toVoices);
        self::assertStringContainsString('"id":"voice:5"', $this->http->bodies[$toVoices], 'the known voices go with the request');

        $inGroup = $tool->execute(['action' => 'transcribe', 'path' => 'inbox/talk.ogg', 'speakers' => true], self::context('group:4'));
        self::assertStringNotContainsString('Анна', $inGroup->content, 'the names a member knows stay out of a group');
        self::assertStringNotContainsString('voice:5', (string) end($this->http->bodies));
    }

    public function testSpeechBySpeakersWithoutTheVoiceprintModuleSaysWhy(): void {
        $tool = $this->tool(['MEDIA_SPEECH_MODELS' => 'openrouter:openai/whisper-1'], ['https://openrouter.ai/api/v1/audio/transcriptions' => [200, [], '{"text":"Апорт!"}']]);
        $this->sandbox->files[1]['a.mp3'] = 'MP3';

        $result = $tool->execute(['action' => 'transcribe', 'path' => 'a.mp3', 'speakers' => true], self::context());

        self::assertFalse($result->isError);
        self::assertStringContainsString('Апорт!', $result->content);
        self::assertStringContainsString('voiceprint', $result->content);
    }

    /** spec: brief/internet.md#сервис-voiceprint-без-настройки — turned off by the owner: the answer says so, not that it is down */
    public function testSpeechBySpeakersWithTheVoicesTurnedOffSaysSo(): void {
        $tool = $this->tool(['MEDIA_SPEECH_MODELS' => 'openrouter:openai/whisper-1'], ['https://openrouter.ai/api/v1/audio/transcriptions' => [200, [], '{"text":"Апорт!"}'], 'http://voiceprint:8000/health' => [200, [], '{"status":"ok"}']], voices: true, voicesOn: false);
        $this->sandbox->files[1]['a.mp3'] = 'MP3';

        $result = $tool->execute(['action' => 'transcribe', 'path' => 'a.mp3', 'speakers' => true], self::context());

        self::assertFalse($result->isError);
        self::assertStringContainsString('Апорт!', $result->content);
        self::assertStringContainsString('MEDIA_SPEAKERS', $result->content);
    }

    public function testAVideoWithoutAVideoModelGoesByFramesAndSpeechOfTheVideoModule(): void {
        $frames = json_encode(['seconds' => 4.0, 'frames' => [base64_encode('F1'), base64_encode('F2')], 'audio' => base64_encode('M4A')], JSON_THROW_ON_ERROR);
        $tool = $this->tool(
            ['MEDIA_VISION_MODELS' => 'openrouter:z-ai/glm-5.3-flash', 'MEDIA_SPEECH_MODELS' => 'openrouter:openai/whisper-1'],
            [
                'https://openrouter.ai/api/v1/chat/completions' => self::chat('Собака бежит за мячом.'),
                'https://openrouter.ai/api/v1/audio/transcriptions' => [200, [], '{"text":"Апорт!"}'],
                'http://media-video:8091/health' => [200, [], '{"status":"ok"}'],
                'http://media-video:8091/frames?count=8' => [200, [], $frames],
            ],
            video: true,
        );
        $this->sandbox->files[1]['inbox/dog.mp4'] = 'MP4';

        $result = $tool->execute(['action' => 'video', 'path' => 'inbox/dog.mp4', 'question' => 'Что на видео?'], self::context());

        self::assertFalse($result->isError, $result->content);
        self::assertStringContainsString('Собака бежит за мячом.', $result->content);
        self::assertStringContainsString('Апорт!', $result->content);
        $toVideo = array_search('POST http://media-video:8091/frames?count=8', $this->http->requested, true);
        self::assertIsInt($toVideo);
        self::assertSame('MP4', $this->http->bodies[$toVideo], 'the video itself goes to the module');
        self::assertSame('Bearer token-0123456789abcdef', $this->http->headers[$toVideo]['authorization'] ?? null);
        $toVision = array_search('POST https://openrouter.ai/api/v1/chat/completions', $this->http->requested, true);
        self::assertIsInt($toVision);
        self::assertSame(2, substr_count($this->http->bodies[$toVision], '"type":"image_url"'), 'the frames go together to the vision model');
        self::assertSame(['fetch 1 inbox/dog.mp4'], $this->sandbox->calls, 'nothing runs in the sandbox, the video is only read');
    }

    /** spec: brief/internet.md#модели-вложений — the refusal names the way on, and the way works */
    public function testAFailedVideoModelSaysToGoByFramesAndAVisionModelDoes(): void {
        $frames = json_encode(['seconds' => 4.0, 'frames' => [base64_encode('F1')], 'audio' => null], JSON_THROW_ON_ERROR);
        $env = ['MEDIA_VISION_MODELS' => 'openrouter:z-ai/glm-5.3-flash', 'MEDIA_VIDEO_MODELS' => 'openrouter:google/gemini-video'];
        $module = ['http://media-video:8091/health' => [200, [], '{"status":"ok"}'], 'http://media-video:8091/frames?count=8' => [200, [], $frames]];

        $tool = $this->tool($env, ['https://openrouter.ai/api/v1/chat/completions' => [400, [], '{"error":{"message":"no such model"}}']] + $module, video: true);
        $this->sandbox->files[1]['dog.mp4'] = 'MP4';
        $refused = $tool->execute(['action' => 'video', 'path' => 'dog.mp4'], self::context());
        self::assertTrue($refused->isError);
        self::assertStringContainsString('no such model', $refused->content);
        self::assertStringContainsString('action=models', $refused->content);

        $tool = $this->tool($env, ['https://openrouter.ai/api/v1/chat/completions' => self::chat('Собака бежит.')] + $module, video: true);
        $this->sandbox->files[1]['dog.mp4'] = 'MP4';
        $seen = $tool->execute(['action' => 'video', 'path' => 'dog.mp4', 'model' => 'openrouter:z-ai/glm-5.3-flash'], self::context());
        self::assertFalse($seen->isError, $seen->content);
        self::assertStringContainsString('Собака бежит.', $seen->content);
        self::assertContains('POST http://media-video:8091/frames?count=8', $this->http->requested);
    }

    /** spec: brief/internet.md#модели-вложений — an error of a model is not what is on the video */
    public function testFramesWithNoAnswerAtAllAreAnErrorAndOneFailedPartIsNamed(): void {
        $frames = json_encode(['seconds' => 4.0, 'frames' => [base64_encode('F1')], 'audio' => base64_encode('M4A')], JSON_THROW_ON_ERROR);
        foreach ([[500, true], [200, false]] as [$speech, $failed]) {
            $tool = $this->tool(
                ['MEDIA_VISION_MODELS' => 'openrouter:z-ai/glm-5.3-flash', 'MEDIA_SPEECH_MODELS' => 'openrouter:openai/whisper-1'],
                [
                    'https://openrouter.ai/api/v1/chat/completions' => [400, [], '{"error":{"message":"bad picture"}}'],
                    'https://openrouter.ai/api/v1/audio/transcriptions' => [$speech, [], '{"text":"Апорт!"}'],
                    'http://media-video:8091/health' => [200, [], '{"status":"ok"}'],
                    'http://media-video:8091/frames?count=8' => [200, [], $frames],
                ],
                video: true,
            );
            $this->sandbox->files[1]['inbox/dog.mp4'] = 'MP4';

            $result = $tool->execute(['action' => 'video', 'path' => 'inbox/dog.mp4', 'question' => 'Что на видео?'], self::context());

            self::assertSame($failed, $result->isError, $result->content);
            self::assertStringContainsString('bad picture', $result->content);
            self::assertStringNotContainsString(explode('%s', \Mercurius\I18n\t('tool.media.frames'))[0], $result->content);
        }
        self::assertStringContainsString('Апорт!', $result->content);
    }

    public function testACutLookTellsTheAgentFirst(): void {
        $cut = json_encode(['choices' => [['message' => ['content' => 'Кот и соб'], 'finish_reason' => 'length']], 'usage' => ['prompt_tokens' => 9, 'completion_tokens' => 4000]], JSON_THROW_ON_ERROR);
        $tool = $this->tool(['MEDIA_VISION_MODELS' => 'openrouter:z-ai/glm-5.3-flash'], ['https://openrouter.ai/api/v1/chat/completions' => [200, [], $cut]]);
        $this->sandbox->files[1]['a.jpg'] = 'JPEG';

        $result = $tool->execute(['action' => 'look', 'path' => 'a.jpg', 'question' => 'Кто?'], self::context());

        self::assertFalse($result->isError);
        self::assertSame(sprintf(\Mercurius\I18n\t('tool.media.cut_note'), 4000), $result->notice);
    }

    public function testWithoutTheVideoModuleTheAgentIsToldHowToTurnItOn(): void {
        $tool = $this->tool(['MEDIA_VISION_MODELS' => 'openrouter:z-ai/glm-5.3-flash']);
        $this->sandbox->files[1]['inbox/dog.mp4'] = 'MP4';

        $result = $tool->execute(['action' => 'video', 'path' => 'inbox/dog.mp4', 'question' => 'Что на видео?'], self::context());

        self::assertTrue($result->isError);
        self::assertStringContainsString('media-video', $result->content);
    }

    public function testTheTextOfADocumentFromWhereItStopped(): void {
        $tool = $this->tool(['MEDIA_TEXT_LIMIT' => '1000']);
        $this->sandbox->files[1]['inbox/long.txt'] = str_repeat('а', 1500) . 'КОНЕЦ';

        $result = $tool->execute(['action' => 'extract', 'path' => 'inbox/long.txt', 'offset' => 1000], self::context());

        self::assertStringContainsString('КОНЕЦ', $result->content);
        self::assertStringNotContainsString(str_repeat('а', 600), $result->content, 'from the offset on');
    }

    public function testAnOfficeDocumentFromWhereItStoppedByTheDocsModule(): void {
        $tool = $this->tool([], [
            'http://media-docs:8092/health' => [200, [], '{"status":"ok"}'],
            'http://media-docs:8092/extract?name=report.docx&limit=20010' => [200, [], json_encode(['text' => str_repeat('а', 10) . 'Вторая часть'], JSON_THROW_ON_ERROR)],
        ], docs: true);
        $this->sandbox->files[1]['inbox/report.docx'] = 'PK';

        $result = $tool->execute(['action' => 'extract', 'path' => 'inbox/report.docx', 'offset' => 10], self::context());

        self::assertFalse($result->isError, $result->content);
        self::assertStringStartsWith('Вторая часть', $result->content);
    }

    public function testAnOfficeDocumentWithoutTheDocsModule(): void {
        $tool = $this->tool([]);
        $this->sandbox->files[1]['inbox/report.docx'] = 'PK';

        $result = $tool->execute(['action' => 'extract', 'path' => 'inbox/report.docx'], self::context());

        self::assertTrue($result->isError);
        self::assertStringContainsString('media-docs', $result->content);
    }

    public function testTheModelsAndPrinciples(): void {
        $tool = $this->tool(['MEDIA_VISION_MODELS' => 'openrouter:z-ai/glm-5.3-flash', 'MEDIA_VISION_RULES' => 'чеки — haiku']);

        $result = $tool->execute(['action' => 'models'], self::context());

        self::assertStringContainsString('openrouter:z-ai/glm-5.3-flash', $result->content);
        self::assertStringContainsString('чеки — haiku', $result->content);
    }
}
