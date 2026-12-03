<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use Mercurius\Peer\A2a;
use Mercurius\Peer\A2aSocket;
use Mercurius\Peer\AgentIdentity;
use Mercurius\Peer\Models\ModelCallError;
use OpenCCK\App\Agent\Model\ProviderRegistry;
use OpenCCK\App\Peer\A2aServer;
use OpenCCK\App\Peer\Models\ModelCalls;
use OpenCCK\App\Peer\Models\ModelLedger;
use OpenCCK\App\Peer\Models\ModelShares;
use OpenCCK\App\Peer\Models\PeerModelServer;
use OpenCCK\App\Peer\PeerNetwork;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Infrastructure\Llm\ProviderRouter;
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
 * The models of this agent, asked by a neighbour over its connection: the list, a call with its pieces, a refusal
 * with its kind, and a closed connection stopping the call.
 *
 * spec: brief/network.md#отдающая-сторона
 */
final class A2aModelsTest extends AsyncTestCase {
    private const FOLLOWER = 'https://follower.example';
    private A2aServer $server;
    private AgentIdentity $leaderKey;
    private AgentIdentity $followerKey;
    private GatedLlm $llm;
    private ModelShares $shares;
    private Member $leader;
    private string $root;
    private \OpenCCK\App\Peer\Models\CallFiles $files;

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

    protected function setUp(): void {
        parent::setUp();
        $this->setTimeout(10);
        $this->leaderKey = AgentIdentity::generate();
        $this->followerKey = AgentIdentity::generate();
        $follower = new AgentStack(new ScriptedLlm([ScriptedLlm::text('ok')]));
        $follower->principals->ensureOwner('telegram', '42', 'Owner');
        $peers = new InMemoryPeerRepository();
        $policies = new \OpenCCK\App\Service\PolicyService(new \OpenCCK\Test\Support\InMemoryPolicyRepository(), new \OpenCCK\Domain\Agent\RunLimits(30, 100_000, 900, 120), new \OpenCCK\Domain\Agent\SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4));
        $this->server = new A2aServer($peers, $follower->principals, $follower->loop, $follower->runs, $follower->transcript, $follower->conversations, $policies, 'test/model', self::FOLLOWER, 'Follower', 'test', new NullLogger(), $this->followerKey, 'entrance');
        $network = new PeerNetwork($peers, $follower->principals, new Vault(new InMemorySecretRepository(), random_bytes(32)), new \Mercurius\Peer\A2aClient(new \Amp\Http\Client\HttpClient(new \OpenCCK\Test\Support\FakeHttpClient(), []), $this->followerKey), $follower->conversations, $follower->transcript, $follower->channel, self::FOLLOWER, new NullLogger(), $this->followerKey, static fn(): ?Member => null);
        $network->allow('leader', $this->leaderKey->fingerprint(), Role::user());
        $id = $peers->principalByFingerprint($this->leaderKey->fingerprint());
        $leader = $id === null ? null : $follower->principals->find($id);
        self::assertNotNull($leader);
        $this->leader = $leader;

