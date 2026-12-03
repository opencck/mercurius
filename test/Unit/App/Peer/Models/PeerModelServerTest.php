<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer\Models;

use Amp\DeferredCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use Mercurius\Llm\Usage;
use Mercurius\Peer\A2a;
use Mercurius\Peer\Models\ModelCallError;
use OpenCCK\App\Agent\Model\ProviderPauses;
use OpenCCK\App\Agent\Model\ProviderRegistry;
use OpenCCK\App\Peer\Models\ModelCalls;
use OpenCCK\App\Peer\Models\ModelLedger;
use OpenCCK\App\Peer\Models\ModelShares;
use OpenCCK\App\Peer\Models\PeerModelServer;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Infrastructure\Llm\ProviderRouter;
use OpenCCK\Test\Support\GatedLlm;
use OpenCCK\Test\Support\InMemoryLlmCallRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryModelStores;
use OpenCCK\Test\Support\InMemoryPeerModelShares;

use function Amp\async;
use function Amp\delay;

/**
 * The giving side of the models of neighbours: the list, a call of a text model and its admission, repeats, limits,
 * pauses, cancellation and the account.
 *
 * spec: brief/network.md#отдающая-сторона
 */
final class PeerModelServerTest extends AsyncTestCase {
    private const ME = 'SHA256:' . 'aa00aa00aa00aa00aa00aa00aa00aa00aa00aa00aa00aa00aa00aa00aa00aa00';
    private InMemoryPeerModelShares $store;
    private InMemoryModelStores $catalog;
    private ModelShares $shares;
    private ModelLedger $ledger;
    private GatedLlm $llm;
    private ProviderPauses $pauses;
    private InMemoryLlmCallRepository $llmCalls;
    private PeerModelServer $server;
    private Member $north;
    private Member $east;
    /** @var list<array{int, string}> */
    private array $told = [];

    protected function setUp(): void {
        parent::setUp();
        $this->setTimeout(10);
        $this->store = new InMemoryPeerModelShares();
        $this->catalog = new InMemoryModelStores();
        $members = new InMemoryMemberRepository();
        $members->ensureOwner('telegram', '42', 'Owner');
        $this->north = $members->createAgent('north', Role::of('guests'));
        $this->east = $members->createAgent('east', Role::of('guests'));
        $this->catalog->replace('openrouter', [new ModelInfo('a/opus', 'Opus', 200000, 0.000003, 0.000015, ['text'], ['text'], ['tools'], 4000)]);
        $this->catalog->replace('claude', [new ModelInfo('claude-opus-5', 'Claude Opus', 200000, null, null, ['text'], ['text'], ['tools'])]);
        $this->shares = new ModelShares($this->store, $this->catalog, static fn(): array => ['openrouter', 'claude'], new ProviderRegistry(), $members);
        $this->ledger = new ModelLedger($this->store, $this->shares);
        $this->llm = new GatedLlm();
        $this->pauses = new ProviderPauses();
        $this->llmCalls = new InMemoryLlmCallRepository();
        $this->server = $this->serverWith(new ModelCalls());
    }

    private function serverWith(ModelCalls $calls, float $alive = 15.0): PeerModelServer {
        $router = new ProviderRouter(['openrouter' => $this->llm, 'claude' => $this->llm], null, $this->pauses);
        return new PeerModelServer($this->shares, $this->ledger, $calls, $router, $this->store, self::ME, $this->pauses, $this->llmCalls,
            function (int $principal, string $method): void {
                $this->told[] = [$principal, $method];
            }, $alive);
    }

    /** @return array<array-key, mixed> */
    private static function arr(mixed $value): array {
        self::assertIsArray($value);
        return $value;
    }

