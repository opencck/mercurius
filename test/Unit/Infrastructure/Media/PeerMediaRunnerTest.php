<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Media;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Infrastructure\Config\MediaSettings;
use OpenCCK\Infrastructure\Media\MediaModels;
use OpenCCK\Infrastructure\Media\PeerMediaRunner;
use OpenCCK\Infrastructure\Media\RegistryMedia;
use OpenCCK\Test\Support\FakeHttpClient;
use OpenCCK\Test\Support\InMemoryLlmCallRepository;

/**
 * The models of media of this agent called for a neighbour: each kind by the method its own tool calls, the price of
 * the call taken from what the call recorded.
 *
 * spec: brief/network.md#виды-моделей-и-файлы-соседа
 */
final class PeerMediaRunnerTest extends AsyncTestCase {
    /** @var list<array{string, string, array<string, mixed>}> */
    private array $asked = [];
    private InMemoryLlmCallRepository $calls;
    private PeerMediaRunner $runner;

    protected function setUp(): void {
        parent::setUp();
        $this->calls = new InMemoryLlmCallRepository();
        $models = new MediaModels(new HttpClient(new FakeHttpClient([]), []), null, null, MediaSettings::fromEnv([]), static fn(string $n): ?string => null, $this->calls);
        $test = $this;
        $models->useMedia(new class($test) implements RegistryMedia {
            public function __construct(private readonly PeerMediaRunnerTest $test) {}

            public function owns(string $ref): bool {
                return str_starts_with($ref, 'mcp-x:');
            }

            public function call(string $ref, string $kind, array $args, Cancellation $cancellation): array {
                return $this->test->asked($ref, $kind, $args);
            }
        });
        $this->runner = new PeerMediaRunner($models);
    }

    /**
     * @param array<string, mixed> $args
     * @return array{text: string, files: list<array{name: string, type: string, bytes: string}>, cost: ?float, input?: int, output?: int}
     */
    public function asked(string $ref, string $kind, array $args): array {
        $this->asked[] = [$ref, $kind, $args];
        return match ($kind) {
            'image' => ['text' => '', 'files' => [['name' => 'a.png', 'type' => 'image/png', 'bytes' => 'PNG']], 'cost' => 0.03],
            'voice' => ['text' => '', 'files' => [['name' => 's.ogg', 'type' => 'audio/ogg', 'bytes' => 'OGG']], 'cost' => null],
            'film' => ['text' => '', 'files' => [['name' => 'v.mp4', 'type' => 'video/mp4', 'bytes' => 'MP4']], 'cost' => 0.5],
            default => ['text' => 'it is a cat', 'files' => [], 'cost' => 0.001, 'input' => 120, 'output' => 30],
        };
    }

    public function testImageWithItsPrice(): void {
        $made = $this->runner->run('image', 'mcp-x:imagen', ['prompt' => 'a cat', 'aspect_ratio' => '1:1'], new NullCancellation());
        self::assertSame([['name' => 'image-1.png', 'type' => 'image/png', 'bytes' => 'PNG']], $made['files']);
        self::assertSame(0.03, $made['usd']);
        self::assertSame(['prompt' => 'a cat', 'aspect_ratio' => '1:1'], $this->asked[0][2]);
        self::assertCount(1, $this->calls->calls, 'the call is in the spend of this agent, as its own');
    }

    public function testVoiceWithoutAPrice(): void {
        $made = $this->runner->run('voice', 'mcp-x:tts', ['text' => 'hello'], new NullCancellation());
        self::assertSame('OGG', $made['files'][0]['bytes']);
        self::assertNull($made['usd']);
    }

    public function testFilm(): void {
        $made = $this->runner->run('film', 'mcp-x:veo', ['prompt' => 'a wave', 'aspect_ratio' => '16:9', 'duration' => 5], new NullCancellation());
        self::assertSame('MP4', $made['files'][0]['bytes']);
        self::assertSame(0.5, $made['usd']);
    }

    public function testReadingKinds(): void {
        $file = ['name' => 'a.png', 'mime' => 'image/png', 'bytes' => 'IMG'];
        self::assertSame('it is a cat', $this->runner->run('vision', 'mcp-x:eye', ['question' => 'what', 'files' => [$file]], new NullCancellation())['text']);
        self::assertSame('it is a cat', $this->runner->run('video', 'mcp-x:eye', ['question' => 'what', 'files' => [['name' => 'c.mp4', 'mime' => 'video/mp4', 'bytes' => 'CLIP']]], new NullCancellation())['text']);
        self::assertSame('it is a cat', $this->runner->run('speech', 'mcp-x:ear', ['files' => [['name' => 'v.ogg', 'mime' => 'audio/ogg', 'bytes' => 'VOICE']]], new NullCancellation())['text']);
        self::assertSame(['vision', 'video', 'speech'], array_map(static fn(array $a): string => $a[1], $this->asked));
    }

    /** spec: brief/network.md#расход-и-стоимость-моделей-соседа — the tokens of the call go back with its price */
    public function testReadingGivesItsTokens(): void {
        $made = $this->runner->run('vision', 'mcp-x:eye', ['question' => 'what', 'files' => [['name' => 'a.png', 'mime' => 'image/png', 'bytes' => 'IMG']]], new NullCancellation());
        self::assertSame(120, $made['input'] ?? null);
        self::assertSame(30, $made['output'] ?? null);
        self::assertSame(120, $this->calls->calls[0]->inputTokens, 'and they are in the spend of this agent');
    }

    public function testFailureSaysWhy(): void {
        $this->expectException(\DomainException::class);
        $this->runner->run('image', 'mcp-y:none', ['prompt' => 'a cat'], new NullCancellation());
    }
}
