<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Media;

use Amp\Cancellation;
use Amp\DeferredFuture;
use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use Mercurius\Peer\A2aClient;
use Mercurius\Peer\A2aSocket;
use Mercurius\Peer\AgentIdentity;
use OpenCCK\App\Agent\Model\ProviderPauses;
use OpenCCK\App\Agent\Model\ProviderRegistry;
use OpenCCK\App\Peer\A2aServer;
use OpenCCK\App\Peer\Models\CallFiles;
use OpenCCK\App\Peer\Models\MediaRunner;
use OpenCCK\App\Peer\Models\ModelCalls;
use OpenCCK\App\Peer\Models\ModelLedger;
use OpenCCK\App\Peer\Models\ModelShares;
use OpenCCK\App\Peer\Models\PeerModelServer;
use OpenCCK\App\Peer\PeerNetwork;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Infrastructure\Llm\ProviderRouter;
use OpenCCK\Infrastructure\Media\McpMedia;
use OpenCCK\Infrastructure\Media\PeerMedia;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\GatedLlm;
use OpenCCK\Test\Support\InMemoryModelStores;
use OpenCCK\Test\Support\InMemoryPeerModelShares;
use OpenCCK\Test\Support\InMemoryPeerRepository;
use OpenCCK\Test\Support\InMemorySecretRepository;
use OpenCCK\Test\Support\InProcessA2aChannel;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

use function Amp\async;
use function Amp\delay;

/**
 * A model of media of a neighbour called as a model of the registry: the files of the request go ahead, the files of
 * the result are taken from the neighbour itself, a video is waited for, the call costs nothing here and what it cost
 * the neighbour is told apart.
 *
 * spec: brief/network.md#виды-моделей-и-файлы-соседа
 */
final class PeerMediaTest extends AsyncTestCase {
    private const FOLLOWER = 'https://follower.example';
    private string $root;
    private A2aSocket $socket;
    private A2aClient $client;
    /** @var list<array{string, string, array<string, mixed>}> */
    public array $runs = [];
    /** @var ?DeferredFuture<null> */
    public ?DeferredFuture $gate = null;
    /** @var ?list<array{name: string, type: string, bytes: string}> files the provider says it made, as given */
    public ?array $made = null;
    private int $now = 1_000_000;

    protected function setUp(): void {
        parent::setUp();
        $this->setTimeout(10);
        $this->root = sys_get_temp_dir() . '/peer-media-r-' . bin2hex(random_bytes(4));
        $leaderKey = AgentIdentity::generate();
        $followerKey = AgentIdentity::generate();
        $follower = new AgentStack(new ScriptedLlm([ScriptedLlm::text('ok')]));
        $follower->principals->ensureOwner('telegram', '42', 'Owner');
        $peers = new InMemoryPeerRepository();
        $policies = new \OpenCCK\App\Service\PolicyService(new \OpenCCK\Test\Support\InMemoryPolicyRepository(), new \OpenCCK\Domain\Agent\RunLimits(30, 100_000, 900, 120), new \OpenCCK\Domain\Agent\SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4));
        $server = new A2aServer($peers, $follower->principals, $follower->loop, $follower->runs, $follower->transcript, $follower->conversations, $policies, 'test/model', self::FOLLOWER, 'Follower', 'test', new NullLogger(), $followerKey, 'entrance');
        $network = new PeerNetwork($peers, $follower->principals, new Vault(new InMemorySecretRepository(), random_bytes(32)), new A2aClient(new \Amp\Http\Client\HttpClient(new \OpenCCK\Test\Support\FakeHttpClient(), []), $followerKey), $follower->conversations, $follower->transcript, $follower->channel, self::FOLLOWER, new NullLogger(), $followerKey, static fn(): ?\OpenCCK\Domain\Entity\Member => null);
        $network->allow('leader', $leaderKey->fingerprint(), Role::user());
        $leaderId = $peers->principalByFingerprint($leaderKey->fingerprint()) ?? 0;
        $store = new InMemoryPeerModelShares();
        $catalog = new InMemoryModelStores();
        $catalog->replace('openrouter', [
            new ModelInfo('g/imagen', 'Imagen', null, 0.000001, 0.0, ['text'], ['image']),
            new ModelInfo('g/veo', 'Veo', null, 0.000001, 0.0, ['text'], ['video']),
            new ModelInfo('g/eye', 'Eye', 100000, 0.000001, 0.000002, ['text', 'image'], ['text']),
        ]);
        $shares = new ModelShares($store, $catalog, static fn(): array => ['openrouter'], new ProviderRegistry(), $follower->principals);
        $models = new PeerModelServer($shares, new ModelLedger($store, $shares), new ModelCalls(), new ProviderRouter(['openrouter' => new GatedLlm()]), $store, $followerKey->fingerprint());
        $models->useFiles(new CallFiles($this->root, static fn(): int => 10_000_000));
        $test = $this;
        $models->useMedia(new class($test) implements MediaRunner {
            public function __construct(private readonly PeerMediaTest $test) {}

            public function run(string $kind, string $ref, array $args, Cancellation $cancellation): array {
                $this->test->runs[] = [$kind, $ref, $args];
                if ($kind === 'film') {
                    $this->test->gate?->getFuture()->await($cancellation);
                }
                /** @var list<array{name: string, mime: string, bytes: string}> $files */
                $files = $args['files'] ?? [];
                return match ($kind) {
                    'image' => ['text' => null, 'files' => $this->test->made ?? [['name' => 'image-1.png', 'type' => 'image/png', 'bytes' => 'PNG']], 'usd' => 0.04],
                    'film' => ['text' => null, 'files' => [['name' => 'video.mp4', 'type' => 'video/mp4', 'bytes' => 'MP4']], 'usd' => 0.5],
                    default => ['text' => 'seen ' . implode(',', array_map(static fn(array $f): string => $f['bytes'] . ' ' . $f['mime'], $files)), 'files' => [], 'usd' => 0.002, 'input' => 70, 'output' => 5],
                };
            }
        });
        $server->useModels($models);
        $shares->give($leaderId, null, 'openrouter', 1);

