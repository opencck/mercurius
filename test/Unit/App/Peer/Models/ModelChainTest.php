<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer\Models;

use Amp\Cancellation;
use Amp\DeferredCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\Message;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use Mercurius\Llm\TextDelta;
use Mercurius\Llm\Usage;
use Mercurius\Peer\A2a;
use Mercurius\Peer\AgentIdentity;
use Mercurius\Peer\Models\ModelCallStream;
use Mercurius\Peer\Models\PeerModelList;
use OpenCCK\App\Agent\Model\ProviderPauses;
use OpenCCK\App\Agent\Model\ProviderRegistry;
use OpenCCK\App\Peer\Models\ModelCalls;
use OpenCCK\App\Peer\Models\ModelLedger;
use OpenCCK\App\Peer\Models\ModelShares;
use OpenCCK\App\Peer\Models\PeerModelProviders;
use OpenCCK\App\Peer\Models\PeerModelServer;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Infrastructure\Llm\PeerChatClient;
use OpenCCK\Infrastructure\Llm\ProviderRouter;
use OpenCCK\Test\Support\GatedLlm;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryModelStores;
use OpenCCK\Test\Support\InMemoryPeerModels;
use OpenCCK\Test\Support\InMemoryPeerModelShares;

use function Amp\async;
use function Amp\delay;

/**
 * A model given on along a chain of agents: each link calls the one above it with the path the call went through, the
 * cost of the head reaches the end, an alias hides the links above, a loop is caught by the path, a refusal keeps its
 * kind and time without names, a revoke and a cancellation travel the chain. The links are wired straight to the
 * servers of each other: what is tested is the chain, not the wire.
 *
 * spec: brief/network.md#цепочки-моделей
 */
final class ModelChainTest extends AsyncTestCase {
    /** @var array<string, array{name: string, fp: string, members: InMemoryMemberRepository, registry: ProviderRegistry, shares: ModelShares, server: PeerModelServer, router: ProviderRouter, pauses: ProviderPauses, llm: ?GatedLlm, providers: PeerModelProviders, up: array<string, array{node: string, member: Member}>}> */
    private array $nodes = [];

    protected function setUp(): void {
        parent::setUp();
        $this->setTimeout(10);
    }

    /** An agent; the head has a provider of its own with a model that costs 0.02 a call (or a subscription). */
    private function node(string $name, bool $head = false, bool $subscription = false): void {
        $members = new InMemoryMemberRepository();
        $members->ensureOwner('telegram', '42', 'Owner');
        $store = new InMemoryPeerModelShares();
        $catalog = new InMemoryModelStores();
        $registry = new ProviderRegistry();
        $pauses = new ProviderPauses();
        $llm = null;
        $clients = [];
        if ($head) {
            $catalog->replace('openrouter', [new ModelInfo('a/opus', 'Opus', 200000, $subscription ? null : 0.000003, $subscription ? null : 0.000015, ['text'], ['text'], ['tools'], 4000)]);
            $llm = new GatedLlm(usage: new Usage(10, 5, 0, 0, 0, $subscription ? 0.0 : 0.02));
            $clients['openrouter'] = $llm;
        }
        $shares = new ModelShares($store, $catalog, static fn(): array => array_keys($clients), $registry, $members);
        $router = new ProviderRouter($clients, null, $pauses, $registry);
        $fp = AgentIdentity::generate()->fingerprint();
        $server = new PeerModelServer($shares, new ModelLedger($store, $shares), new ModelCalls(), $router, $store, $fp, $pauses, null,
            function (int $principal, string $method) use ($name): void {
                $this->told($name, $principal, $method);
            });
        // spec: brief/network.md#цепочки-моделей — what this agent was given changed: the ones it gives it to hear it
        $registry->onChange(static function () use ($server): void {
            $server->changed(null, null, stop: false);
        });
        $providers = new PeerModelProviders(
            $registry,
            $catalog,
            new InMemoryPeerModels(),
            fn(string $upFp): ?array => ($up = $this->byFp($upFp)) === null ? null : ['name' => $up, 'declares' => true],
            fn(string $upFp): PeerModelList => PeerModelList::parse($this->nodes[(string) $this->byFp($upFp)]['server']->handle($this->memberAt((string) $this->byFp($upFp), $name), A2a::LIST_MODELS, [])),
            static fn(): array => [],
            fn(string $provider, string $upFp): PeerChatClient => new PeerChatClient(
                $provider,
                fn(string $call, string $model, array $request, bool $stream, ?Cancellation $c, array $path = []): ModelCallStream => $this->over((string) $this->byFp($upFp), $name, ['call' => $call, 'model' => $model, 'kind' => 'chat', 'request' => $request, 'path' => [...$path, $fp], 'stream' => $stream], $c),
                $pauses,
            ),
        );
        $this->nodes[$name] = ['name' => $name, 'fp' => $fp, 'members' => $members, 'registry' => $registry, 'shares' => $shares, 'server' => $server, 'router' => $router, 'pauses' => $pauses, 'llm' => $llm, 'providers' => $providers, 'up' => []];
    }

