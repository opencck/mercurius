<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use Amp\Http\Client\HttpClient;
use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Tool\Files\VideoEditTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\Domain\Agent\ParticipantPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberKind;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Infrastructure\Media\VideoService;
use OpenCCK\Infrastructure\Services\ServiceModules;
use OpenCCK\Test\Support\FakeHttpClient;
use OpenCCK\Test\Support\FakeSandbox;

/**
 * The agent edits clips of its sandbox into one video: the paths of the description become the numbered files of the
 * module, the result goes back into the sandbox.
 */
final class VideoEditToolTest extends AsyncTestCase {
    private FakeSandbox $sandbox;
    private FakeHttpClient $http;

    /** @param array<string, array{int, array<non-empty-string, string>, string}> $responses */
    private function tool(array $responses = [], bool $module = true): VideoEditTool {
        $this->sandbox = new FakeSandbox();
        $this->http = new FakeHttpClient($responses + ['http://media-video:8091/health' => [200, [], '{"status":"ok"}']]);
        $client = new HttpClient($this->http, []);
        $modules = new ServiceModules($client);
        if ($module) {
            $modules->add(VideoService::MODULE, 'http://media-video:8091', 'token-0123456789abcdef');
        }
        $modules->check();
        $this->forget();
        return new VideoEditTool($this->sandbox, new VideoService($client, $modules), 50_000_000);
    }

    private function saved(string $path): ?string {
        return $this->sandbox->files[1][$path] ?? null;
    }

    /** the health check of the module is not what a test looks at */
    private function forget(): void {
        $this->http->requested = [];
        $this->http->headers = [];
        $this->http->bodies = [];
    }

