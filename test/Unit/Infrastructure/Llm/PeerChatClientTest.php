<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Llm;

use Amp\DeferredCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\Message;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use Mercurius\Llm\StreamEnd;
use Mercurius\Llm\TextDelta;
use Mercurius\Llm\ToolDefinition;
use Mercurius\Peer\A2aClient;
use Mercurius\Peer\A2aSocket;
use Mercurius\Peer\AgentIdentity;
use Mercurius\Peer\Models\ModelCallError;
use Mercurius\Peer\Models\ModelCallStream;
use OpenCCK\App\Agent\Model\ProviderPauses;
use OpenCCK\App\Agent\Model\ProviderRegistry;
use OpenCCK\App\Peer\A2aServer;
use OpenCCK\App\Peer\Models\ModelCalls;
use OpenCCK\App\Peer\Models\ModelLedger;
use OpenCCK\App\Peer\Models\ModelShares;
use OpenCCK\App\Peer\Models\PeerModelServer;
use OpenCCK\App\Peer\PeerNetwork;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Infrastructure\Config\LlmSettings;
use OpenCCK\Infrastructure\Llm\PeerChatClient;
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
 * A model of a neighbour called as a model of any provider: the answer with what it cost the neighbour, the pieces of a
 * stream, and the refusals of the neighbour as errors of a provider with their pauses.
 *
 * spec: brief/network.md#принимающая-сторона
 */
final class PeerChatClientTest extends AsyncTestCase {
    private const FOLLOWER = 'https://follower.example';
    private AgentIdentity $leaderKey;
    private AgentIdentity $followerKey;
    private ModelShares $shares;
    private GatedLlm $llm;
    private int $leaderId;
    private A2aSocket $socket;
    private A2aClient $client;
    private int $now = 1_000_000;

    protected function setUp(): void {
        parent::setUp();
        $this->setTimeout(10);
        $this->leaderKey = AgentIdentity::generate();
        $this->followerKey = AgentIdentity::generate();
        $follower = new AgentStack(new ScriptedLlm([ScriptedLlm::text('ok')]));
        $follower->principals->ensureOwner('telegram', '42', 'Owner');
        $peers = new InMemoryPeerRepository();
        $policies = new \OpenCCK\App\Service\PolicyService(new \OpenCCK\Test\Support\InMemoryPolicyRepository(), new \OpenCCK\Domain\Agent\RunLimits(30, 100_000, 900, 120), new \OpenCCK\Domain\Agent\SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4));
        $server = new A2aServer($peers, $follower->principals, $follower->loop, $follower->runs, $follower->transcript, $follower->conversations, $policies, 'test/model', self::FOLLOWER, 'Follower', 'test', new NullLogger(), $this->followerKey, 'entrance');
        $network = new PeerNetwork($peers, $follower->principals, new Vault(new InMemorySecretRepository(), random_bytes(32)), new A2aClient(new \Amp\Http\Client\HttpClient(new \OpenCCK\Test\Support\FakeHttpClient(), []), $this->followerKey), $follower->conversations, $follower->transcript, $follower->channel, self::FOLLOWER, new NullLogger(), $this->followerKey, static fn(): ?\OpenCCK\Domain\Entity\Member => null);
        $network->allow('leader', $this->leaderKey->fingerprint(), Role::user());
        $this->leaderId = $peers->principalByFingerprint($this->leaderKey->fingerprint()) ?? 0;
        $store = new InMemoryPeerModelShares();
        $catalog = new InMemoryModelStores();
        $catalog->replace('openrouter', [new ModelInfo('a/opus', 'Opus', 200000, 0.000003, 0.000015, ['text'], ['text'], ['tools'], 4000)]);
        $this->shares = new ModelShares($store, $catalog, static fn(): array => ['openrouter'], new ProviderRegistry(), $follower->principals);
        $this->llm = new GatedLlm();
        $server->useModels(new PeerModelServer($this->shares, new ModelLedger($store, $this->shares), new ModelCalls(), new ProviderRouter(['openrouter' => $this->llm]), $store, $this->followerKey->fingerprint()));
        $this->shares->give($this->leaderId, null, 'openrouter', 1);

