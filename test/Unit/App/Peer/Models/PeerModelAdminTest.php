<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer\Models;

use Amp\PHPUnit\AsyncTestCase;
use DomainException;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use OpenCCK\App\Agent\Model\OfferedModel;
use OpenCCK\App\Agent\Model\ProviderRegistry;
use OpenCCK\App\Peer\Models\ModelLedger;
use OpenCCK\App\Peer\Models\ModelShares;
use OpenCCK\App\Peer\Models\PeerModelAdmin;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryModelStores;
use OpenCCK\Test\Support\InMemoryPeerModelShares;

use function Mercurius\I18n\t;

/**
 * What the owner and the agent do with the models given to neighbours: give, take, alias, limit, rename, and see
 * what is given, what is received and what was spent. The commands and the tool say the same through it.
 *
 * spec: brief/network.md#предоставление-и-пределы
 */
final class PeerModelAdminTest extends AsyncTestCase {
    private InMemoryPeerModelShares $store;
    private InMemoryMemberRepository $members;
    private ProviderRegistry $registry;
    private PeerModelAdmin $admin;
    private Member $agentOwner;
    private Member $north;
    /** @var list<array{?int, ?string}> */
    private array $changed = [];
    /** @var list<array{string, string}> */
    private array $renamed = [];
    /** @var array<string, ?array<array-key, mixed>> */
    private array $usageAt = [];

    protected function setUp(): void {
        parent::setUp();
        Role::reset();
        $catalog = new InMemoryModelStores();
        $catalog->replace('claude', [new ModelInfo('claude-opus-5', 'Opus', 200000, 0.0, 0.0, ['text'], ['text'], ['tools'])]);
        $catalog->replace('openrouter', [new ModelInfo('a/b', 'B', 200000, 0.000003, 0.000015, ['text'], ['text'], ['tools'])]);
        $this->store = new InMemoryPeerModelShares();
        $this->members = new InMemoryMemberRepository();
        $this->agentOwner = $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->north = $this->members->createAgent('north', Role::user());
        $this->members->createAgent('east', Role::user());
        $this->registry = new ProviderRegistry();
        $this->registry->add('peer-south', ProviderRegistry::PEER, 'peer:SHA256:s', 'south', [new OfferedModel('glm', 'chat', 'GLM', ['text'], 128000, [], paid: 'none')]);
        $shares = new ModelShares($this->store, $catalog, static fn(): array => ['claude', 'openrouter'], $this->registry, $this->members);
        $ledger = new ModelLedger($this->store, $shares, static fn(): int => 1_796_212_800);
        $this->admin = new PeerModelAdmin(
            $shares,
            $ledger,
            $this->members,
            $this->registry,
            static fn(): array => ['claude', 'openrouter'],
            static fn(string $name): ?string => $name === 'west' ? 'SHA256:' . str_repeat('a', 64) : null,
            changed: function (?int $member, ?string $role): void {
                $this->changed[] = [$member, $role];
            },
            rename: function (Member $agentOwner, string $old, string $new): int {
                $this->renamed[] = [$old, $new];
                return 3;
            },
            usageAt: fn(string $provider, string $period): ?array => $this->usageAt[$provider] ?? null,
            own: static fn(string $provider, int $since): array => ['calls' => 4, 'tokens' => 900, 'usd' => 0.02],
        );
    }

    public function testGiveToPeer(): void {
        $text = $this->admin->give($this->agentOwner, 'north', 'openrouter:a/b');

        self::assertSame([['member' => $this->north->id, 'role' => null, 'provider' => 'openrouter', 'model' => 'a/b']], $this->store->grants());
        self::assertStringContainsString(sprintf(t('peer.models_admin.pays_key'), 'openrouter'), $text);
        self::assertSame([[$this->north->id, null]], $this->changed, 'the receiver reads its list again');
    }