    /**
     * @param list<string> $path
     * @return array<string, mixed>
     */
    private static function call(string $key, string $model = 'openrouter:a/opus', array $path = [], bool $stream = true): array {
        return ['call' => $key, 'model' => $model, 'kind' => 'chat', 'stream' => $stream, 'path' => $path,
            'request' => ['messages' => [['role' => 'user', 'content' => 'secret question']], 'session' => 's1']];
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

    public function testEmptyListWithoutGrants(): void {
        $list = $this->server->handle($this->north, A2a::LIST_MODELS, []);
        self::assertSame([], $list['models']);
        self::assertNull(self::arr($list['limit'])['usd']);
    }

    public function testListNamesAliasAndLimit(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->shares->alias('openrouter:a/opus', 'opus');
        $this->shares->limit($this->north->id, null, 5.0, null, 'week');
        $list = $this->server->handle($this->north, A2a::LIST_MODELS, []);
        $models = self::arr($list['models']);
        self::assertSame(['opus'], array_map(static fn(mixed $m): mixed => self::arr($m)['id'], $models));
        self::assertSame('key', self::arr($models[0])['paid']);
        $limit = self::arr($list['limit']);
        self::assertSame([5.0, 'week'], [$limit['usd'], $limit['period']]);
        self::assertIsInt($limit['resetsAt']);
    }

    public function testCallStreamsAndSettles(): void {
        $this->shares->give($this->north->id, null, 'openrouter:a/opus', 1);
        $this->shares->alias('openrouter:a/opus', 'opus');
        $notices = [];
        $result = $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1', 'opus'), static function (string $method, array $params) use (&$notices): void {
            $notices[] = [$method, $params];
        });

