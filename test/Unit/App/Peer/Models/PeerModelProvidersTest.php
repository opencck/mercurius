<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer\Models;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use Mercurius\Peer\A2aClient;
use Mercurius\Peer\A2aSocket;
use Mercurius\Peer\AgentIdentity;
use Mercurius\Peer\Models\PeerModelList;
use OpenCCK\App\Agent\Model\ProviderRegistry;
use OpenCCK\App\Peer\A2aServer;
use OpenCCK\App\Peer\Models\ModelCalls;
use OpenCCK\App\Peer\Models\ModelLedger;
use OpenCCK\App\Peer\Models\ModelShares;
use OpenCCK\App\Peer\Models\PeerModelProviders;
use OpenCCK\App\Peer\Models\PeerModelServer;
use OpenCCK\App\Peer\PeerNetwork;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Infrastructure\Llm\ProviderRouter;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\GatedLlm;
use OpenCCK\Test\Support\InMemoryModelStores;
use OpenCCK\Test\Support\InMemoryPeerModels;
use OpenCCK\Test\Support\InMemoryPeerModelShares;
use OpenCCK\Test\Support\InMemoryPeerRepository;
use OpenCCK\Test\Support\InMemorySecretRepository;
use OpenCCK\Test\Support\InProcessA2aChannel;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

use function Amp\async;
use function Mercurius\I18n\t;

/**
 * The provider of a neighbour at the receiving side: it appears when the connection opens, is known after a restart,
 * goes unavailable with the connection, and its list is read anew when the neighbour says it changed.
 *
 * spec: brief/network.md#принимающая-сторона
 */
final class PeerModelProvidersTest extends AsyncTestCase {
    private const FOLLOWER = 'https://follower.example';
    private AgentIdentity $leaderKey;
    private AgentIdentity $followerKey;
    private ModelShares $shares;
    private InMemoryModelStores $followerCatalog;
    private int $leaderId;
    private ?A2aSocket $socket = null;
    private ProviderRegistry $registry;
    private InMemoryModelStores $catalog;
    private InMemoryPeerModels $store;
    /** @var array<string, array{name: string, declares: bool}> */
    private array $neighbours = [];
    /** @var array<string, PeerModelList> lists given without a neighbour: by fingerprint */
    private array $scripted = [];
    private int $asked = 0;
    /** @var list<string> */
    private array $http = [];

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
        $this->followerCatalog = new InMemoryModelStores();
        $this->followerCatalog->replace('openrouter', [new ModelInfo('a/opus', 'Opus', 200000, 0.000003, 0.000015, ['text'], ['text'], ['tools'], 4000)]);
        $this->shares = new ModelShares($store, $this->followerCatalog, static fn(): array => ['openrouter'], new ProviderRegistry(), $follower->principals);
        $server->useModels(new PeerModelServer($this->shares, new ModelLedger($store, $this->shares), new ModelCalls(), new ProviderRouter(['openrouter' => new GatedLlm()]), $store, $this->followerKey->fingerprint()));

        [$leaderEnd, $followerEnd] = InProcessA2aChannel::pair();
        async(static fn() => $server->serveSocket($followerEnd, 5.0))->ignore();
        $this->socket = A2aSocket::open($leaderEnd, $this->leaderKey, $this->followerKey->publicKey, audience: self::FOLLOWER);