    /** $down is given $what by $up (a provider of $up, maybe a neighbour of $up). */
    private function give(string $up, string $down, string $what): void {
        $member = $this->nodes[$down]['up'][$up]['member'] ?? $this->nodes[$up]['members']->createAgent($down, Role::of('guests'));
        $node = $this->nodes[$down];
        $node['up'][$up] = ['node' => $up, 'member' => $member];
        $this->nodes[$down] = $node;
        $this->nodes[$up]['shares']->give($member->id, null, $what, 1);
        $node['providers']->linked($this->nodes[$up]['fp']);
    }

    private function byFp(string $fp): ?string {
        foreach ($this->nodes as $name => $node) {
            if ($node['fp'] === $fp) {
                return $name;
            }
        }
        return null;
    }

    private function memberAt(string $up, string $down): Member {
        return $this->nodes[$down]['up'][$up]['member'] ?? throw new \LogicException($down . ' is not known to ' . $up);
    }

    /**
     * CallModel of $down at $up, as a stream.
     *
     * @param array<string, mixed> $params
     */
    private function over(string $up, string $down, array $params, ?Cancellation $cancellation): ModelCallStream {
        $stream = new ModelCallStream(cancellation: $cancellation);
        $server = $this->nodes[$up]['server'];
        $member = $this->memberAt($up, $down);
        async(static function () use ($stream, $server, $member, $params, $cancellation): void {
            try {
                $stream->complete($server->handle($member, A2a::CALL_MODEL, $params, static function (string $method, array $event) use ($stream): void {
                    if ($method === A2a::MODEL_DELTA) {
                        $stream->event($event);
                    }
                }, $cancellation));
            } catch (\Throwable $e) {
                $stream->fail($e);
            }
        })->ignore();
        return $stream;
    }

    /** A notice of $up to one it gives to: the receiver reads the list again. */
    private function told(string $up, int $principal, string $method): void {
        foreach ($this->nodes as $name => $node) {
            $link = $node['up'][$up] ?? null;
            if ($link !== null && $link['member']->id === $principal && $method === A2a::MODELS_CHANGED) {
                $providers = $node['providers'];
                $fp = $this->nodes[$up]['fp'];
                async(static fn() => $providers->changed($fp))->ignore();
            }
        }
    }

    private function ask(string $node, string $model, ?Cancellation $cancellation = null): \Mercurius\Llm\ChatResponse {
        return $this->nodes[$node]['router']->complete(new ChatRequest($model, [Message::user('hi')]), $cancellation);
    }

    private function head(): GatedLlm {
        $llm = $this->nodes['a']['llm'];
        self::assertNotNull($llm);
        return $llm;
    }

    /** A → B → C: A has the provider, B is given it by A and gives it on to C. */
    private function chain(bool $subscription = false): void {
        $this->node('a', true, $subscription);
        $this->node('b');
        $this->node('c');
        $this->give('a', 'b', 'openrouter');
        $this->give('b', 'c', 'peer-a');
    }

    public function testThirdAnswersWithFirstsModel(): void {
        $this->chain();
        $text = '';
        foreach ($this->nodes['c']['router']->stream(new ChatRequest('peer-b:peer-a:openrouter:a/opus', [Message::user('hi')])) as $event) {
            if ($event instanceof TextDelta) {
                $text .= $event->text;
            }
        }
        self::assertSame('Hello', $text, 'the answer came as a stream through the middle');
        self::assertSame('a/opus', $this->nodes['a']['llm']?->requests[0]->model);
    }

    public function testCostOfTheFirstReachesTheEnd(): void {
        $this->chain();
        $answer = $this->ask('c', 'peer-b:peer-a:openrouter:a/opus');
        self::assertSame(0.0, $answer->usage->costUsd);
        self::assertEqualsWithDelta(0.02, $answer->usage->remoteUsd ?? 0.0, 1e-9, 'what the head paid reaches the end');
        $usage = $this->nodes['b']['server']->handle($this->memberAt('b', 'c'), A2a::MODEL_USAGE, ['period' => 'day']);
        self::assertStringContainsString('0.02', (string) json_encode($usage), 'the middle counts for its receiver what the chain cost');
    }

    public function testSubscriptionAtTheHeadIsZeroEverywhere(): void {
        $this->chain(true);
        $answer = $this->ask('c', 'peer-b:peer-a:openrouter:a/opus');
        self::assertSame(0.0, $answer->usage->costUsd);
        self::assertSame(0.0, $answer->usage->remoteUsd ?? 0.0);
    }

    public function testAliasHidesTheChain(): void {
        $this->chain();
        $this->nodes['b']['shares']->alias('peer-a:openrouter:a/opus', 'opus');
        $this->nodes['c']['providers']->changed($this->nodes['b']['fp']);
        $list = (string) json_encode($this->nodes['b']['server']->handle($this->memberAt('b', 'c'), A2a::LIST_MODELS, []));
        self::assertStringNotContainsString('peer-a', $list);
        self::assertSame('Hello', $this->ask('c', 'peer-b:opus')->text);

        $this->head()->error = new LlmException(ErrorKind::Server, 'openrouter: upstream of peer-a broke');
        try {
            $this->ask('c', 'peer-b:opus');
            self::fail('the head failed');
        } catch (LlmException $e) {
            self::assertStringNotContainsString('peer-a', $e->getMessage());
            self::assertStringNotContainsString('openrouter', $e->getMessage());
        }
    }