        self::assertSame([[A2a::MODEL_DELTA, ['call' => 'k1', 'n' => 1, 'text' => 'Hel']], [A2a::MODEL_DELTA, ['call' => 'k1', 'n' => 2, 'text' => 'lo']]], $notices);
        self::assertSame('Hello', $result['text']);
        self::assertSame('opus', $result['model'], 'named as the receiver calls it');
        self::assertSame(['input' => 10, 'output' => 5, 'cacheRead' => 0, 'cacheWrite' => 0, 'reasoning' => 0], $result['usage']);
        self::assertSame(0.002, $result['usd']);
        self::assertSame('a/opus', $this->llm->requests[0]->model, 'the model behind the alias is called');
        self::assertSame('done', $this->store->callOf($this->north->id, 'k1'));
        self::assertSame(15, $this->ledger->state($this->north)['usedTokens']);
        self::assertStringNotContainsString('secret question', serialize($this->store), 'the text of a request is not kept');
        self::assertSame(['peer', 'openrouter:a/opus', 0.002], [$this->llmCalls->calls[0]->purpose, $this->llmCalls->calls[0]->model, $this->llmCalls->calls[0]->costUsd]);
    }

    public function testNoGrant(): void {
        $this->refused('no_grant', fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1')));
        $this->shares->give($this->east->id, null, 'openrouter', 1);
        $e = $this->refused('no_grant', fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1')));
        self::assertSame(A2a::ERR_NO_GRANT, $e->rpcCode);
        self::assertSame([], $this->llm->requests);
    }

    public function testUnknownModelUnderAlias(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->shares->alias('openrouter:a/opus', 'opus');
        $this->refused('no_grant', fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1', 'openrouter:a/opus')));
    }

    public function testLoopByFingerprint(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $e = $this->refused('loop', fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1', 'openrouter:a/opus', ['SHA256:other', self::ME])));
        self::assertSame(A2a::ERR_LOOP, $e->rpcCode);
        self::assertSame([], $this->llm->requests);
        // spec: brief/network.md#расход-и-стоимость-моделей-соседа — refusals by reason, for the metrics
        self::assertSame(['loop' => 1], $this->server->refusals());
    }

    public function testPathLongerThan64(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $path = array_map(static fn(int $i): string => 'SHA256:' . $i, range(1, A2a::PATH_MAX + 1));
        $this->refused('loop', fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1', 'openrouter:a/opus', $path)));
        self::assertNotEmpty($this->server->handle($this->north, A2a::CALL_MODEL, self::call('k2', 'openrouter:a/opus', array_slice($path, 0, A2a::PATH_MAX))));
    }

    public function testRepeatJoinsRunningCall(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->llm->hold();
        $first = async(fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1')));
        delay(0.01);
        $second = async(fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1')));
        delay(0.01);
        self::assertSame(['state' => 'working'], $this->server->handle($this->north, A2a::GET_MODEL_CALL, ['call' => 'k1']));
        $this->llm->release();
        self::assertSame($first->await(), $second->await());
        self::assertCount(1, $this->llm->requests);
    }

    public function testRepeatGetsKeptResult(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $first = $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1'));
        self::assertSame($first, $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1')));
        self::assertSame($first, $this->server->handle($this->north, A2a::GET_MODEL_CALL, ['call' => 'k1']));
        self::assertCount(1, $this->llm->requests);
        self::assertSame(15, $this->ledger->state($this->north)['usedTokens'], 'charged once');
        $this->refused('gone', fn() => $this->server->handle($this->north, A2a::GET_MODEL_CALL, ['call' => 'never']));
    }

    public function testRepeatAfterRestartIsLost(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1'));
        $restarted = $this->serverWith(new ModelCalls());
        $this->refused('lost', fn() => $restarted->handle($this->north, A2a::CALL_MODEL, self::call('k1')));
        $this->refused('lost', fn() => $restarted->handle($this->north, A2a::GET_MODEL_CALL, ['call' => 'k1']));
        self::assertCount(1, $this->llm->requests);
        self::assertSame(15, $this->ledger->state($this->north)['usedTokens']);
    }

    public function testNinthConcurrentIsBusy(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->llm->hold();
        $running = [];
        for ($i = 1; $i <= ModelCalls::CONCURRENT; $i++) {
            $running[] = async(fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k' . $i)));
        }
        delay(0.02);
        $e = $this->refused('busy', fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k9')));
        self::assertSame(A2a::ERR_BUSY, $e->rpcCode);
        self::assertNotNull($e->retryAfter);
        $this->shares->give($this->east->id, null, 'openrouter', 1);
        $running[] = async(fn() => $this->server->handle($this->east, A2a::CALL_MODEL, self::call('k9')));
        delay(0.02);
        $this->llm->release();
        foreach ($running as $call) {
            $call->await();
        }
        self::assertCount(ModelCalls::CONCURRENT + 1, $this->llm->requests, 'another participant has its own count');
    }

    public function test301stInMinuteIsBusy(): void {
        $now = 1000.0;
        $calls = new ModelCalls(static function () use (&$now): float {
            return $now;
        });
        for ($i = 1; $i <= ModelCalls::RATE; $i++) {
            self::assertNull($calls->admit($this->north->id, 'k' . $i));
            $calls->finish($this->north->id, 'k' . $i, ['ok' => true]);
            $now += 0.1;
        }
        try {
            $calls->admit($this->north->id, 'over');
            self::fail('301st in a minute');
        } catch (ModelCallError $e) {
            self::assertSame('busy', $e->reason);
            self::assertGreaterThanOrEqual(1.0, $e->retryAfter);
        }
        $now += 61.0;
        self::assertNull($calls->admit($this->north->id, 'later'));
    }

    public function testPausedProviderIsNotCalled(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->pauses->pause('openrouter:a/opus', time() + 3600, ProviderPauses::LIMIT);
        $e = $this->refused('paused', fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1')));
        self::assertGreaterThan(time(), $e->resetsAt);
        self::assertSame([], $this->llm->requests);
        self::assertSame(0, $this->ledger->state($this->north)['usedTokens']);
        self::assertSame('failed', $this->store->callOf($this->north->id, 'k1'), 'the reserve is given back');
    }

    public function testProviderErrorKeepsKindNotWords(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->llm->error = new LlmException(ErrorKind::RateLimited, 'secret-model-name is busy', 429, 30.0, null, time() + 600);
        // a window used up with its time: the receiver pauses the model until then
        $e = $this->refused('paused', fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1')));
        self::assertSame(['rate_limited', 30.0], [$e->kind, $e->retryAfter]);
        self::assertGreaterThan(time(), $e->resetsAt);
        self::assertStringNotContainsString('secret-model-name', $e->getMessage() . json_encode($e->data(), JSON_THROW_ON_ERROR));
        self::assertSame('failed', $this->store->callOf($this->north->id, 'k1'));
    }

    public function testLostSignInIsPausedOfItsKind(): void {
        // spec: brief/network.md#пограничные-случаи-провайдер-и-отдающий — the giver pauses its subscription by its own
        //       rules; the neighbour hears a pause of the kind Auth, not a throttle to repeat
        $this->shares->give($this->north->id, null, 'claude', 1);
        $this->llm->error = new LlmException(ErrorKind::Auth, 'token expired', 401);
        $e = $this->refused('paused', fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1', 'claude:claude-opus-5')));
        self::assertSame('auth', $e->kind);
        self::assertGreaterThan(time(), $e->resetsAt);
    }

    public function testThrottleIsNotAPause(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->llm->error = new LlmException(ErrorKind::RateLimited, 'slow down', 429, 5.0);
        $e = $this->refused(null, fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1')));
        self::assertSame(['rate_limited', 5.0, null], [$e->kind, $e->retryAfter, $e->resetsAt]);
    }

    public function testTooLongRequestKeepsItsKind(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->llm->error = new LlmException(ErrorKind::ContextLength, 'too long', 400);
        $e = $this->refused(null, fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1')));
        self::assertSame('context_length', $e->kind);
    }

    public function testBrokenStreamChargesWhatWasCounted(): void {
        // spec: brief/network.md#пограничные-случаи-провайдер-и-отдающий — the provider broke off mid-answer: the pieces
        //       that went out are charged by this agent's count, not dropped
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->llm->chunks = [str_repeat('x', 400)];
        $this->llm->error = new LlmException(ErrorKind::Network, 'reset', null);
        $e = $this->refused(null, fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1')));
        self::assertSame('network', $e->kind);
        $state = $this->ledger->state($this->north);
        self::assertGreaterThanOrEqual(100, $state['usedTokens'], 'the answer so far: 400 characters');
        self::assertGreaterThan(0.0, $state['usedUsd']);
        self::assertSame('failed', $this->store->callOf($this->north->id, 'k1'));
    }

    public function testFailureBeforeAnyPieceChargesNothing(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->llm->chunks = [];
        $this->llm->error = new LlmException(ErrorKind::RateLimited, 'slow down', 429, 5.0);
        $this->refused(null, fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1')));
        self::assertSame(0, $this->ledger->state($this->north)['usedTokens']);
    }

    public function testRevokedMidStreamChargesWhatWasCounted(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->llm->chunks = [str_repeat('x', 400)];
        $this->llm->hold();
        $call = async(fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1')));
        delay(0.01);
        $this->server->revoked($this->north->id);
        $this->refused('revoked', static fn() => $call->await());
        self::assertGreaterThanOrEqual(100, $this->ledger->state($this->north)['usedTokens']);
    }

    public function testCancelStopsProvider(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->llm->hold();
        $call = async(fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1')));
        delay(0.01);
        self::assertSame(['cancelled' => true], $this->server->handle($this->north, A2a::CANCEL_MODEL_CALL, ['call' => 'k1']));
        try {
            $call->await();
            self::fail('cancelled');
        } catch (ModelCallError $e) {
            self::assertNotSame('', $e->getMessage());
        }
        self::assertSame(1, $this->llm->cancelled);
        self::assertSame('failed', $this->store->callOf($this->north->id, 'k1'));
    }

    public function testClosedLinkStopsProvider(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->llm->hold();
        $gone = new DeferredCancellation();
        $call = async(fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1'), null, $gone->getCancellation()));
        delay(0.01);
        $gone->cancel();
        try {
            $call->await();
            self::fail('the link is gone');
        } catch (ModelCallError) {
            self::assertSame(1, $this->llm->cancelled);
        }
    }

    public function testTakenGrantStopsItsCallsOnly(): void {
        // spec: brief/network.md#пограничные-случаи-провайдер-и-отдающий — a grant taken mid-call stops the call
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->shares->give($this->north->id, null, 'claude', 1);
        $this->llm->hold();
        $call = async(fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1')));
        delay(0.01);

        $this->shares->take($this->north->id, null, 'claude');
        self::assertSame(0, $this->server->changed($this->north->id, null), 'another model was taken: the call goes on');
        $this->shares->take($this->north->id, null, 'openrouter');
        self::assertSame(1, $this->server->changed($this->north->id, null));

        $this->refused('revoked', static fn() => $call->await());
        self::assertSame(1, $this->llm->cancelled);
    }

    public function testRoleOrCatalogChangeTellsButLetsCallsFinish(): void {
        // spec: brief/network.md#пограничные-случаи-провайдер-и-отдающий — a new role or a model gone from a catalog: the
        //       list is read again, a running call of the former model is carried through
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->llm->hold();
        $call = async(fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1')));
        delay(0.01);
        $this->shares->take($this->north->id, null, 'openrouter');

        self::assertSame(0, $this->server->changed(null, null, stop: false));
        self::assertContains([$this->north->id, A2a::MODELS_CHANGED], $this->told);
        $this->llm->release();
        self::assertSame('Hello', self::arr($call->await())['text'] ?? null);
    }

    public function testAliasSetMidCallLetsItFinish(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->llm->hold();
        $call = async(fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1')));
        delay(0.01);

        $this->shares->alias('openrouter:a/opus', 'opus');
        self::assertSame(0, $this->server->changed(null, null), 'the same model under another name');
        $this->llm->release();

        self::assertSame('Hello', self::arr($call->await())['text'] ?? null);
        self::assertSame('done', $this->store->callOf($this->north->id, 'k1'));
    }

    public function testRevokeMidCallStops(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->llm->hold();
        $call = async(fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1')));
        delay(0.01);
        self::assertSame(1, $this->server->revoked($this->north->id));
        $this->refused('revoked', static fn() => $call->await());
        self::assertSame(1, $this->llm->cancelled);
    }

    public function testLimitMidStreamIsFinished(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->shares->limit($this->north->id, null, null, 8000);
        $this->llm->usage = new Usage(7000, 900, 0, 0, 0, 0.1);
        $result = $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1'));
        self::assertSame('Hello', $result['text'], 'the call that was let in goes to its end');
        $e = $this->refused('limit', fn() => $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k2')));
        self::assertSame(A2a::ERR_LIMIT, $e->rpcCode);
        self::assertNotNull($e->resetsAt);
    }

    /**
     * spec: brief/network.md#расход-и-стоимость-моделей-соседа — the tokens of a call are its whole request and answer:
     * the part a provider read from its cache counts too, as the receiver counts it and as the reserve does
     */
    public function testCachedPartOfTheRequestCounts(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->llm->usage = new Usage(800, 100, 30000, 200, 0, 0.0);
        $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1'));

        $usage = (string) json_encode($this->server->handle($this->north, A2a::MODEL_USAGE, ['period' => 'day']));
        self::assertStringContainsString('"tokens":31100', $usage);
    }

    public function testAliveWhileTheModelThinks(): void {
        $server = $this->serverWith(new ModelCalls(), 0.02);
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->llm->chunks = [];
        $this->llm->hold();
        $notices = [];
        $notify = static function (string $method, array $params) use (&$notices): void {
            $notices[] = $params;
        };
        $call = async(fn() => $server->handle($this->north, A2a::CALL_MODEL, self::call('k1'), $notify));
        delay(0.09);
        $this->llm->release();
        $call->await();
        self::assertGreaterThanOrEqual(2, count($notices));
        self::assertSame(['call' => 'k1', 'alive' => true], $notices[0]);
        $count = count($notices);
        delay(0.05);
        self::assertCount($count, $notices, 'no sign of life after the end');
    }

    public function testSubscriptionCostsZero(): void {
        $this->shares->give($this->north->id, null, 'claude', 1);
        $result = $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1', 'claude:claude-opus-5'));
        self::assertSame([0.0, 'none'], [$result['usd'], $result['paid']]);
        self::assertSame(0.0, $this->ledger->state($this->north)['usedUsd']);
    }

    public function testCacheKeyOfTheParticipant(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->shares->give($this->east->id, null, 'openrouter', 1);
        $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1'));
        $this->server->handle($this->east, A2a::CALL_MODEL, self::call('k1'));
        self::assertSame([], $this->llm->requests[0]->extra, 'OpenRouter is not routed by a key: no key is set');
    }

    public function testModelUsageOfTheCaller(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->shares->give($this->east->id, null, 'openrouter', 1);
        $this->shares->alias('openrouter:a/opus', 'opus');
        $this->server->handle($this->north, A2a::CALL_MODEL, self::call('k1', 'opus'));
        $this->server->handle($this->east, A2a::CALL_MODEL, self::call('k1', 'opus'));
        $this->server->handle($this->east, A2a::CALL_MODEL, self::call('k2', 'opus'));
        $usage = $this->server->handle($this->north, A2a::MODEL_USAGE, ['period' => 'day']);
        self::assertSame('day', $usage['period']);
        self::assertSame([['model' => 'opus', 'calls' => 1, 'tokens' => 15, 'usd' => 0.002]], $usage['models']);
        self::assertSame(15, self::arr($usage['limit'])['usedTokens']);
    }

    public function testChangedTellsTheRole(): void {
        $this->server->changed(null, 'guests');
        self::assertSame([[$this->north->id, A2a::MODELS_CHANGED], [$this->east->id, A2a::MODELS_CHANGED]], $this->told);
    }

    public function testOtherKindsWaitForTheirTurn(): void {
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $params = ['kind' => 'vision'] + self::call('k1');
        $this->refused('no_grant', fn() => $this->server->handle($this->north, A2a::CALL_MODEL, $params));
    }
}