    public function testGiveToRole(): void {
        $text = $this->admin->give($this->agentOwner, 'role:user', 'claude');

        self::assertStringContainsString(sprintf(t('peer.models_admin.role_count'), 'user', 2), $text);
        self::assertStringContainsString(sprintf(t('peer.models_admin.pays_subscription'), 'claude'), $text);
        self::assertSame([[null, 'user']], $this->changed);
    }

    public function testCardSaysWhoPays(): void {
        self::assertStringContainsString(sprintf(t('peer.models_admin.pays_neighbour'), 'peer-south'), $this->admin->give($this->agentOwner, 'north', 'peer-south'));
    }

    /** spec: brief/internet.md#модуль-whisper-без-настройки — a module of this host costs nobody anything */
    public function testAModuleOfThisHostIsSaidToBeFree(): void {
        $this->registry->add('whisper', ProviderRegistry::MODULE, 'module:whisper', 'speech', [new OfferedModel('small', 'speech', 'Whisper small', ['audio'], null, [], true, false, paid: 'none')]);

        $text = $this->admin->give($this->agentOwner, 'north', 'whisper');

        self::assertStringContainsString(sprintf(t('peer.models_admin.pays_module'), 'whisper'), $text);
        self::assertStringNotContainsString(sprintf(t('peer.models_admin.pays_key'), 'whisper'), $text);
    }

    public function testGiveUnknownProvider(): void {
        $this->expectExceptionMessage(sprintf(t('peer.models_admin.unknown_provider'), 'gemini', 'claude, openrouter, peer-south'));
        $this->admin->give($this->agentOwner, 'north', 'gemini:pro');
    }

    public function testGiveToUnadmittedNeighbourAsksRole(): void {
        try {
            $this->admin->give($this->agentOwner, 'west', 'claude');
            self::fail('an agent that is not let in gets nothing');
        } catch (DomainException $e) {
            self::assertStringContainsString('/peer allow west SHA256:' . str_repeat('a', 64), $e->getMessage());
            self::assertStringContainsString('user', $e->getMessage());
        }
        self::assertSame([], $this->store->grants());
    }

    public function testUnknownTarget(): void {
        $this->expectExceptionMessage(sprintf(t('peer.models_admin.unknown_target'), 'nobody'));
        $this->admin->give($this->agentOwner, 'nobody', 'claude');
    }

    public function testTake(): void {
        $this->admin->give($this->agentOwner, 'north', 'claude');

        self::assertSame(sprintf(t('peer.models_admin.taken'), 'north', 'claude'), $this->admin->take('north', 'claude'));
        self::assertSame(t('peer.models_admin.not_given'), $this->admin->take('north', 'claude'));
        self::assertSame([[$this->north->id, null], [$this->north->id, null]], $this->changed, 'a take that took nothing tells nobody');
    }

    public function testAlias(): void {
        self::assertSame(sprintf(t('peer.models_admin.alias_set'), 'claude:claude-opus-5', 'opus'), $this->admin->alias('claude:claude-opus-5', 'opus'));
        self::assertSame(['claude:claude-opus-5' => 'opus'], $this->store->aliases());
        self::assertSame([[null, null]], $this->changed, 'every receiver may call it by the alias');
    }

    public function testAliasDash(): void {
        $this->admin->alias('claude:claude-opus-5', 'opus');

        self::assertSame(sprintf(t('peer.models_admin.alias_off'), 'claude:claude-opus-5'), $this->admin->alias('claude:claude-opus-5', '-'));
        self::assertSame([], $this->store->aliases());
    }

    public function testLimitDefaultsToDay(): void {
        $this->admin->limit('north', 'usd=1.5 tokens=100000');

        self::assertSame([['member' => $this->north->id, 'role' => null, 'usd' => 1.5, 'tokens' => 100000, 'period' => 'day']], $this->store->limits());
        self::assertSame([[$this->north->id, null]], $this->changed);
    }