        $store = new InMemoryPeerModelShares();
        $catalog = new InMemoryModelStores();
        $catalog->replace('openrouter', [new ModelInfo('a/opus', 'Opus', 200000, 0.000003, 0.000015, ['text'], ['text'], ['tools'], 4000)]);
        $this->shares = new ModelShares($store, $catalog, static fn(): array => ['openrouter'], new ProviderRegistry(), $follower->principals);
        $this->llm = new GatedLlm();
        $models = new PeerModelServer($this->shares, new ModelLedger($store, $this->shares), new ModelCalls(), new ProviderRouter(['openrouter' => $this->llm]), $store, $this->followerKey->fingerprint());
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'a2a-models-' . bin2hex(random_bytes(6));
        $this->files = new \OpenCCK\App\Peer\Models\CallFiles($this->root, static fn(): ?int => null);
        $models->useFiles($this->files);
        $this->server->useModels($models);
    }

    private function socket(): A2aSocket {
        [$leaderEnd, $followerEnd] = InProcessA2aChannel::pair();
        async(fn() => $this->server->serveSocket($followerEnd, 5.0))->ignore();
        return A2aSocket::open($leaderEnd, $this->leaderKey, $this->followerKey->publicKey, audience: self::FOLLOWER);
    }

    /** @return array<string, mixed> */
    private static function call(string $key): array {
        return ['call' => $key, 'model' => 'openrouter:a/opus', 'kind' => 'chat', 'stream' => true, 'path' => [], 'request' => ['messages' => [['role' => 'user', 'content' => 'hi']]]];
    }

    /**
     * A signed POST /a2a of the leader, as the handler gets it.
     *
     * @param array<non-empty-string, string> $extra
     */
    private function post(string $body, array $extra = [], ?AgentIdentity $key = null, string $nonce = ''): \Amp\Http\Server\Request {
        $key ??= $this->leaderKey;
        $nonce = $nonce !== '' ? $nonce : bin2hex(random_bytes(12));
        $time = (string) time();
        $headers = [
            'authorization' => 'Bearer entrance',
            'content-type' => 'application/json',
            'x-a2a-key' => base64_encode($key->publicKey),
            'x-a2a-timestamp' => $time,
            'x-a2a-nonce' => $nonce,
            'x-a2a-signature' => $key->sign(AgentIdentity::requestData('POST', '/a2a', $time, $nonce, $body, self::FOLLOWER)),
        ] + $extra;
        return new \Amp\Http\Server\Request($this->createMock(\Amp\Http\Server\Driver\Client::class), 'POST', \League\Uri\Http::new(self::FOLLOWER . '/a2a'), $headers, new \Amp\ByteStream\ReadableIterableStream(str_split($body, 65_536)));
    }

    /** @param array<string, mixed> $params */
    private static function rpc(string $method, array $params): string {
        return json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], JSON_THROW_ON_ERROR);
    }

    /** spec: brief/network.md#методы-моделей-в-протоколе — a neighbour without the declaration is not asked for models */
    public function testTheCardDeclaresTheModels(): void {
        $meta = $this->server->card()['mercurius'] ?? null;
        self::assertIsArray($meta);
        self::assertSame(['version' => 1], $meta['models'] ?? null);
        self::assertTrue(\OpenCCK\App\Peer\A2aServer::declaresModels($this->server->card()));
        self::assertFalse(\OpenCCK\App\Peer\A2aServer::declaresModels(['mercurius' => []]));
        self::assertFalse(\OpenCCK\App\Peer\A2aServer::declaresModels(null));
    }

    /** spec: brief/network.md#виды-моделей-и-файлы-соседа — a file of a call goes in parts and comes back the same */
    public function testFileGoesInPartsOverTheConnection(): void {
        $this->shares->give($this->leader->id, null, 'openrouter', 1);
        $bytes = random_bytes(400_000);
        $path = $this->root . '-in.bin';
        file_put_contents($path, $bytes);
        $client = new \Mercurius\Peer\A2aClient(new \Amp\Http\Client\HttpClient(new \OpenCCK\Test\Support\FakeHttpClient(), []), $this->leaderKey);
        $socket = $this->socket();
        try {
            $id = $client->putFile($socket, '', $path, 'big.bin', 'application/octet-stream', null);
            $file = $this->files->file($this->leader->id, $id);
            self::assertNotNull($file);
            self::assertSame($bytes, file_get_contents($file['path']));

            $client->getFile($socket, '', $id, $path . '.back', null);
            self::assertSame($bytes, file_get_contents($path . '.back'));
        } finally {
            @unlink($path);
            @unlink($path . '.back');
        }
    }

    /** spec: brief/network.md#запрос-к-текстовой-модели — an image of a text request goes ahead as a file of the call */
    public function testImageOfATextRequestReachesTheModel(): void {
        $this->shares->give($this->leader->id, null, 'openrouter', 1);
        $client = new \Mercurius\Peer\A2aClient(new \Amp\Http\Client\HttpClient(new \OpenCCK\Test\Support\FakeHttpClient(), []), $this->leaderKey);
        $socket = $this->socket();
        $peer = new \OpenCCK\Infrastructure\Llm\PeerChatClient(
            'peer-north',
            static fn(string $call, string $model, array $request, bool $stream, ?\Amp\Cancellation $c): \Mercurius\Peer\Models\ModelCallStream => $client->callModel($socket, '', $call, $model, 'chat', $request, [], $stream, $c),
            put: static fn(string $path, string $name, string $mime): string => $client->putFile($socket, '', $path, $name, $mime, null),
        );
        $image = \Mercurius\Llm\MediaPart::image('image/png', 'PNG-bytes');

        $peer->complete(new \Mercurius\Llm\ChatRequest('openrouter:a/opus', [new \Mercurius\Llm\Message(\Mercurius\Llm\Role::User, 'what is it', [], null, false, [$image])]));

        $got = $this->llm->requests[0]->messages[0]->media[0] ?? null;
        self::assertNotNull($got);
        self::assertSame('PNG-bytes', $got->bytes);
        self::assertSame('image/png', $got->mime);
    }

    /** spec: brief/network.md#виды-моделей-и-файлы-соседа — over HTTP the file is one stream, its hash signed */
    public function testFileOverHttpIsCheckedBySignature(): void {
        $handler = new \OpenCCK\Infrastructure\API\Handler\A2aModelFilesHandler($this->server);
        $body = random_bytes(300_000);
        self::assertSame(403, $handler->handleRequest($this->upload($body, hash('sha256', $body)))->getStatus(), 'nothing given: no file taken');
        self::assertSame([], self::glob($this->root . '/' . $this->leader->id . '/m-*'));
        $this->shares->give($this->leader->id, null, 'openrouter', 1);
        $ok = $handler->handleRequest($this->upload($body, hash('sha256', $body)));
        self::assertSame(200, $ok->getStatus());
        /** @var mixed $answer */
        $answer = json_decode(\Amp\ByteStream\buffer($ok->getBody()), true);
        self::assertIsArray($answer);
        $id = $answer['file'] ?? null;
        self::assertIsString($id);
        self::assertSame($body, file_get_contents($this->files->file($this->leader->id, $id)['path'] ?? ''));

        $forged = $handler->handleRequest($this->upload($body, hash('sha256', 'something else')));
        self::assertSame(400, $forged->getStatus());
        self::assertCount(1, self::glob($this->root . '/' . $this->leader->id . '/m-*.meta'), 'a body the signature does not hold is dropped');
        self::assertCount(2, self::glob($this->root . '/' . $this->leader->id . '/m-*'), 'the first file and its description, no more');

        $stranger = $handler->handleRequest($this->upload($body, hash('sha256', $body), AgentIdentity::generate()));
        self::assertSame(403, $stranger->getStatus());
    }

    /** spec: brief/network.md#виды-моделей-и-файлы-соседа — the signature of the named hash is checked before the body */
    public function testForgedUploadIsRefusedBeforeTheBody(): void {
        $this->shares->give($this->leader->id, null, 'openrouter', 1);
        $handler = new \OpenCCK\Infrastructure\API\Handler\A2aModelFilesHandler($this->server);
        /** @var \ArrayObject<int, string> $read */
        $read = new \ArrayObject();
        $body = (static function () use ($read): \Generator {
            $read->append('read');
            yield 'bytes';
        })();
        $forged = $this->upload('bytes', hash('sha256', 'something else'), claimed: hash('sha256', 'bytes'), stream: $body);

        self::assertSame(401, $handler->handleRequest($forged)->getStatus());
        self::assertCount(0, $read, 'not a byte of the body is read');
        self::assertSame([], self::glob($this->root . '/' . $this->leader->id . '/m-*'));

        self::assertSame(400, $handler->handleRequest($this->upload('bytes', hash('sha256', 'bytes'), claimed: ''))->getStatus(), 'no hash named: refused');
    }

    /** spec: brief/network.md#виды-моделей-и-файлы-соседа — a body that is not the signed hash is dropped */
    public function testBodyOtherThanTheSignedHashIsDropped(): void {
        $this->shares->give($this->leader->id, null, 'openrouter', 1);
        $handler = new \OpenCCK\Infrastructure\API\Handler\A2aModelFilesHandler($this->server);
        $signed = hash('sha256', 'the signed bytes');

        $swapped = $handler->handleRequest($this->upload('other bytes', $signed, claimed: $signed));

        self::assertSame(400, $swapped->getStatus());
        self::assertSame([], self::glob($this->root . '/' . $this->leader->id . '/m-*'));
    }

    /** spec: brief/network.md#виды-моделей-и-файлы-соседа — a file a call made is taken over HTTP, streamed and signed */
    public function testResultFileOverHttp(): void {
        $id = $this->files->keep($this->leader->id, 'pic.png', 'image/png', 'PNG-result');
        $handler = new \OpenCCK\Infrastructure\API\Handler\A2aFilesHandler($this->server);
        $nonce = bin2hex(random_bytes(12));
        $time = (string) time();
        $path = '/a2a/files/' . $id;
        $request = new \Amp\Http\Server\Request($this->createMock(\Amp\Http\Server\Driver\Client::class), 'GET', \League\Uri\Http::new(self::FOLLOWER . $path), [
            'authorization' => 'Bearer entrance',
            'x-a2a-key' => base64_encode($this->leaderKey->publicKey),
            'x-a2a-timestamp' => $time,
            'x-a2a-nonce' => $nonce,
            'x-a2a-signature' => $this->leaderKey->sign(AgentIdentity::requestData('GET', $path, $time, $nonce, '', self::FOLLOWER)),
        ]);
        $request->setAttribute(\Amp\Http\Server\Router::class, ['id' => $id]);

        $response = $handler->handleRequest($request);

        self::assertSame(200, $response->getStatus());
        self::assertSame('image/png', $response->getHeader('content-type'));
        $body = \Amp\ByteStream\buffer($response->getBody());
        self::assertSame('PNG-result', $body);
        self::assertTrue(AgentIdentity::verify($this->followerKey->publicKey, AgentIdentity::responseData($nonce, $body), $response->getHeader('x-a2a-signature') ?? ''));
    }

    /**
     * A signed POST /a2a/model-files: the signature covers the hash the sender names.
     *
     * @param iterable<string>|null $stream the body as it comes (default: $body in parts)
     */
    private function upload(string $body, string $hash, ?AgentIdentity $key = null, ?string $claimed = null, ?iterable $stream = null): \Amp\Http\Server\Request {
        $key ??= $this->leaderKey;
        $nonce = bin2hex(random_bytes(12));
        $time = (string) time();
        $headers = [
            'authorization' => 'Bearer entrance',
            'content-type' => 'application/octet-stream',
            'x-a2a-key' => base64_encode($key->publicKey),
            'x-a2a-timestamp' => $time,
            'x-a2a-nonce' => $nonce,
            'x-a2a-file-name' => 'big.bin',
            'x-a2a-file-size' => (string) strlen($body),
            'x-a2a-content-sha256' => $claimed ?? $hash,
            'x-a2a-signature' => $key->sign(AgentIdentity::requestDataOfHash('POST', '/a2a/model-files', $time, $nonce, $hash, self::FOLLOWER)),
        ];
        return new \Amp\Http\Server\Request($this->createMock(\Amp\Http\Server\Driver\Client::class), 'POST', \League\Uri\Http::new(self::FOLLOWER . '/a2a/model-files'), $headers, new \Amp\ByteStream\ReadableIterableStream($stream ?? str_split($body, 65_536)));
    }

    public function testHttpStreamSendsPiecesThenASignedResult(): void {
        $this->shares->give($this->leader->id, null, 'openrouter', 1);
        $handler = new \OpenCCK\Infrastructure\API\Handler\A2aHandler($this->server);

        $response = $handler->handleRequest($this->post(self::rpc(A2a::CALL_MODEL, self::call('k1')), ['accept' => 'text/event-stream'], nonce: 'nonce-of-the-call-1'));

        self::assertSame('text/event-stream', $response->getHeader('content-type'));
        $text = \Amp\ByteStream\buffer($response->getBody());
        self::assertStringContainsString("event: delta\ndata: ", $text);
        self::assertSame(1, preg_match('~event: result\ndata: (.+)\n\nevent: signature\ndata: (.+)\n\n$~', $text, $m), $text);
        $result = $m[1] ?? '';
        self::assertTrue(AgentIdentity::verify($this->followerKey->publicKey, AgentIdentity::responseData('nonce-of-the-call-1', $result), $m[2] ?? ''));
        /** @var mixed $answer */
        $answer = json_decode($result, true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('Hello', is_array($answer) && is_array($answer['result'] ?? null) ? ($answer['result']['text'] ?? null) : null);
        self::assertSame(2, substr_count($text, 'event: delta'));
    }

    public function testAKnownAgentMaySendALargeCall(): void {
        $this->shares->give($this->leader->id, null, 'openrouter', 1);
        $handler = new \OpenCCK\Infrastructure\API\Handler\A2aHandler($this->server);
        $call = self::call('k1');
        $call['request'] = ['messages' => [['role' => 'user', 'content' => str_repeat('a', 400_000)]]];
        $call['stream'] = false;

        $known = $handler->handleRequest($this->post(self::rpc(A2a::CALL_MODEL, $call)));
        self::assertSame(200, $known->getStatus());
        $stranger = $handler->handleRequest($this->post(self::rpc(A2a::CALL_MODEL, $call), key: AgentIdentity::generate()));
        self::assertSame(413, $stranger->getStatus(), 'a key nobody let in gets the limit of tasks');
    }

    public function testAClientThatLeavesStopsTheCall(): void {
        $this->shares->give($this->leader->id, null, 'openrouter', 1);
        $this->llm->hold();
        $handler = new \OpenCCK\Infrastructure\API\Handler\A2aHandler($this->server);

        $response = $handler->handleRequest($this->post(self::rpc(A2a::CALL_MODEL, self::call('k1')), ['accept' => 'text/event-stream']));
        $body = $response->getBody();
        self::assertStringContainsString('event: delta', (string) $body->read());
        $body->close();
        delay(0.1);

        self::assertSame(1, $this->llm->cancelled);
    }

    public function testListAndCallOverTheConnection(): void {
        $this->shares->give($this->leader->id, null, 'openrouter', 1);
        $socket = $this->socket();

        $list = $socket->request(A2a::LIST_MODELS, []);
        $models = $list['models'] ?? [];
        self::assertIsArray($models);
        self::assertSame('openrouter:a/opus', is_array($models[0] ?? null) ? ($models[0]['id'] ?? null) : null);

        $pieces = [];
        $stream = $socket->callStream(A2a::CALL_MODEL, self::call('k1'), 'k1');
        foreach ($stream as $event) {
            if (isset($event['text']) && is_string($event['text'])) {
                $pieces[] = $event['text'];
            }
        }
        self::assertSame(['Hel', 'lo'], $pieces);
        self::assertSame('Hello', $stream->result()['text'] ?? null);
        $socket->close();
    }

    public function testARefusalKeepsItsKindAndCode(): void {
        $socket = $this->socket();
        try {
            $socket->request(A2a::CALL_MODEL, self::call('k1'), modelErrors: true);
            self::fail('a model not given is refused');
        } catch (ModelCallError $e) {
            self::assertSame(['bad_request', 'no_grant', A2a::ERR_NO_GRANT], [$e->kind, $e->reason, $e->rpcCode]);
        }
        $socket->close();
    }

    public function testModelCallsDoNotSpendTheLimitOfTasks(): void {
        $this->shares->give($this->leader->id, null, 'openrouter', 1);
        $socket = $this->socket();
        for ($i = 0; $i < 40; $i++) {
            $socket->request(A2a::LIST_MODELS, []);
        }
        $card = $socket->request('GetExtendedAgentCard', []);
        self::assertArrayHasKey('name', $card, 'forty lists of models leave room for the tasks');
        $socket->close();
    }

    public function testAClosedConnectionStopsTheCall(): void {
        $this->shares->give($this->leader->id, null, 'openrouter', 1);
        $this->llm->hold();
        $socket = $this->socket();
        $stream = $socket->callStream(A2a::CALL_MODEL, self::call('k1'), 'k1');
        foreach ($stream as $event) {
            if (($event['text'] ?? null) === 'lo') {
                break;
            }
        }
        $socket->close();
        delay(0.1);
        self::assertSame(1, $this->llm->cancelled);
    }

    /** @return list<string> */
    private static function glob(string $pattern): array {
        $found = glob($pattern);
        return $found === false ? [] : $found;
    }
}
