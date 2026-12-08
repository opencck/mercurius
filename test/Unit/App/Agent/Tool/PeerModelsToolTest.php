<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use OpenCCK\App\Agent\GrantKeys;
use OpenCCK\App\Agent\Model\ProviderRegistry;
use OpenCCK\App\Agent\Tool\Agents\PeerModelsTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Peer\Models\ModelLedger;
use OpenCCK\App\Peer\Models\ModelShares;
use OpenCCK\App\Peer\Models\PeerModelAdmin;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Permission;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryModelStores;
use OpenCCK\Test\Support\InMemoryPeerModelShares;

use function Mercurius\I18n\t;

/**
 * The agent gives models to neighbours with the tool peer_models: reading needs the permission peers, a change needs
 * share and the owner's confirmation; a grant for good is per action.
 *
 * spec: brief/network.md#предоставление-и-пределы
 */
final class PeerModelsToolTest extends AsyncTestCase {
    private InMemoryPeerModelShares $store;
    private PeerModelsTool $tool;
    /** @var list<array{?int, ?string}> */
    private array $changed = [];

    protected function setUp(): void {
        parent::setUp();
        Role::reset();
        Role::define('viewer', 'Viewer', 50, [Permission::Tools, Permission::Peers]);
        Role::define('sharer', 'Sharer', 51, [Permission::Tools, Permission::Peers, Permission::Share]);
        $catalog = new InMemoryModelStores();
        $catalog->replace('claude', [new ModelInfo('claude-opus-5', 'Opus', 200000, 0.0, 0.0, ['text'], ['text'], ['tools'])]);
        $members = new InMemoryMemberRepository();
        $members->createAgent('north', Role::user());
        $this->store = new InMemoryPeerModelShares();
        $registry = new ProviderRegistry();
        $shares = new ModelShares($this->store, $catalog, static fn(): array => ['claude'], $registry, $members);
        $admin = new PeerModelAdmin($shares, new ModelLedger($this->store, $shares), $members, $registry, static fn(): array => ['claude'], static fn(string $n): ?string => null, changed: function (?int $p, ?string $r): void {
            $this->changed[] = [$p, $r];
        });
        $this->tool = new PeerModelsTool($admin);
    }

    protected function tearDown(): void {
        Role::reset();
        parent::tearDown();
    }

    public function testReadNeedsPeers(): void {
        self::assertTrue($this->tool->execute(['action' => 'given'], self::context(Role::user()))->isError);
        $read = $this->tool->execute(['action' => 'given'], self::context(Role::of('viewer')));
        self::assertFalse($read->isError, $read->content);
        self::assertSame(t('peer.models_admin.given_none'), $read->content);
    }

    public function testChangeNeedsShare(): void {
        $refused = $this->tool->execute(['action' => 'give', 'peer' => 'north', 'what' => 'claude'], self::context(Role::of('viewer')));

        self::assertTrue($refused->isError);
        self::assertSame(t('tool.peer_models.need_share'), $refused->content);
        self::assertSame([], $this->store->grants());
    }

    public function testChangeAsksTheAgentOwner(): void {
        self::assertSame(DangerClass::Read, $this->tool->danger(['action' => 'usage']));
        self::assertSame(DangerClass::Irreversible, $this->tool->danger(['action' => 'give']));
        self::assertNull($this->tool->grantKey(['action' => 'received']));

        $given = $this->tool->execute(['action' => 'give', 'peer' => 'north', 'what' => 'claude'], self::context(Role::of('sharer')));

        self::assertFalse($given->isError, $given->content);
        self::assertCount(1, $this->store->grants());
        self::assertCount(1, $this->changed, 'the receiver is told');
    }

    public function testForeverIsPerAction(): void {
        $give = GrantKeys::of($this->tool, ['action' => 'give', 'peer' => 'north', 'what' => 'claude'], PeerModelsTool::NAME);
        $limit = GrantKeys::of($this->tool, ['action' => 'limit', 'peer' => 'north', 'limit' => 'usd=1'], PeerModelsTool::NAME);

        self::assertSame('peer-models:give', $give->exact);
        self::assertSame('peer-models:limit', $limit->exact);
        self::assertNotContains($give->exact, $limit->candidates(PeerModelsTool::NAME, []), 'a grant to give does not let a limit run');
    }

    public function testEachChangeNotifiesReceivers(): void {
        $sharer = self::context(Role::of('sharer'));
        $this->tool->execute(['action' => 'give', 'peer' => 'role:user', 'what' => 'claude'], $sharer);
        $this->tool->execute(['action' => 'alias', 'what' => 'claude:claude-opus-5', 'alias' => 'opus'], $sharer);
        $this->tool->execute(['action' => 'limit', 'peer' => 'role:user', 'limit' => 'tokens=1000'], $sharer);
        $this->tool->execute(['action' => 'take', 'peer' => 'role:user', 'what' => 'claude'], $sharer);

        self::assertSame([[null, 'user'], [null, null], [null, 'user'], [null, 'user']], $this->changed);
    }

    public function testErrorsComeBackAsResults(): void {
        $result = $this->tool->execute(['action' => 'give', 'peer' => 'nobody', 'what' => 'claude'], self::context(Role::of('sharer')));

        self::assertTrue($result->isError);
        self::assertSame(sprintf(t('peer.models_admin.unknown_target'), 'nobody'), $result->content);
    }

    private static function context(Role $role): ToolContext {
        return new ToolContext(1, 1, new Member(7, MemberType::Human, $role, 'someone'), new NullCancellation());
    }
}
