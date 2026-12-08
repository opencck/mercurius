<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer\Models;

use Amp\Cancellation;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use Mercurius\Peer\A2a;
use Mercurius\Peer\Models\ModelCallError;
use OpenCCK\App\Agent\Model\ProviderRegistry;
use OpenCCK\App\Peer\Models\CallFiles;
use OpenCCK\App\Peer\Models\MediaRunner;
use OpenCCK\App\Peer\Models\ModelCalls;
use OpenCCK\App\Peer\Models\ModelLedger;
use OpenCCK\App\Peer\Models\ModelShares;
use OpenCCK\App\Peer\Models\PeerModelServer;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Infrastructure\Llm\ProviderRouter;
use OpenCCK\Test\Support\GatedLlm;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryModelStores;
use OpenCCK\Test\Support\InMemoryPeerModelShares;

use function Amp\delay;

/**
 * The giving side of the models of media: a picture, speech, a video, reading a picture, a video or a sound for a
 * neighbour. The files go by references both ways; a video from a description is a long call.
 *
 * spec: brief/network.md#виды-моделей-и-файлы-соседа
 */
final class PeerModelMediaTest extends AsyncTestCase {
    private const ME = 'SHA256:' . 'aa00aa00aa00aa00aa00aa00aa00aa00aa00aa00aa00aa00aa00aa00aa00aa00';
    private ModelShares $shares;
    private PeerModelServer $server;
    private CallFiles $files;
    private string $root;
    private Member $north;
    private Member $east;
    /** @var list<array{string, string, array<string, mixed>}> */
    private array $runs = [];
    /** @var ?DeferredFuture<null> holds a film until released */
    private ?DeferredFuture $gate = null;
    private ?\Throwable $fails = null;
    /** @var list<array{int, string, array<string, mixed>}> */
    private array $told = [];

    protected function setUp(): void {
        parent::setUp();
        $this->setTimeout(10);
        $this->root = sys_get_temp_dir() . '/peer-media-' . bin2hex(random_bytes(4));
        $store = new InMemoryPeerModelShares();
        $catalog = new InMemoryModelStores();
        $members = new InMemoryMemberRepository();
        $members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->north = $members->createAgent('north', Role::of('guests'));
        $this->east = $members->createAgent('east', Role::of('guests'));
        $catalog->replace('openrouter', [
            new ModelInfo('a/opus', 'Opus', 200000, 0.000003, 0.000015, ['text'], ['text'], ['tools'], 4000),
            new ModelInfo('g/imagen', 'Imagen', null, 0.000001, 0.0, ['text'], ['image']),
            new ModelInfo('g/veo', 'Veo', null, 0.000001, 0.0, ['text', 'image'], ['video']),
            new ModelInfo('g/tts', 'Speaker', null, 0.000001, 0.0, ['text'], ['speech']),
            new ModelInfo('g/whisper', 'Whisper', null, 0.000001, 0.0, ['audio'], ['transcription']),
            new ModelInfo('g/eye', 'Eye', 100000, 0.000001, 0.000002, ['text', 'image', 'video'], ['text']),
        ]);
        $this->shares = new ModelShares($store, $catalog, static fn(): array => ['openrouter'], new ProviderRegistry(), $members);
        $ledger = new ModelLedger($store, $this->shares);
        $this->server = new PeerModelServer($this->shares, $ledger, new ModelCalls(), new ProviderRouter(['openrouter' => new GatedLlm()]), $store, self::ME,
            tell: function (int $member, string $method, array $params): void {
                $this->told[] = [$member, $method, $params];
            });
        $this->files = new CallFiles($this->root, static fn(): int => 10_000_000);
        $this->server->useFiles($this->files);
        $this->server->useMedia($this->runner());
        $this->shares->give($this->north->id, null, 'openrouter', 1);
    }

    protected function tearDown(): void {
        foreach (self::glob($this->root . '/*/*') as $file) {
            unlink($file);
        }
        foreach (self::glob($this->root . '/*') as $dir) {
            rmdir($dir);
        }
        if (is_dir($this->root)) {
            rmdir($this->root);
        }
        parent::tearDown();
    }

