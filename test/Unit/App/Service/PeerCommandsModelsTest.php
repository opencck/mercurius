<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Amp\Http\Client\HttpClientBuilder;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use Mercurius\Peer\A2aClient;
use Mercurius\Peer\AgentIdentity;
use OpenCCK\App\Agent\Model\ProviderRegistry;
use OpenCCK\App\Peer\Models\ModelLedger;
use OpenCCK\App\Peer\Models\ModelShares;
use OpenCCK\App\Peer\Models\PeerModelAdmin;
use OpenCCK\App\Peer\PeerNetwork;
use OpenCCK\App\Vault\Vault;
use OpenCCK\App\Service\PeerCommands;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Permission;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryModelStores;
use OpenCCK\Test\Support\InMemoryPeerModelShares;
use OpenCCK\Test\Support\InMemoryPeerRepository;
use OpenCCK\Test\Support\InMemorySecretRepository;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

use function Mercurius\I18n\t;

/**
 * The owner's commands for the models given to neighbours: /peer models, give, take, alias, limit, rename, usage.
 *
 * spec: brief/network.md#предоставление-и-пределы
 */
final class PeerCommandsModelsTest extends AsyncTestCase {
    private AgentStack $stack;
    private InMemoryPeerModelShares $store;
    private PeerCommands $commands;
    private Member $agentOwner;

    protected function setUp(): void {
        parent::setUp();
        Role::reset();
        $this->stack = new AgentStack(new ScriptedLlm([]));
        $this->agentOwner = $this->stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->stack->members->createAgent('north', Role::user());
        $catalog = new InMemoryModelStores();
        $catalog->replace('claude', [new ModelInfo('claude-opus-5', 'Opus', 200000, 0.0, 0.0, ['text'], ['text'], ['tools'])]);
        $this->store = new InMemoryPeerModelShares();
        $registry = new ProviderRegistry();
        $shares = new ModelShares($this->store, $catalog, static fn(): array => ['claude'], $registry, $this->stack->members);
        $admin = new PeerModelAdmin($shares, new ModelLedger($this->store, $shares), $this->stack->members, $registry, static fn(): array => ['claude'], static fn(string $name): ?string => null);
        $peers = new InMemoryPeerRepository();
        $this->commands = new PeerCommands($this->network($peers), $peers, $admin);
    }

    protected function tearDown(): void {
        Role::reset();
        parent::tearDown();
    }

    public function testCommandsReachTheModels(): void {
        self::assertStringContainsString(sprintf(t('peer.models_admin.given'), 'north', 'claude'), $this->commands->handle($this->agentOwner, 'give north claude'));
        self::assertStringContainsString(sprintf(t('peer.models_admin.alias_set'), 'claude:claude-opus-5', 'opus'), $this->commands->handle($this->agentOwner, 'alias claude:claude-opus-5 opus'));
        $this->commands->handle($this->agentOwner, 'limit north usd=1 period=week');
        self::assertSame('week', $this->store->limits()[0]['period'] ?? null);

        $models = $this->commands->handle($this->agentOwner, 'models');
        self::assertStringContainsString(sprintf(t('peer.models_admin.grant_row'), 'north', 'claude'), $models);
        self::assertStringContainsString(t('peer.models_admin.received_none'), $models);
        self::assertSame(sprintf(t('peer.models_admin.taken'), 'north', 'claude'), $this->commands->handle($this->agentOwner, 'take north claude'));
        self::assertSame(sprintf(t('peer.models_admin.unknown_target'), 'nobody'), $this->commands->handle($this->agentOwner, 'give nobody claude'));
    }

    public function testAllowWithoutRoleAsksRole(): void {
        Role::clear();
        Role::define('helper', 'Helper', 10, [Permission::Tools]);
        $fingerprint = 'SHA256:' . str_repeat('b', 64);

        $answer = $this->commands->handle($this->agentOwner, 'allow west ' . $fingerprint);

        self::assertSame(sprintf(t('peer.models_admin.pick_role'), 'west', $fingerprint, 'helper'), $answer);
        self::assertSame([], array_values(array_filter($this->stack->members->all(), static fn(Member $m): bool => $m->displayName === 'west')), 'nothing is decided for the owner');
    }

    private function network(InMemoryPeerRepository $peers): PeerNetwork {
        $key = AgentIdentity::generate();
        return new PeerNetwork(
            $peers,
            $this->stack->members,
            new Vault(new InMemorySecretRepository(), random_bytes(32)),
            new A2aClient(HttpClientBuilder::buildDefault(), $key),
            $this->stack->conversations,
            $this->stack->transcript,
            $this->stack->messenger,
            'https://self.example',
            new NullLogger(),
            $key,
            fn(): Member => $this->agentOwner,
        );
    }
}