        $this->registry = new ProviderRegistry();
        $this->catalog = new InMemoryModelStores();
        $this->store = new InMemoryPeerModels();
        $this->neighbours = [$this->followerKey->fingerprint() => ['name' => 'north', 'declares' => true]];
    }

    private function providers(?ProviderRegistry $registry = null): PeerModelProviders {
        $client = new A2aClient(new \Amp\Http\Client\HttpClient(new \OpenCCK\Test\Support\FakeHttpClient(), []), $this->leaderKey);
        return new PeerModelProviders(
            $registry ?? $this->registry,
            $this->catalog,
            $this->store,
            fn(string $fingerprint): ?array => $this->neighbours[$fingerprint] ?? null,
            function (string $fingerprint) use ($client): PeerModelList {
                ++$this->asked;
                return $this->scripted[$fingerprint] ?? $client->models($this->socket ?? throw new \RuntimeException('no connection'));
            },
            fn(): array => $this->http,
        );
    }

    private function follower(): string {
        return $this->followerKey->fingerprint();
    }

    public function testProviderAppearsOnLink(): void {
        $this->shares->give($this->leaderId, null, 'openrouter', 1);
        $this->providers()->linked($this->follower());

        self::assertSame(ProviderRegistry::PEER, $this->registry->source('peer-north'));
        self::assertTrue($this->registry->isAvailable('peer-north'));
        self::assertNotNull($this->registry->model('peer-north', 'openrouter:a/opus', 'chat'));
        $info = $this->catalog->find(ModelRef::parse('peer-north:openrouter:a/opus'));
        self::assertNotNull($info);
        self::assertSame(200000, $info->contextLength);
        self::assertSame(0.000003, round($info->inputPricePerToken ?? 0.0, 9), 'the price for the choice is the one of the neighbour');
        self::assertTrue($info->supportsTools());
        self::assertCount(1, $this->store->all()[$this->follower()]['models'] ?? []);
    }

    public function testKnownAfterRestart(): void {
        $this->shares->give($this->leaderId, null, 'openrouter', 1);
        $this->providers()->linked($this->follower());

        $registry = new ProviderRegistry();
        $this->providers($registry)->atStart();

        self::assertSame(ProviderRegistry::PEER, $registry->source('peer-north'));
        self::assertFalse($registry->isAvailable('peer-north'));
        self::assertSame(t('peer.models.no_link'), $registry->reason('peer-north'));
        self::assertNotNull($registry->model('peer-north', 'openrouter:a/opus'));
    }

    public function testUnlinkSuspendsAndRelinkRestores(): void {
        $this->shares->give($this->leaderId, null, 'openrouter', 1);
        $providers = $this->providers();
        $providers->linked($this->follower());
        $providers->unlinked($this->follower());
        self::assertFalse($this->registry->isAvailable('peer-north'));
        self::assertSame(t('peer.models.no_link'), $this->registry->reason('peer-north'));

        $providers->linked($this->follower());
        self::assertTrue($this->registry->isAvailable('peer-north'));
    }

    public function testRemovedPeerDropsProvider(): void {
        $this->shares->give($this->leaderId, null, 'openrouter', 1);
        $providers = $this->providers();
        $providers->linked($this->follower());
        $providers->removed($this->follower());

        self::assertNull($this->registry->source('peer-north'));
        self::assertSame([], $this->store->all());
        self::assertNull($providers->fingerprintOf('peer-north'));
    }

    /**
     * spec: brief/network.md#цепочки-моделей — reading an empty list again is no change: a change here tells the
     * neighbours, and two agents that tell each other must not answer each other without end
     */
    public function testEmptyListReadAgainIsNoChange(): void {
        $this->shares->give($this->leaderId, null, 'openrouter', 1);
        $providers = $this->providers();
        $providers->linked($this->follower());
        $this->shares->take($this->leaderId, null, 'openrouter');
        /** @var \ArrayObject<int, true> $changes */
        $changes = new \ArrayObject();
        $this->registry->onChange(static function () use ($changes): void {
            $changes->append(true);
        });

        $providers->changed($this->follower());
        self::assertCount(1, $changes, 'the models went: one change');
        self::assertFalse($this->registry->isAvailable('peer-north'));
        self::assertSame(t('peer.models.none_given'), $this->registry->reason('peer-north'));

        $providers->changed($this->follower());
        $providers->changed($this->follower());
        self::assertCount(1, $changes, 'the same empty list read again changes nothing');
    }

    public function testChangedRereadsList(): void {
        $this->shares->give($this->leaderId, null, 'openrouter', 1);
        $providers = $this->providers();
        $providers->linked($this->follower());
        $this->followerCatalog->replace('openrouter', [new ModelInfo('a/sonnet', 'Sonnet', 100000, 0.000001, 0.000005, ['text'], ['text'], ['tools'])]);

        $providers->changed($this->follower());

        self::assertNull($this->registry->model('peer-north', 'openrouter:a/opus'), 'what the neighbour no longer gives is not found');
        self::assertNotNull($this->registry->model('peer-north', 'openrouter:a/sonnet'));
    }

    public function testHostileListIsFiltered(): void {
        $models = [['id' => 'a,b', 'kind' => 'chat'], ['id' => 'a b', 'kind' => 'chat']];
        for ($i = 0; $i < 2500; ++$i) {
            $models[] = ['id' => 'm' . $i, 'kind' => 'chat'];
        }
        $this->scripted[$this->follower()] = PeerModelList::parse(['models' => $models]);
        $this->providers()->linked($this->follower());

        self::assertNull($this->registry->model('peer-north', 'a,b'));
        self::assertNull($this->registry->model('peer-north', 'a b'));
        self::assertCount(2000, $this->catalog->models('peer-north'));
    }

    public function testTwoPeersWithOneName(): void {
        $other = AgentIdentity::generate()->fingerprint();
        $this->neighbours[$other] = ['name' => 'north', 'declares' => true];
        $this->scripted[$other] = PeerModelList::parse(['models' => [['id' => 'x', 'kind' => 'chat']]]);
        $this->shares->give($this->leaderId, null, 'openrouter', 1);
        $providers = $this->providers();
        $providers->linked($this->follower());
        $providers->linked($other);

        $second = 'peer-north-' . substr(str_replace('SHA256:', '', $other), 0, 8);
        self::assertSame(ProviderRegistry::PEER, $this->registry->source($second));
        self::assertNotNull($this->registry->model($second, 'x'));
        self::assertSame($other, $providers->fingerprintOf($second));
        self::assertSame($this->follower(), $providers->fingerprintOf('peer-north'));
    }

    /** spec: brief/network.md#имена-моделей-соседа-и-псевдонимы — a suffixed name another neighbour holds gets a longer one */
    public function testSuffixedNameTakenByAnotherGetsALongerOne(): void {
        $other = AgentIdentity::generate()->fingerprint();
        $hex = str_replace('SHA256:', '', $other);
        $literal = AgentIdentity::generate()->fingerprint();
        $this->neighbours[$literal] = ['name' => 'north-' . substr($hex, 0, 8), 'declares' => true];
        $this->neighbours[$other] = ['name' => 'north', 'declares' => true];
        $this->scripted[$literal] = PeerModelList::parse(['models' => [['id' => 'y', 'kind' => 'chat']]]);
        $this->scripted[$other] = PeerModelList::parse(['models' => [['id' => 'x', 'kind' => 'chat']]]);
        $this->shares->give($this->leaderId, null, 'openrouter', 1);
        $providers = $this->providers();
        $providers->linked($this->follower());
        $providers->linked($literal);
        $providers->linked($other);

        self::assertSame($literal, $providers->fingerprintOf('peer-north-' . substr($hex, 0, 8)));
        self::assertSame($other, $providers->fingerprintOf('peer-north-' . substr($hex, 0, 16)));
    }

    public function testHttpNeighbourIsPolled(): void {
        $this->scripted[$this->follower()] = PeerModelList::parse(['models' => [['id' => 'x', 'kind' => 'chat']]]);
        $this->http = [$this->follower()];
        $providers = $this->providers();

        $providers->pollHttp();
        self::assertNotNull($this->registry->model('peer-north', 'x'));
        self::assertTrue($this->registry->isAvailable('peer-north'));

        $this->scripted[$this->follower()] = PeerModelList::parse(['models' => [['id' => 'y', 'kind' => 'chat']]]);
        $providers->pollHttp();
        self::assertNull($this->registry->model('peer-north', 'x'));
        self::assertNotNull($this->registry->model('peer-north', 'y'));
        self::assertSame(2, $this->asked);
    }

    /** spec: brief/network.md#имена-моделей-соседа-и-псевдонимы — the provider follows the new name of the neighbour */
    public function testRenamedNeighbourKeepsItsModelsUnderTheNewName(): void {
        $this->shares->give($this->leaderId, null, 'openrouter', 1);
        $providers = $this->providers();
        $providers->linked($this->follower());
        $this->neighbours[$this->follower()] = ['name' => 'south', 'declares' => true];
        $this->socket = null;

        $providers->renamed($this->follower());

        self::assertNull($this->registry->source('peer-north'));
        self::assertNotNull($this->registry->model('peer-south', 'openrouter:a/opus'), 'known from the kept list while the neighbour is not asked');
        self::assertSame($this->follower(), $providers->fingerprintOf('peer-south'));
        self::assertSame('peer-south', $this->store->all()[$this->follower()]['provider'] ?? null);
    }

    public function testNeighbourWithoutDeclarationIsNotAsked(): void {
        $this->neighbours[$this->follower()] = ['name' => 'north', 'declares' => false];
        $this->providers()->linked($this->follower());

        self::assertSame(0, $this->asked);
        self::assertNull($this->registry->source('peer-north'));
    }

    public function testNeighbourThatGivesNothingIsKnownWithWhy(): void {
        $providers = $this->providers();
        $providers->linked($this->follower());
        self::assertNull($this->registry->source('peer-north'), 'an agent that never gave models is not a provider');

        $this->shares->give($this->leaderId, null, 'openrouter', 1);
        $providers->changed($this->follower());
        $this->shares->take($this->leaderId, null, 'openrouter');
        $providers->changed($this->follower());

        self::assertSame(ProviderRegistry::PEER, $this->registry->source('peer-north'), 'the models it gave are taken back: known, with why');
        self::assertFalse($this->registry->isAvailable('peer-north'));
        self::assertSame(t('peer.models.none_given'), $this->registry->reason('peer-north'));
    }
}