    private function runner(): MediaRunner {
        $test = $this;
        return new class($test) implements MediaRunner {
            public function __construct(private readonly PeerModelMediaTest $test) {}

            public function run(string $kind, string $ref, array $args, Cancellation $cancellation): array {
                return $this->test->ran($kind, $ref, $args, $cancellation);
            }
        };
    }

    /**
     * What the fake provider does: it keeps what it was asked, waits at the gate for a film, answers by kind.
     *
     * @param array<string, mixed> $args
     * @return array{text: ?string, files: list<array{name: string, type: string, bytes: string}>, usd: ?float, input?: int, output?: int}
     */
    public function ran(string $kind, string $ref, array $args, Cancellation $cancellation): array {
        $this->runs[] = [$kind, $ref, $args];
        if ($this->fails !== null) {
            throw $this->fails;
        }
        if ($kind === 'film' && $this->gate !== null) {
            $this->gate->getFuture()->await($cancellation);
        }
        return match ($kind) {
            'image' => ['text' => null, 'files' => [['name' => 'image.png', 'type' => 'image/png', 'bytes' => 'PNG']], 'usd' => 0.04],
            'voice' => ['text' => null, 'files' => [['name' => 'speech.ogg', 'type' => 'audio/ogg', 'bytes' => 'OGG']], 'usd' => 0.01],
            'film' => ['text' => null, 'files' => [['name' => 'video.mp4', 'type' => 'video/mp4', 'bytes' => 'MP4']], 'usd' => 0.5],
            default => ['text' => 'seen ' . implode(',', array_map(static fn(array $f): string => $f['bytes'], self::filesOf($args))), 'files' => [], 'usd' => 0.002, 'input' => 40, 'output' => 10],
        };
    }