    public function testLimitDash(): void {
        $this->admin->limit('role:user', 'tokens=5000 period=week');

        self::assertSame(sprintf(t('peer.models_admin.limit_off'), sprintf(t('peer.models_admin.role_who'), 'user')), $this->admin->limit('role:user', '-'));
        self::assertSame([], $this->store->limits());
    }

    public function testLimitWithoutPriceCountsTokensOnly(): void {
        $this->admin->give($this->agentOwner, 'north', 'claude');

        self::assertStringContainsString(t('peer.models_admin.tokens_only'), $this->admin->limit('north', 'usd=1'));
    }

    public function testBadLimit(): void {
        $this->expectExceptionMessage(sprintf(t('peer.models_admin.bad_limit_arg'), 'usd=lots'));
        $this->admin->limit('north', 'usd=lots');
    }

    public function testRename(): void {
        self::assertSame(sprintf(t('peer.models_admin.renamed'), 'south', 'meridian', 3), $this->admin->rename($this->agentOwner, 'south', 'meridian'));
        self::assertSame([['south', 'meridian']], $this->renamed);
    }

    public function testModelsShowsGrantsLimitsUsage(): void {
        $this->admin->give($this->agentOwner, 'north', 'openrouter:a/b');
        $this->admin->give($this->agentOwner, 'role:user', 'claude');
        $this->admin->alias('claude:claude-opus-5', 'opus');
        $this->admin->limit('north', 'usd=2 period=week');

        $text = $this->admin->given(null);

        self::assertStringContainsString(sprintf(t('peer.models_admin.grant_row'), 'north', 'openrouter:a/b'), $text);
        self::assertStringContainsString(sprintf(t('peer.models_admin.grant_row'), sprintf(t('peer.models_admin.role_who'), 'user'), 'claude'), $text);
        self::assertStringContainsString(sprintf(t('peer.models_admin.alias_row'), 'claude:claude-opus-5', 'opus'), $text);
        self::assertStringContainsString('week', $text);
        self::assertStringNotContainsString('east', $this->admin->given('north'), 'one receiver');
    }

    public function testReceivedListsNeighbourProviders(): void {
        $text = $this->admin->received();

        self::assertStringContainsString('peer-south', $text);
        self::assertStringContainsString('glm', $text);
    }

    public function testUsageWhenNeighbourIsDown(): void {
        $text = $this->admin->usage('south', 'day');

        self::assertStringContainsString(sprintf(t('peer.models_admin.usage_down'), 'peer-south'), $text);
        self::assertStringContainsString(sprintf(t('peer.models_admin.usage_own'), 4, '900', '$0.0200'), $text);
    }

    public function testUsageComparesBothCounts(): void {
        $this->usageAt['peer-south'] = ['period' => 'day', 'models' => [['model' => 'glm', 'calls' => 4, 'tokens' => 900, 'usd' => 0.02]], 'limit' => ['usd' => null, 'tokens' => null, 'period' => 'day', 'usedUsd' => 0.02, 'usedTokens' => 900, 'resetsAt' => null]];

        $text = $this->admin->usage('peer-south', 'day');

        self::assertStringContainsString(sprintf(t('peer.models_admin.usage_row'), 'glm', 4, '900', '$0.0200'), $text);
        self::assertStringContainsString(sprintf(t('peer.models_admin.usage_own'), 4, '900', '$0.0200'), $text);
    }

    public function testSelfInfoTellsAboutModelsForNeighbours(): void {
        // spec: brief/agent-loop.md#знания-агента-о-себе — asked "how", the agent reads the topics network and models
        foreach (['peer_models', 'role:', '/peer models', 'share', 'usage', 'peer-<'] as $word) {
            self::assertStringContainsString($word, t('self.peer_models'));
        }
        self::assertStringContainsString('peer-<', t('self.models.peers'));
    }

    public function testUsageOfUnknownProvider(): void {
        $this->expectExceptionMessage(sprintf(t('peer.models_admin.no_such_neighbour'), 'peer-nowhere'));
        $this->admin->usage('nowhere', 'day');
    }
}