        [$leaderEnd, $followerEnd] = InProcessA2aChannel::pair();
        async(static fn() => $server->serveSocket($followerEnd, 5.0))->ignore();
        $this->socket = A2aSocket::open($leaderEnd, $leaderKey, $followerKey->publicKey, audience: self::FOLLOWER);
        $this->client = new A2aClient(new \Amp\Http\Client\HttpClient(new \OpenCCK\Test\Support\FakeHttpClient(), []), $leaderKey);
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

    private function media(?ProviderPauses $pauses = null, float $deadline = 900.0, float $pollEvery = 0.05): PeerMedia {
        $socket = $this->socket;
        $client = $this->client;
        return new PeerMedia(
            static fn(string $provider): ?string => $provider === 'peer-north' ? 'SHA256:north' : null,
            static fn(string $fp, string $call, string $model, string $kind, array $request, Cancellation $c): array => $client->callModel($socket, '', $call, $model, $kind, $request, [], false, $c)->result(),
            static fn(string $fp, string $call, Cancellation $c): array => $client->modelCall($socket, '', $call, $c),
            static fn(string $fp, string $path, string $name, string $mime): string => $client->putFile($socket, '', $path, $name, $mime, null),
            static function (string $fp, string $id, string $toPath) use ($client, $socket): void {
                $client->getFile($socket, '', $id, $toPath, null);
            },
            $pauses,
            pollEvery: $pollEvery,
            deadline: $deadline,
        );
    }

    public function testImageThroughNeighbour(): void {
        $answer = $this->media()->call('peer-north:openrouter:g/imagen', 'image', ['prompt' => 'a cat'], new NullCancellation());

        self::assertSame([['name' => 'image-1.png', 'type' => 'image/png', 'bytes' => 'PNG']], $answer['files'], 'the file is taken from the neighbour');
        self::assertSame(0.0, $answer['cost'], 'the receiver pays nothing');
        self::assertSame(0.04, $answer['remote'], 'what the neighbour paid is told apart');
        self::assertSame(['prompt' => 'a cat'], $this->runs[0][2]);
    }

    public function testFilesOfTheRequestGoAhead(): void {
        $file = McpMedia::file('a.png', 'image/png', 'IMG');
        $answer = $this->media()->call('peer-north:openrouter:g/eye', 'vision', ['question' => 'what', 'files' => [$file]], new NullCancellation());
        self::assertSame('seen IMG image/png', $answer['text']);
        self::assertSame([], $answer['files']);
        // spec: brief/network.md#расход-и-стоимость-моделей-соседа — the tokens the neighbour counted come with the answer
        self::assertSame(70, $answer['input']);
        self::assertSame(5, $answer['output']);
    }

    public function testFilmIsWaitedFor(): void {
        $this->gate = new DeferredFuture();
        $future = async(fn(): array => $this->media()->call('peer-north:openrouter:g/veo', 'film', ['prompt' => 'a wave', 'aspect_ratio' => '16:9'], new NullCancellation()));
        delay(0.2);
        self::assertFalse($future->isComplete(), 'the video is still made');
        $this->gate->complete();
        /** @var array{text: string, files: list<array{name: string, type: string, bytes: string}>, cost: ?float, remote: ?float} $answer */
        $answer = $future->await();
        self::assertSame('MP4', self::firstBytes($answer));
        self::assertSame(0.5, $answer['remote']);
        self::assertCount(1, $this->runs, 'the questions about the call do not start another');
    }

