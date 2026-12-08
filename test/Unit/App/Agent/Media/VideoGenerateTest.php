<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Media;

use Amp\Http\Client\HttpClient;
use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Tool\Files\MediaMakeTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\Domain\Agent\DangerClass;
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
 * A video by a model of the film category: Wan and the others of OpenRouter, Wan of Alibaba Model Studio directly;
 * the picture to start from is a file of the sandbox, the file of the video goes back into it, the call is in the spend.
 *
 * spec: brief/models.md#генерация-видео
 */
final class VideoGenerateTest extends AsyncTestCase {
    private const ALIBABA = 'https://ws-abcdefgh12.ap-southeast-1.maas.aliyuncs.com';

    private static function context(): ToolContext {
        return new ToolContext(3, 9, new Member(1, MemberType::Human, Role::admin(), null), new NullCancellation(), new ParticipantPolicy(null, new RunLimits(30, 1000, 900, 120), new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4), true));
    }

    /** @param list<string> $film */
    private static function settings(array $film): MediaSettings {
        $settings = MediaSettings::fromEnv([]);
        $settings->follow(static fn(string $kind): array => ['film' => $film, 'voice' => ['openrouter:a/b']][$kind] ?? []);
        return $settings;
    }

    public function testTheCategoryTakesOpenRouterAndAlibaba(): void {
        $settings = self::settings(['openrouter:alibaba/wan-3.0', 'alibaba:wan3.0-video', 'google/veo-3.1', 'groq:x', 'mcp-gem:omni']);

        self::assertSame(['openrouter:alibaba/wan-3.0', 'alibaba:wan3.0-video', 'google/veo-3.1', 'mcp-gem:omni'], $settings->models('film'));
    }

    public function testAVideoOfOpenRouterIsSavedWithItsCost(): void {
        $http = new FakeHttpClient([
            'https://openrouter.ai/api/v1/videos/models' => [200, [], '{"data":[{"id":"alibaba/wan-3.0","supported_durations":[2,5,10],"supported_resolutions":["480p","720p"],"supported_aspect_ratios":["16:9","9:16"],"supported_frame_images":["first_frame"],"generate_audio":true}]}'],
            'https://openrouter.ai/api/v1/videos' => [202, [], '{"id":"gen-vid-1","status":"pending"}'],
            'https://openrouter.ai/api/v1/videos/gen-vid-1' => [200, [], '{"id":"gen-vid-1","status":"completed","usage":{"cost":0.25}}'],
            'https://openrouter.ai/api/v1/videos/gen-vid-1/content' => [200, ['content-type' => 'video/mp4'], 'MP4'],
        ]);
        $spend = new InMemoryLlmCallRepository();
        $settings = self::settings(['openrouter:alibaba/wan-3.0']);
        $media = new MediaModels(new HttpClient($http, []), 'sk-or', null, $settings, static fn(string $n): ?string => null, $spend, videoPollEvery: 0.0);
        $sandbox = new FakeSandbox();
        $sandbox->put(1, new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4),'images/cat.png', 'PNG', new NullCancellation());
        $film = new MediaMakeTool($sandbox, $media, $settings, 'film');

        $made = $film->execute(['prompt' => 'кот бежит', 'name' => 'cat', 'duration' => 5, 'resolution' => '480p', 'image' => 'images/cat.png'], self::context());

        self::assertFalse($made->isError, $made->content);
        self::assertSame('MP4', $sandbox->files[1]['video/cat.mp4'] ?? null);
        $submit = $http->bodies[1] ?? '';
        self::assertStringContainsString('"duration":5', $submit);
        self::assertStringContainsString('"resolution":"480p"', $submit);
        self::assertStringContainsString('data:image/png;base64,' . base64_encode('PNG'), str_replace('\/', '/', $submit), 'the picture of the sandbox is the first frame');
        self::assertSame(['openrouter:alibaba/wan-3.0', 'media-film', 0.25], [$spend->calls[0]->model ?? null, $spend->calls[0]->purpose ?? null, $spend->calls[0]->costUsd ?? null]);
        self::assertSame(DangerClass::Irreversible, $film->danger([]), 'a video costs money: the owner confirms it');
        self::assertInstanceOf(\OpenCCK\App\Agent\Tool\LongRunning::class, $film, 'a video takes minutes: not the limit of one command');
        self::assertSame(900, $film->timeout());
        self::assertStringContainsString('"duration"', json_encode($film->definition()->parameters, JSON_THROW_ON_ERROR));
    }

    public function testAVideoOfAlibabaGoesToTheAddressOfItsKey(): void {
        $http = new FakeHttpClient([
            self::ALIBABA . '/api/v1/services/aigc/video-generation/video-synthesis' => [200, [], '{"output":{"task_status":"PENDING","task_id":"t-1"}}'],
            self::ALIBABA . '/api/v1/tasks/t-1' => [200, [], '{"output":{"task_status":"SUCCEEDED","task_id":"t-1","video_url":"https://dashscope-result-sgp.oss-ap-southeast-1.aliyuncs.com/v.mp4"},"usage":{"output_video_duration":5,"SR":720}}'],
            'https://dashscope-result-sgp.oss-ap-southeast-1.aliyuncs.com/v.mp4' => [200, ['content-type' => 'video/mp4'], 'WAN'],
        ]);
        $settings = self::settings(['alibaba:wan3.0-video']);
        $media = new MediaModels(new HttpClient($http, []), null, null, $settings, static fn(string $n): ?string => null, new InMemoryLlmCallRepository(),
            alibaba: static fn(): array => ['key' => 'sk-ali', 'url' => self::ALIBABA . '/compatible-mode/v1'], videoPollEvery: 0.0);
        $sandbox = new FakeSandbox();
        $before = glob(sys_get_temp_dir() . '/video-*');

        $made = (new MediaMakeTool($sandbox, $media, $settings, 'film'))->execute(['prompt' => 'дождь над морем', 'name' => 'rain'], self::context());

        self::assertFalse($made->isError, $made->content);
        self::assertSame('WAN', $sandbox->files[1]['video/rain.mp4'] ?? null);
        // spec: packages/llm/BRIEF.md#видео — a big video goes through a file on the disk, not through memory
        self::assertStringStartsWith('putfrom ', array_values(array_filter($sandbox->calls, static fn(string $l): bool => str_contains($l, 'video/rain.mp4')))[0] ?? '');
        self::assertSame($before, glob(sys_get_temp_dir() . '/video-*'), 'the file on the disk is removed');
        self::assertStringContainsString('3', $made->content, 'the size is said');
        self::assertSame('Bearer sk-ali', $http->headers[0]['authorization'] ?? null);
        self::assertArrayNotHasKey('authorization', $http->headers[2] ?? [], 'the key does not go to the link of the file');
        self::assertStringContainsString('"model":"wan3.0-video"', $http->bodies[0] ?? '');
    }

    public function testWithoutTheKeyOfItsProviderAModelSaysWhichSettingIsMissing(): void {
        $settings = self::settings(['alibaba:wan3.0-video', 'openrouter:alibaba/wan-3.0']);
        $media = new MediaModels(new HttpClient(new FakeHttpClient([]), []), null, null, $settings, static fn(string $n): ?string => null, new InMemoryLlmCallRepository(), videoPollEvery: 0.0);

        $made = (new MediaMakeTool(new FakeSandbox(), $media, $settings, 'film'))->execute(['prompt' => 'x'], self::context());

        self::assertTrue($made->isError);
        self::assertStringContainsString('DASHSCOPE_API_KEY', $made->content);
        self::assertStringContainsString('OPENROUTER_API_KEY', $made->content);
    }
}