    private static function context(): ToolContext {
        return new ToolContext(3, 9, new Member(1, MemberKind::Human, Role::admin(), null), new NullCancellation(), new ParticipantPolicy(null, new RunLimits(30, 1000, 900, 120), new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4), true));
    }

    public function testClipsOfTheSandboxBecomeOneVideoInIt(): void {
        $tool = $this->tool(['http://media-video:8091/edit' => [200, ['content-type' => 'video/mp4', 'x-media-seconds' => '14.5', 'x-media-width' => '1080', 'x-media-height' => '1920'], 'MP4-BYTES']]);
        $this->sandbox->files[1]['clips/a.mp4'] = 'AAA';
        $this->sandbox->files[1]['clips/b.mov'] = 'BBB';
        $this->sandbox->files[1]['music.mp3'] = 'MMM';

        $result = $tool->execute([
            'clips' => [['file' => 'clips/a.mp4', 'end' => 5], ['file' => 'clips/b.mov'], ['file' => 'clips/a.mp4', 'start' => 6]],
            'transition' => ['type' => 'fade', 'seconds' => 0.5],
            'size' => ['width' => 1080, 'height' => 1920],
            'audio' => [['file' => 'music.mp3', 'volume' => 0.3, 'loop' => true]],
            'texts' => [['text' => 'Агент Смит', 'end' => 3]],
            'crf' => 22,
            'output' => 'video/final.mp4',
        ], self::context());

        self::assertFalse($result->isError, $result->content);
        self::assertSame('MP4-BYTES', $this->saved('video/final.mp4'));
        self::assertStringContainsString('video/final.mp4', $result->content);
        self::assertStringContainsString('14.5', $result->content);
        self::assertStringContainsString('1080x1920', $result->content);
        self::assertSame(['POST http://media-video:8091/edit'], $this->http->requested);
        $body = $this->http->bodies[0];
        self::assertStringContainsString('multipart/form-data', $this->http->headers[0]['content-type'] ?? '');
        self::assertStringContainsString('Bearer token-0123456789abcdef', $this->http->headers[0]['authorization'] ?? '');
        // the same file twice is sent once; the paths become numbers in the order of first use
        self::assertSame(3, substr_count($body, 'name="file'));
        self::assertStringContainsString('"clips":[{"file":0,"end":5},{"file":1},{"file":0,"start":6}]', $body);
        self::assertStringContainsString('"audio":[{"file":2,"volume":0.3,"loop":true}]', $body);
        self::assertStringContainsString('"output":{"crf":22}', $body);
        self::assertStringContainsString('Агент Смит', $body);
        self::assertStringNotContainsString('music.mp3', $body, 'paths of the sandbox stay in the app');
        self::assertMatchesRegularExpression('~name="file1"[^\r]*\r\n(?:[^\r]+\r\n)*\r\nBBB~', $body);
    }

    /**
     * spec: services/media-video/BRIEF.md#монтаж — fonts of the sandbox go to the module as numbered files of the edit,
     * the look of the cues as it is
     */
    public function testFontsOfTheSandboxGoWithTheSubtitles(): void {
        $tool = $this->tool(['http://media-video:8091/edit' => [200, ['content-type' => 'video/mp4', 'x-media-seconds' => '5', 'x-media-width' => '1080', 'x-media-height' => '1920'], 'MP4']]);
        $this->sandbox->files[1]['a.mp4'] = 'AAA';
        $this->sandbox->files[1]['subs.ass'] = '[Script Info]';
        $this->sandbox->files[1]['.fonts/Baloo2.ttf'] = 'TTF';

        $result = $tool->execute([
            'clips' => [['file' => 'a.mp4']],
            'subtitles' => ['file' => 'subs.ass', 'fonts' => ['.fonts/Baloo2.ttf'], 'font' => 'Baloo 2', 'border' => 5, 'border_color' => '#3A2A20', 'shadow' => 2, 'bold' => true],
            'output' => 'video/s.mp4',
        ], self::context());

        self::assertFalse($result->isError, $result->content);
        $body = $this->http->bodies[0];
        self::assertSame(3, substr_count($body, 'name="file'));
        self::assertStringContainsString('"subtitles":{"file":1,"fonts":[2],"font":"Baloo 2","border":5,"border_color":"#3A2A20","shadow":2,"bold":true}', $body);
        self::assertMatchesRegularExpression('~name="file2"[^\r]*\r\n(?:[^\r]+\r\n)*\r\nTTF~', $body);
    }

    public function testTheModuleNamesWhatIsWrongInTheDescription(): void {
        $tool = $this->tool(['http://media-video:8091/edit' => [400, ['content-type' => 'application/json'], '{"error":"clips[0].speed is a number from 0.25 to 4"}']]);
        $this->sandbox->files[1]['a.mp4'] = 'AAA';

        $result = $tool->execute(['clips' => [['file' => 'a.mp4', 'speed' => 9]]], self::context());

        self::assertTrue($result->isError);
        self::assertStringContainsString('clips[0].speed', $result->content);
        self::assertSame(['a.mp4'], array_keys($this->sandbox->files[1]), 'nothing is saved');
    }

    public function testWrongRequestsAreRefusedBeforeTheModule(): void {
        $tool = $this->tool();
        $this->sandbox->files[1]['a.mp4'] = 'AAA';
        $many = [];
        for ($i = 0; $i < 17; $i++) {
            $this->sandbox->files[1]["c$i.mp4"] = 'X';
            $many[] = ['file' => "c$i.mp4"];
        }
        $cases = [
            'no clips' => ['clips' => []],
            'a file not a path' => ['clips' => [['file' => 3]]],
            'output not mp4' => ['clips' => [['file' => 'a.mp4']], 'output' => 'out.avi'],
            'more than 16 files' => ['clips' => $many],
            'missing file' => ['clips' => [['file' => 'none.mp4']]],
        ];
        foreach ($cases as $case => $args) {
            self::assertTrue($tool->execute($args, self::context())->isError, $case);
        }
        self::assertStringContainsString('audio[1]', $tool->execute(['clips' => [['file' => 'a.mp4']], 'audio' => [['file' => 'a.mp4'], ['volume' => 1]]], self::context())->content, 'the field is named');
        self::assertSame([], $this->http->requested);
    }

    public function testFilesOverTheLimitOfTheModuleAreNotSent(): void {
        $this->sandbox = new FakeSandbox();
        $client = new HttpClient($this->http = new FakeHttpClient(['http://media-video:8091/health' => [200, [], '{"status":"ok"}']]), []);
        $modules = new ServiceModules($client);
        $modules->add(VideoService::MODULE, 'http://media-video:8091', 'token-0123456789abcdef');
        $modules->check();
        $this->forget();
        $tool = new VideoEditTool($this->sandbox, new VideoService($client, $modules), 5);
        $this->sandbox->files[1]['a.mp4'] = 'AAAA';
        $this->sandbox->files[1]['b.mp4'] = 'BBBB';

        $result = $tool->execute(['clips' => [['file' => 'a.mp4'], ['file' => 'b.mp4']]], self::context());

        self::assertTrue($result->isError);
        self::assertSame([], $this->http->requested);
    }

    public function testProbeTellsWhatAFileIs(): void {
        $tool = $this->tool(['http://media-video:8091/probe' => [200, ['content-type' => 'application/json'], '{"seconds":12.48,"width":720,"height":1280,"fps":29.97,"video":"h264","audio":null,"bytes":3}']]);
        $this->sandbox->files[1]['a.mp4'] = 'AAA';

        $result = $tool->execute(['action' => 'probe', 'path' => 'a.mp4'], self::context());

        self::assertFalse($result->isError, $result->content);
        self::assertStringContainsString('12.48', $result->content);
        self::assertStringContainsString('720x1280', $result->content);
        self::assertStringContainsString('h264', $result->content);
        self::assertSame('AAA', $this->http->bodies[0]);
    }

    public function testOfferedOnlyWhileTheModuleRuns(): void {
        self::assertTrue($this->tool()->available());
        self::assertFalse($this->tool([], false)->available());
    }
}