    public function testLoopUnderAliasIsCaughtByPath(): void {
        $this->chain();
        $this->nodes['b']['shares']->alias('peer-a:openrouter:a/opus', 'opus');
        $this->nodes['c']['providers']->changed($this->nodes['b']['fp']);
        $this->nodes['c']['shares']->alias('peer-b:opus', 'opus');
        $this->give('c', 'a', 'peer-b');

        try {
            $this->ask('a', 'peer-c:opus');
            self::fail('a call that comes back to an agent it passed is refused');
        } catch (LlmException $e) {
            self::assertSame(508, $e->status, $e->getMessage());
        }
        self::assertNotNull($this->nodes['a']['pauses']->blocking(ModelRef::parse('peer-c:opus')), 'the model that loops is off the choice at the one who asked');
        self::assertSame([], $this->nodes['a']['llm']?->requests, 'the head is not called');
    }

    public function testFiveLinksWork(): void {
        $this->node('a', true);
        foreach (['b', 'c', 'd', 'e'] as $name) {
            $this->node($name);
        }
        $this->give('a', 'b', 'openrouter');
        $previous = 'a';
        foreach (['b', 'c', 'd'] as $i => $name) {
            $next = ['c', 'd', 'e'][$i];
            $this->nodes[$name]['shares']->alias(($previous === 'a' ? 'peer-a:openrouter:a/opus' : 'peer-' . $previous . ':opus'), 'opus');
            $this->give($name, $next, 'peer-' . $previous);
            $previous = $name;
        }
        self::assertSame('Hello', $this->ask('e', 'peer-d:opus')->text);
    }

    public function testCancelClimbsTheChain(): void {
        $this->chain();
        $llm = $this->nodes['a']['llm'];
        self::assertNotNull($llm);
        $llm->hold();
        $cancel = new DeferredCancellation();
        $call = async(fn() => $this->ask('c', 'peer-b:peer-a:openrouter:a/opus', $cancel->getCancellation()));
        delay(0.05);
        $cancel->cancel();
        try {
            $call->await();
        } catch (\Throwable) {
            // the call is stopped
        }
        delay(0.05);
        self::assertSame(1, $llm->cancelled, 'the provider of the head is stopped');
    }

    public function testRevokeInTheMiddle(): void {
        $this->chain();
        self::assertNotNull($this->nodes['c']['registry']->model('peer-b', 'peer-a:openrouter:a/opus'));

        // the head takes back what it gave the middle: the middle loses it, and so does its receiver
        $this->nodes['a']['shares']->take($this->memberAt('a', 'b')->id, null, 'openrouter');
        $this->nodes['a']['server']->changed($this->memberAt('a', 'b')->id, null);
        delay(0.05);
        self::assertNull($this->nodes['b']['registry']->model('peer-a', 'openrouter:a/opus'));
        self::assertNull($this->nodes['c']['registry']->model('peer-b', 'peer-a:openrouter:a/opus'));
    }

    public function testFailureAtTheHeadKeepsKindAndReset(): void {
        $this->chain();
        $reset = time() + 3600;
        $this->head()->error = new LlmException(ErrorKind::RateLimited, 'openrouter key sk-or-1 window used up', 429, null, null, $reset);
        try {
            $this->ask('c', 'peer-b:peer-a:openrouter:a/opus');
            self::fail('the head failed');
        } catch (LlmException $e) {
            self::assertSame(ErrorKind::RateLimited, $e->kind);
            self::assertSame($reset, $e->resetsAt);
            self::assertStringNotContainsString('sk-or-1', $e->getMessage());
        }
        $pause = $this->nodes['c']['pauses']->blocking(ModelRef::parse('peer-b:peer-a:openrouter:a/opus'));
        self::assertSame($reset, $pause['until'] ?? null, 'the model waits at the end of the chain until the same time');
    }

    public function testMiddleLimitAppliesToItsReceiver(): void {
        $this->chain();
        $this->nodes['b']['shares']->limit($this->memberAt('b', 'c')->id, null, 0.001, null, 'day');
        try {
            $this->ask('c', 'peer-b:peer-a:openrouter:a/opus');
            self::fail('the limit of the middle for its receiver holds');
        } catch (LlmException $e) {
            self::assertSame(429, $e->status);
        }
        self::assertNotNull($this->nodes['c']['pauses']->blocking(ModelRef::parse('peer-b:x')), 'the receiver waits for its next period at the middle');
        self::assertNull($this->nodes['b']['pauses']->blocking(ModelRef::parse('peer-a:openrouter:a/opus')), 'the middle itself is not held at the head');
    }
}