    /**
     * @param array<string, mixed> $args
     * @return list<array{name: string, mime: string, bytes: string}>
     */
    private static function filesOf(array $args): array {
        /** @var list<array{name: string, mime: string, bytes: string}> $files */
        $files = $args['files'] ?? [];
        return $files;
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private static function call(string $key, string $model, string $kind, array $request): array {
        return ['call' => $key, 'model' => $model, 'kind' => $kind, 'stream' => false, 'path' => [], 'request' => $request];
    }

    /**
     * @param array<array-key, mixed> $result
     * @return array{file: string, name: string, mime: string, size: int}
     */
    private static function firstFile(array $result): array {
        $files = $result['files'] ?? null;
        self::assertIsArray($files);
        $file = $files[0] ?? null;
        self::assertIsArray($file);
        self::assertIsString($file['file'] ?? null);
        /** @var array{file: string, name: string, mime: string, size: int} $file */
        return $file;
    }

    private function bytesOf(Member $agentOwner, string $ref): string {
        self::assertStringStartsWith(A2a::SCHEME, $ref);
        $file = $this->files->file($agentOwner->id, substr($ref, strlen(A2a::SCHEME)));
        self::assertNotNull($file);
        return (string) file_get_contents($file['path']);
    }

    private function refused(?string $reason, \Closure $call): ModelCallError {
        try {
            $call();
        } catch (ModelCallError $e) {
            self::assertSame($reason, $e->reason, $e->getMessage());
            return $e;
        }
        self::fail('expected ' . ($reason ?? 'an error'));
    }

    public function testTextCallTakesAFewFilesOnly(): void {
        // one file named many times must not be read into memory many times: the files of a request are bounded by
        // their number and their sum, before the limit and the provider
        $id = $this->files->keep($this->north->id, 'a.png', 'image/png', 'IMG');
        $part = ['kind' => 'image', 'mime' => 'image/png', 'file' => A2a::SCHEME . $id];
        $many = ['messages' => [['role' => 'user', 'content' => 'look', 'media' => array_fill(0, 17, $part)]], 'session' => 's1'];
        $this->refused('too_large', fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1', 'openrouter:a/opus', 'chat', $many)));

        $spread = ['messages' => array_fill(0, 17, ['role' => 'user', 'content' => 'look', 'media' => [$part]]), 'session' => 's1'];
        $this->refused('too_large', fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k2', 'openrouter:a/opus', 'chat', $spread)));
    }

    public function testFilesOnlyFromAMemberGivenSomething(): void {
        // spec: brief/network.md#виды-моделей-и-файлы-соседа — an admitted agent without grants has no use for the disk here
        $part = ['n' => 0, 'last' => true, 'raw' => base64_encode('IMG'), 'name' => 'a.png', 'mime' => 'image/png', 'size' => 3];
        $this->refused('no_grant', fn() => $this->server->handle($this->east, A2a::PUT_FILE_PART, $part));
        self::assertFalse($this->server->mayPut($this->east));
        self::assertTrue($this->server->mayPut($this->north));
    }

    public function testImageGivesAFileByReference(): void {
        $result = $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1', 'openrouter:g/imagen', 'image', ['prompt' => 'a cat', 'aspect_ratio' => '16:9']));

        self::assertSame([['image', 'openrouter:g/imagen', ['prompt' => 'a cat', 'aspect_ratio' => '16:9']]], $this->runs);
        $file = self::firstFile($result);
        self::assertSame('PNG', $this->bytesOf($this->north, $file['file']), 'the result waits at the giver for the receiver');
        self::assertSame('image/png', $file['mime']);
        self::assertSame(0.04, $result['usd']);
        self::assertSame('key', $result['paid']);
        $usage = $this->server->handle($this->north, A2a::MODEL_USAGE, ['period' => 'day']);
        self::assertStringContainsString('0.04', (string) json_encode($usage), 'the price of the call is in the account');
    }

    public function testVoiceGivesSpeech(): void {
        $result = $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1', 'openrouter:g/tts', 'voice', ['text' => 'hello', 'voice' => 'alloy', 'instructions' => 'calm']));
        self::assertSame(['text' => 'hello', 'voice' => 'alloy', 'instructions' => 'calm'], $this->runs[0][2]);
        self::assertSame('OGG', $this->bytesOf($this->north, self::firstFile($result)['file']));
    }

    public function testVisionReadsTheFilesSentAhead(): void {
        $id = $this->files->keep($this->north->id, 'a.png', 'image/png', 'IMG');
        $result = $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1', 'openrouter:g/eye', 'vision', ['question' => 'what is it', 'files' => [['file' => A2a::SCHEME . $id, 'name' => 'a.png', 'mime' => 'image/png']]]));
        self::assertSame('seen IMG', $result['text']);
        self::assertSame('what is it', $this->runs[0][2]['question'] ?? null);
        self::assertSame([], $result['files']);
        // spec: brief/network.md#расход-и-стоимость-моделей-соседа — the tokens of a reading count against the limit too
        self::assertSame(['input' => 40, 'output' => 10], $result['usage']);
        $usage = (string) json_encode($this->server->handle($this->north, A2a::MODEL_USAGE, ['period' => 'day']));
        self::assertStringContainsString('"tokens":50', $usage, 'the tokens of the call are in the account');
    }

    public function testSpeechAndVideoReadTheirFile(): void {
        $audio = $this->files->keep($this->north->id, 'v.ogg', 'audio/ogg', 'VOICE');
        $video = $this->files->keep($this->north->id, 'c.mp4', 'video/mp4', 'CLIP');
        $heard = $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1', 'openrouter:g/whisper', 'speech', ['files' => [['file' => A2a::SCHEME . $audio]]]));
        $seen = $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k2', 'openrouter:g/eye', 'video', ['question' => 'who', 'files' => [['file' => A2a::SCHEME . $video]]]));
        self::assertSame('seen VOICE', $heard['text']);
        self::assertSame('seen CLIP', $seen['text']);
        self::assertSame('audio/ogg', self::filesOf($this->runs[0][2])[0]['mime'], 'the type is the one the file came with');
    }

    public function testFileOfAnotherIsNotRead(): void {
        $theirs = $this->files->keep($this->east->id, 'a.png', 'image/png', 'IMG');
        $this->refused('gone', fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1', 'openrouter:g/eye', 'vision', ['question' => 'q', 'files' => [['file' => A2a::SCHEME . $theirs]]])));
        self::assertSame([], $this->runs, 'the provider is not called');
    }

    public function testKindMustMatchTheModel(): void {
        $this->refused('no_grant', fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1', 'openrouter:a/opus', 'image', ['prompt' => 'a cat'])));
        self::assertSame([], $this->runs);
    }

    public function testFailureHidesTheWordsOfTheProvider(): void {
        $this->fails = new \DomainException('HTTP 429: quota of secret-model-x exceeded');
        $e = $this->refused(null, fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1', 'openrouter:g/imagen', 'image', ['prompt' => 'a cat'])));
        self::assertStringNotContainsString('secret-model-x', $e->getMessage());
        $usage = (string) json_encode($this->server->handle($this->north, A2a::MODEL_USAGE, ['period' => 'day']));
        self::assertStringNotContainsString('0.04', $usage, 'a failed call costs nothing');
    }

    public function testFilmIsLongCall(): void {
        $this->gate = new DeferredFuture();
        $params = self::call('f1', 'openrouter:g/veo', 'film', ['prompt' => 'a wave', 'aspect_ratio' => '16:9', 'duration' => 5, 'resolution' => '720p']);
        $started = $this->server->handle($this->north, A2a::CALL_MODEL, $params);
        self::assertSame('working', $started['state'], 'CallModel answers at once');
        self::assertSame('working', $this->server->handle($this->north, A2a::GET_MODEL_CALL, ['call' => 'f1'])['state']);
        delay(0.01);
        self::assertSame(['prompt' => 'a wave', 'aspect_ratio' => '16:9', 'duration' => 5, 'resolution' => '720p'], $this->runs[0][2]);

        $this->gate->complete();
        delay(0.05);

        $done = $this->server->handle($this->north, A2a::GET_MODEL_CALL, ['call' => 'f1']);
        self::assertSame('done', $done['state']);
        self::assertSame('MP4', $this->bytesOf($this->north, self::firstFile($done)['file']));
        self::assertSame([[$this->north->id, A2a::MODEL_CALL_UPDATE, ['call' => 'f1', 'state' => 'done']]], $this->told, 'the receiver is told the call ended');
    }

    public function testFilmRepeatDoesNotStartSecond(): void {
        $this->gate = new DeferredFuture();
        $params = self::call('f1', 'openrouter:g/veo', 'film', ['prompt' => 'a wave']);
        $this->server->handle($this->north, A2a::CALL_MODEL, $params);
        $again = $this->server->handle($this->north, A2a::CALL_MODEL, $params);
        self::assertSame('working', $again['state']);
        $this->gate->complete();
        delay(0.05);
        $after = $this->server->handle($this->north, A2a::CALL_MODEL, $params);
        self::assertSame('done', $after['state']);
        self::assertCount(1, $this->runs, 'one video for one key');
    }

    public function testFilmOutlivesTheConnection(): void {
        $this->gate = new DeferredFuture();
        $gone = new DeferredCancellation();
        $this->server->handle($this->north, A2a::CALL_MODEL, self::call('f1', 'openrouter:g/veo', 'film', ['prompt' => 'a wave']), null, $gone->getCancellation());
        $gone->cancel();
        $this->gate->complete();
        delay(0.05);
        self::assertSame('done', $this->server->handle($this->north, A2a::GET_MODEL_CALL, ['call' => 'f1'])['state'], 'the receiver asks again after it reconnects');
    }

    public function testFilmFailureIsTold(): void {
        $this->fails = new \DomainException('no');
        $this->server->handle($this->north, A2a::CALL_MODEL, self::call('f1', 'openrouter:g/veo', 'film', ['prompt' => 'a wave']));
        delay(0.05);
        $this->refused(null, fn() => $this->server->handle($this->north, A2a::GET_MODEL_CALL, ['call' => 'f1']));
        self::assertSame('failed', $this->told[0][2]['state'] ?? null);
    }

    /** @return list<string> */
    private static function glob(string $pattern): array {
        $found = glob($pattern);
        return $found === false ? [] : $found;
    }
}