        [$leaderEnd, $followerEnd] = InProcessA2aChannel::pair();
        async(static fn() => $server->serveSocket($followerEnd, 5.0))->ignore();
        $this->socket = A2aSocket::open($leaderEnd, $this->leaderKey, $this->followerKey->publicKey, audience: self::FOLLOWER);
        $this->client = new A2aClient(new \Amp\Http\Client\HttpClient(new \OpenCCK\Test\Support\FakeHttpClient(), []), $this->leaderKey);
    }

    /**
     * The client over the connection with the neighbour.
     *
     * @param (\Closure(): void)|null $refresh
     */
    private function peer(?ProviderPauses $pauses = null, ?\Closure $refresh = null): PeerChatClient {
        return new PeerChatClient(
            'peer-north',
            fn(string $call, string $model, array $request, bool $stream, ?\Amp\Cancellation $cancellation): ModelCallStream => $this->client->callModel($this->socket, '', $call, $model, 'chat', $request, [], $stream, $cancellation),
            $pauses,
            $refresh,
        );
    }

    /**
     * A client whose neighbour refuses every call with this error.
     *
     * @param (\Closure(): void)|null $refresh
     */
    private static function refusing(ModelCallError $error, ?ProviderPauses $pauses, ?\Closure $refresh = null): PeerChatClient {
        return new PeerChatClient('peer-north', static function () use ($error): ModelCallStream {
            $stream = new ModelCallStream();
            $stream->fail($error);
            return $stream;
        }, $pauses, $refresh);
    }

    private function pauses(): ProviderPauses {
        return new ProviderPauses(null, fn(): int => $this->now);
    }

    private static function request(): ChatRequest {
        return new ChatRequest('openrouter:a/opus', [Message::user('hi')], [new ToolDefinition('look', 'Looks')]);
    }

    public function testAnswerThroughNeighbour(): void {
        $response = $this->peer()->complete(self::request());

        self::assertSame('Hello', $response->text);
        self::assertSame(0.0, $response->usage->costUsd, 'the receiver pays nothing');
        self::assertSame(0.002, $response->usage->remoteUsd, 'what the neighbour paid is told apart');
        self::assertSame(10, $response->usage->inputTokens);
        self::assertSame('a/opus', $this->llm->requests[0]->model ?? null, 'the neighbour calls the model it gave');
    }

    public function testImageGoesAheadAsAReference(): void {
        $given = [];
        $sent = [];
        $client = new PeerChatClient(
            'peer-north',
            static function (string $call, string $model, array $request) use (&$sent): ModelCallStream {
                $sent = $request;
                $stream = new ModelCallStream();
                $stream->fail(new ModelCallError('network', null, null, null, 'stop'));
                return $stream;
            },
            put: static function (string $path, string $name, string $mime) use (&$given): string {
                $given[] = [\Amp\File\read($path), $mime];
                return 'm-' . str_repeat('a', 24);
            },
        );
        try {
            $client->complete(new ChatRequest('openrouter:a/opus', [Message::user('look', [\Mercurius\Llm\MediaPart::image('image/png', 'PNG')])]));
        } catch (LlmException) {
            // only what was sent matters here
        }

        self::assertSame([['PNG', 'image/png']], $given, 'the bytes go to the neighbour apart from the request');
        $json = json_encode($sent, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        self::assertStringContainsString('a2a-file:m-' . str_repeat('a', 24), $json);
        self::assertStringNotContainsString(base64_encode('PNG'), $json, 'no bytes in the request itself');
    }

    public function testStreamYieldsDeltasThenEnd(): void {
        $kinds = [];
        $text = '';
        foreach ($this->peer()->stream(self::request()) as $event) {
            $kinds[] = $event::class;
            if ($event instanceof TextDelta) {
                $text .= $event->text;
            }
        }
        self::assertSame([TextDelta::class, TextDelta::class, StreamEnd::class], $kinds);
        self::assertSame('Hello', $text);
    }

    public function testLimitPausesWholeProvider(): void {
        $pauses = $this->pauses();
        try {
            self::refusing(new ModelCallError('rate_limited', 'limit', null, $this->now + 3600, 'limit', \Mercurius\Peer\A2a::ERR_LIMIT), $pauses)->complete(self::request());
            self::fail('a used-up limit is an error');
        } catch (LlmException $e) {
            self::assertSame(ErrorKind::RateLimited, $e->kind);
            self::assertSame(429, $e->status);
            self::assertSame($this->now + 3600, $e->resetsAt);
        }
        self::assertTrue($pauses->paused('peer-north'));
        self::assertNotNull($pauses->blocking(ModelRef::parse('peer-north:other:model')), 'every model of the neighbour waits');
    }

    public function testPausedPausesOneModel(): void {
        $pauses = $this->pauses();
        try {
            self::refusing(new ModelCallError('rate_limited', 'paused', null, $this->now + 600), $pauses)->complete(self::request());
            self::fail('a paused model is an error');
        } catch (LlmException $e) {
            self::assertSame(429, $e->status);
        }
        self::assertNotNull($pauses->blocking(ModelRef::parse('peer-north:openrouter:a/opus')));
        self::assertNull($pauses->blocking(ModelRef::parse('peer-north:other:model')), 'the other models go on');
    }

    public function testLoopBenchesTheModel(): void {
        $pauses = $this->pauses();
        try {
            self::refusing(new ModelCallError('bad_request', 'loop', null, null, 'loop', \Mercurius\Peer\A2a::ERR_LOOP), $pauses)->complete(self::request());
            self::fail('a loop is an error');
        } catch (LlmException $e) {
            self::assertSame(508, $e->status);
            self::assertFalse($e->retryable());
        }
        $pause = $pauses->blocking(ModelRef::parse('peer-north:openrouter:a/opus'));
        self::assertNotNull($pause);
        self::assertSame(ProviderPauses::PLAN, $pause['why']);
        self::assertSame($this->now + 6 * 3600, $pause['until']);
    }

    public function testNoAccessAtTheNeighbourBenchesTheModel(): void {
        // spec: brief/network.md#пограничные-случаи-провайдер-и-отдающий — the neighbour lost its sign-in, its key or its
        //       money: no repeat, the model is off with the reason, the owner hears once
        foreach (['auth' => 'paused', 'insufficient_credits' => null] as $kind => $reason) {
            $pauses = $this->pauses();
            try {
                self::refusing(new ModelCallError($kind, $reason, null, null, 'x'), $pauses)->complete(self::request());
                self::fail('a refusal is an error');
            } catch (LlmException $e) {
                self::assertFalse($e->retryable(), $kind);
            }
            $pause = $pauses->blocking(ModelRef::parse('peer-north:openrouter:a/opus'));
            self::assertNotNull($pause, $kind);
            self::assertSame(ProviderPauses::PLAN, $pause['why']);
            self::assertSame($this->now + PeerChatClient::ACCESS_PAUSE, $pause['until']);
        }
    }

    public function testPausedWithoutResetWaitsWhatItWasTold(): void {
        $pauses = $this->pauses();
        try {
            self::refusing(new ModelCallError('rate_limited', 'paused', 120.0, null, 'x'), $pauses)->complete(self::request());
            self::fail('a paused model is an error');
        } catch (LlmException $e) {
            self::assertSame(120.0, $e->retryAfter);
        }
        $pause = $pauses->blocking(ModelRef::parse('peer-north:openrouter:a/opus'));
        self::assertNotNull($pause);
        self::assertSame($this->now + 120, $pause['until']);
    }

    public function testModelOutsidePlanAtTheNeighbourIsBenched(): void {
        $pauses = $this->pauses();
        try {
            self::refusing(new ModelCallError('bad_request', 'plan', null, null, 'x'), $pauses)->complete(self::request());
            self::fail('a refusal is an error');
        } catch (LlmException $e) {
            self::assertFalse($e->retryable());
        }
        $pause = $pauses->blocking(ModelRef::parse('peer-north:openrouter:a/opus'));
        self::assertNotNull($pause);
        self::assertSame(ProviderPauses::PLAN, $pause['why']);
        self::assertSame($this->now + 6 * 3600, $pause['until']);
    }

    public function testThrottleIsRepeatedAsUsual(): void {
        $pauses = $this->pauses();
        try {
            self::refusing(new ModelCallError('rate_limited', null, 5.0, null, 'x'), $pauses)->complete(self::request());
            self::fail('a refusal is an error');
        } catch (LlmException $e) {
            self::assertTrue($e->retryable());
            self::assertSame(5.0, $e->retryAfter);
            self::assertSame(429, $e->status);
        }
        self::assertNull($pauses->blocking(ModelRef::parse('peer-north:openrouter:a/opus')), 'a throttle is not a pause');
    }

    public function testTooLongRequestIsContextLength(): void {
        try {
            self::refusing(new ModelCallError('context_length', null, null, null, 'x'), null)->complete(self::request());
            self::fail('a refusal is an error');
        } catch (LlmException $e) {
            self::assertSame(ErrorKind::ContextLength, $e->kind, 'the run compacts its context, as with any provider');
        }
    }

    public function testServedCallPausesNothing(): void {
        // a call served for another agent carries its path: a forged loop must not take the model off this agent's choice
        $pauses = $this->pauses();
        \OpenCCK\App\Peer\Models\ModelChain::within(['SHA256:' . str_repeat('b', 64)], function () use ($pauses): void {
            try {
                self::refusing(new ModelCallError('bad_request', 'loop', null, null, 'loop', \Mercurius\Peer\A2a::ERR_LOOP), $pauses)->complete(self::request());
                self::fail('a loop is an error');
            } catch (LlmException $e) {
                self::assertSame(508, $e->status);
            }
        });
        self::assertNull($pauses->blocking(ModelRef::parse('peer-north:openrouter:a/opus')));
    }

    public function testUnreadableUsageIsCountedHere(): void {
        // spec: brief/network.md#пограничные-случаи-связь-получатель-цепочка — the spend of the neighbour did not come or
        //       is not readable: the call counts by this agent's own count, its cost unknown ("?"), the answer unchanged
        $client = new PeerChatClient('peer-north', static function (): ModelCallStream {
            $stream = new ModelCallStream();
            $stream->complete(['text' => str_repeat('y', 40), 'usage' => ['input' => -1, 'output' => 'lots'], 'usd' => 0.01]);
            return $stream;
        });
        $response = $client->complete(self::request());

        self::assertSame(str_repeat('y', 40), $response->text);
        self::assertSame(10, $response->usage->outputTokens, '40 characters of the answer');
        self::assertGreaterThan(0, $response->usage->inputTokens, 'the request by its size');
        self::assertNull($response->usage->remoteUsd, 'the cost is not known');
        self::assertSame(0.0, $response->usage->costUsd);
    }

    public function testNoGrantRefreshes(): void {
        $refreshed = 0;
        $refresh = static function () use (&$refreshed): void {
            ++$refreshed;
        };
        foreach (['no_grant' => 403, 'gone' => 404] as $reason => $status) {
            try {
                self::refusing(new ModelCallError('bad_request', $reason, null, null), null, $refresh)->complete(self::request());
                self::fail('a refusal is an error');
            } catch (LlmException $e) {
                self::assertSame($status, $e->status);
            }
        }
        delay(0.01);
        self::assertSame(2, $refreshed, 'the list of the neighbour is read anew');
    }

    public function testLinkDownIsNetworkError(): void {
        $this->llm->hold();
        $this->expectException(LlmException::class);
        try {
            foreach ($this->peer()->stream(self::request()) as $event) {
                if ($event instanceof TextDelta) {
                    $this->socket->close();
                }
            }
        } catch (LlmException $e) {
            self::assertSame(ErrorKind::Network, $e->kind);
            throw $e;
        }
    }

    public function testCancellationReachesNeighbour(): void {
        $this->llm->hold();
        $cancel = new DeferredCancellation();
        try {
            foreach ($this->peer()->stream(self::request(), $cancel->getCancellation()) as $event) {
                if ($event instanceof TextDelta) {
                    $cancel->cancel();
                }
            }
            self::fail('a cancelled call ends with the cancellation');
        } catch (\Amp\CancelledException) {
        }
        delay(0.1);
        self::assertSame(1, $this->llm->cancelled, 'the neighbour stopped the call at its provider');
    }

    public function testRouterDoesNotEstimateCost(): void {
        $prices = new InMemoryModelStores();
        $prices->replace('peer-north', [new ModelInfo('openrouter:a/opus', 'Opus', 200000, 0.000003, 0.000015)]);
        $registry = new ProviderRegistry();
        $registry->add('peer-north', ProviderRegistry::PEER, 'peer:fp', 'north', [], $this->peer());
        $router = new ProviderRouter([], $prices, null, $registry);

        $response = $router->complete(self::request()->withModel('peer-north:openrouter:a/opus'));

        self::assertSame(0.0, $response->usage->costUsd);
        self::assertSame(0.002, $response->usage->remoteUsd);
        self::assertSame('peer-north:openrouter:a/opus', $response->model);
    }

    public function testConversationOnDownPeerSaysWhy(): void {
        $registry = new ProviderRegistry();
        $registry->known('peer-north', ProviderRegistry::PEER, 'peer:fp', 'north', [], 'no connection with the neighbour');
        $router = new ProviderRouter([], null, null, $registry);
        try {
            $router->complete(self::request()->withModel('peer-north:openrouter:a/opus'));
            self::fail('a model of a neighbour that is not reachable fails at once');
        } catch (LlmException $e) {
            self::assertStringContainsString('no connection with the neighbour', $e->getMessage(), 'the run says why');
            self::assertFalse($e->retryable(), 'the next model of the category is taken, not the same one again');
        }
    }

    public function testPeerModelMayStartAndBeSelected(): void {
        $settings = LlmSettings::fromEnv(['OPENROUTER_API_KEY' => 'k', 'LLM_MODEL' => 'peer-north:opus']);
        self::assertSame('peer-north:opus', $settings->model);

        $this->expectException(\OpenCCK\Infrastructure\Config\ConfigException::class);
        LlmSettings::fromEnv(['OPENROUTER_API_KEY' => 'k', 'LLM_MODEL' => 'peer-north:a b']);
    }
}
