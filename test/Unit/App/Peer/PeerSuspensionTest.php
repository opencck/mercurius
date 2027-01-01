<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer;

use Amp\Cancellation;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use Amp\PHPUnit\AsyncTestCase;
use DomainException;
use Mercurius\Peer\A2aClient;
use Mercurius\Peer\AgentIdentity;
use OpenCCK\App\Peer\PeerNetwork;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Peer\A2aTask;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryPeerRepository;
use OpenCCK\Test\Support\InMemorySecretRepository;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

/** spec: brief/network.md#приостановка-соседа */
final class PeerSuspensionTest extends AsyncTestCase {
    private const URL = 'https://follower.example';

    private AgentStack $stack;
    private Member $agentOwner;
    private Vault $vault;
    private InMemoryPeerRepository $peers;
    private AgentIdentity $pinned;
    /** who answers at the address now */
    private AgentIdentity $there;
    /** @var list<string> the tokens that went out */
    public array $tokens = [];
    /** @var list<string> */
    private array $told = [];

    protected function setUp(): void {
        parent::setUp();
        $this->stack = new AgentStack(new ScriptedLlm([]));
        $this->agentOwner = $this->stack->members->ensureAgentOwner('telegram', '7', 'Owner');
        $this->vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $this->vault->put('entrance', 'token', 'entrance-token', $this->agentOwner);
        $this->peers = new InMemoryPeerRepository();
        $this->pinned = AgentIdentity::generate();
        $this->there = $this->pinned;
    }

    /** Another PeerNetwork over the same base: a restart. */
    private function network(): PeerNetwork {
        $wire = new class (fn(): AgentIdentity => $this->there, function (string $token): void {
            $this->tokens[] = $token;
        }) implements DelegateHttpClient {
            /**
             * @param \Closure(): AgentIdentity $key
             * @param \Closure(string): void $seen
             */
            public function __construct(private readonly \Closure $key, private readonly \Closure $seen) {}

            public function request(Request $request, Cancellation $cancellation): Response {
                $key = ($this->key)();
                $token = $request->getHeader('authorization');
                if ($token === null) {
                    parse_str($request->getUri()->getQuery(), $query);
                    $nonce = isset($query['nonce']) && is_string($query['nonce']) ? $query['nonce'] : '';
                    $card = ['name' => 'F', 'mercurius' => ['publicKey' => $key->publicKey, 'proof' => $key->sign(AgentIdentity::cardProofData($nonce, 'https://follower.example'))]];
                    return new Response('1.1', 200, null, [], json_encode($card, JSON_THROW_ON_ERROR), $request);
                }
                ($this->seen)($token);
                $body = '{"result":{"task":{"id":"t1","status":{"state":"TASK_STATE_WORKING"}}}}';
                return new Response('1.1', 200, null, ['x-a2a-signature' => $key->sign(AgentIdentity::responseData($request->getHeader('x-a2a-nonce') ?? '', $body))], $body, $request);
            }
        };
        $me = AgentIdentity::generate();
        $network = new PeerNetwork($this->peers, $this->stack->members, $this->vault, new A2aClient(new HttpClient($wire, []), $me), $this->stack->conversations, $this->stack->transcript, $this->stack->messenger, 'https://leader.example', new NullLogger(), $me, fn(): Member => $this->agentOwner);
        $network->useOwnerNotices(function (Member $to, string $text): void {
            $this->told[] = $text;
        });
        return $network;
    }

    private function suspended(): PeerNetwork {
        $this->peers->addPeer('follower', self::URL, 'entrance', $this->pinned->publicKey, null);
        $this->there = AgentIdentity::generate();
        $network = $this->network();
        self::assertRefused(static fn() => $network->directoryOf('follower'));
        return $network;
    }

    /** @param \Closure(): mixed $call */
    private static function assertRefused(\Closure $call): string {
        try {
            $call();
        } catch (DomainException $e) {
            return $e->getMessage();
        }
        self::fail('not refused');
    }

    public function testAnotherKeySuspendsThePeerAndTheAgentOwnerHearsOnce(): void {
        $network = $this->suspended();
        self::assertRefused(static fn() => $network->directoryOf('follower'));

        self::assertTrue($this->peers->peer('follower')?->suspended());
        self::assertCount(1, $this->told);
        self::assertStringContainsString('/peer add follower ' . self::URL, $this->told[0]);
        self::assertStringNotContainsString('entrance-token', $this->told[0]);
        self::assertStringContainsString('⛔ follower', $network->linksText());
    }

    public function testASuspendedPeerGetsNoTokenByAnyWayAndAfterARestart(): void {
        $this->suspended();
        $sent = count($this->tokens);
        $network = $this->network();
        $card = ['mercurius' => ['transport' => 'ws', 'ws' => 'wss://follower.example/a2a/ws']];
        $this->peers->addPeer('follower', self::URL, 'entrance', $this->pinned->publicKey, $card);
        $this->peers->setKeep('follower', true);
        $out = $this->peers->addOutgoing('follower', 't1', $this->agentOwner->id, 'telegram', '7', 'x', A2aTask::WORKING);

        self::assertStringContainsString('приостановлен', self::assertRefused(static fn() => $network->open('follower')));
        self::assertRefused(static fn() => $network->directoryOf('follower'));
        self::assertRefused(fn() => $network->delegate($this->agentOwner, 'follower', 'x', 'telegram', '7', 0, []));
        self::assertNull($network->reach($this->pinned->fingerprint()), 'models and their files go by it');
        $network->keepAlive();
        $network->poll();

        self::assertCount($sent, $this->tokens);
        self::assertSame(A2aTask::FAILED, $this->peers->findOutgoing($out->id)?->state);
        self::assertCount(1, $this->told);
    }

    public function testOnlyAddingAgainEndsIt(): void {
        $network = $this->suspended();
        $this->there = $this->pinned;
        self::assertRefused(static fn() => $network->directoryOf('follower'));

        $network->add($this->agentOwner, 'follower', self::URL, 'entrance');

        self::assertFalse($this->peers->peer('follower')?->suspended());
        $network->directoryOf('follower');
    }

    /** An answer that came late, to the key pinned before, does not suspend the peer paired again. */
    public function testALateAnswerToTheOldKeySuspendsNothing(): void {
        $this->peers->addPeer('follower', self::URL, 'entrance', AgentIdentity::generate()->publicKey, null);

        self::assertFalse($this->peers->suspendPeer('follower', $this->pinned->publicKey, 'key_mismatch'));
    }

    public function testTheTokenOfAPeerIsRevealedInOnePlace(): void {
        $source = (string) file_get_contents(__DIR__ . '/../../../../src/App/Peer/PeerNetwork.php');

        self::assertSame(1, substr_count($source, 'reveal($peer->secret'));
    }
}