    public function testNoticeWakesTheWaiter(): void {
        $this->gate = new DeferredFuture();
        $media = $this->media(pollEvery: 60.0);
        $future = async(static fn(): array => $media->call('peer-north:openrouter:g/veo', 'film', ['prompt' => 'a wave'], new NullCancellation()));
        delay(0.1);
        $this->gate->complete();
        delay(0.05);
        $keys = $media->waiting();
        self::assertCount(1, $keys);
        $media->updated($keys[0]);
        /** @var array{text: string, files: list<array{name: string, type: string, bytes: string}>, cost: ?float, remote: ?float} $answer */
        $answer = $future->await(new \Amp\TimeoutCancellation(2));
        self::assertSame('MP4', self::firstBytes($answer), 'the notice, not the clock, ended the wait');
    }

    public function testFilmGivesUpAfterTheDeadline(): void {
        $this->gate = new DeferredFuture();
        try {
            $this->media(deadline: 0.2)->call('peer-north:openrouter:g/veo', 'film', ['prompt' => 'a wave'], new NullCancellation());
            self::fail('a video past the deadline is not waited for');
        } catch (\DomainException $e) {
            self::assertNotSame('', $e->getMessage());
        } finally {
            $this->gate->complete();
        }
    }

    public function testResultFileOnlyFromTheGiver(): void {
        $media = new PeerMedia(
            static fn(): string => 'SHA256:north',
            static fn(): array => ['state' => 'done', 'text' => null, 'files' => [['file' => 'https://evil.example/x.png', 'name' => 'x.png', 'mime' => 'image/png'], ['file' => '/etc/passwd', 'name' => 'p', 'mime' => 'text/plain']], 'usd' => 0.01],
            static fn(): array => [],
            static fn(): string => '',
            static function (): void {
                self::fail('nothing is fetched');
            },
        );
        $answer = $media->call('peer-north:x', 'image', ['prompt' => 'a cat'], new NullCancellation());
        self::assertSame([], $answer['files']);
    }

    public function testResultFileIsBounded(): void {
        // a result file is read into memory whole: one said to be larger than the bound is not asked for, and one that
        // lied about its size stops at the bound
        foreach (['said' => 11, 'lied' => 3] as $case => $said) {
            $asked = new \ArrayObject();
            $media = new PeerMedia(
                static fn(): string => 'SHA256:north',
                static fn(): array => ['state' => 'done', 'text' => null, 'files' => [['file' => 'a2a-file:m-' . str_repeat('a', 24), 'name' => 'v.mp4', 'mime' => 'video/mp4', 'size' => $said]], 'usd' => 0.01],
                static fn(): array => [],
                static fn(): string => '',
                static function (string $fp, string $id, string $toPath, int $max) use ($asked): void {
                    $asked->append($max);
                    \Amp\File\write($toPath, str_repeat('x', 11));
                },
                resultMax: 10,
            );
            try {
                $media->call('peer-north:x', 'film', ['prompt' => 'a wave'], new NullCancellation());
                self::fail('a file past the bound is an error: ' . $case);
            } catch (\DomainException $e) {
                self::assertNotSame('', $e->getMessage());
            }
            self::assertSame($case === 'said' ? [] : [10], $asked->getArrayCopy(), $case);
        }
    }

    public function testLimitPausesTheProvider(): void {
        $pauses = new ProviderPauses(null, fn(): int => $this->now);
        $media = new PeerMedia(
            static fn(): string => 'SHA256:north',
            fn(): never => throw new \Mercurius\Peer\Models\ModelCallError('rate_limited', 'limit', null, $this->now + 600, 'limit', \Mercurius\Peer\A2a::ERR_LIMIT),
            static fn(): array => [],
            static fn(): string => '',
            static function (): void {},
            $pauses,
        );
        try {
            $media->call('peer-north:x', 'image', ['prompt' => 'a cat'], new NullCancellation());
            self::fail('a used-up limit is an error');
        } catch (\DomainException) {
            self::assertNotNull($pauses->blocking(\OpenCCK\Domain\Agent\ModelRef::parse('peer-north:x')));
        }
    }

    public function testUnknownNeighbour(): void {
        $this->expectException(\DomainException::class);
        $this->media()->call('peer-south:x', 'image', ['prompt' => 'a cat'], new NullCancellation());
    }

    /** @param array{text: string, files: list<array{name: string, type: string, bytes: string}>, cost: ?float, remote: ?float} $answer */
    private static function firstBytes(array $answer): ?string {
        return $answer['files'][0]['bytes'] ?? null;
    }

    /** @return list<string> */
    private static function glob(string $pattern): array {
        $found = glob($pattern);
        return $found === false ? [] : $found;
    }
}
