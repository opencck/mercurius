<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer\Models;

use Amp\PHPUnit\AsyncTestCase;
use DomainException;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use OpenCCK\App\Agent\Model\OfferedModel;
use OpenCCK\App\Agent\Model\ProviderRegistry;
use OpenCCK\App\Peer\Models\ModelShares;
use OpenCCK\Domain\Agent\SharedModel;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryModelStores;
use OpenCCK\Test\Support\InMemoryPeerModelShares;

/**
 * The owner gives models of the providers to the participants of A2A and to roles; a provider given whole is its
 * catalog at the moment of the question.
 *
 * spec: brief/network.md#предоставление-и-пределы
 */
final class ModelSharesTest extends AsyncTestCase {
    private InMemoryModelStores $catalog;
    private InMemoryMemberRepository $members;
    private ProviderRegistry $registry;
    /** @var list<string> */
    private array $connected = ['claude', 'openrouter'];
    private ModelShares $shares;
    private Member $north;

    protected function setUp(): void {
        parent::setUp();
        $this->catalog = new InMemoryModelStores();
        $this->members = new InMemoryMemberRepository();
        $this->registry = new ProviderRegistry();
        $this->members->ensureOwner('telegram', '42', 'Owner');
        $this->north = $this->members->createAgent('north', Role::of('guests'));
        $this->catalog->replace('claude', [self::info('claude-opus-5', 0.0, 0.0)]);
        $this->catalog->replace('openrouter', [self::info('a/b', 0.000003, 0.000015), self::info('a/b:free', 0.0, 0.0)]);
        $this->shares = new ModelShares(new InMemoryPeerModelShares(), $this->catalog, fn(): array => $this->connected, $this->registry, $this->members);
    }

    public function testProviderGrantFollowsItsCatalog(): void {
        $this->shares->give($this->north->id, null, 'claude', 1);
        self::assertSame(['claude:claude-opus-5'], self::names($this->shares->availableTo($this->north)));

        $this->catalog->replace('claude', [self::info('claude-opus-5', 0.0, 0.0), self::info('claude-haiku-5', 0.0, 0.0)]);

        self::assertSame(['claude:claude-haiku-5', 'claude:claude-opus-5'], self::names($this->shares->availableTo($this->north)));
    }

    public function testOneModelOnly(): void {
        $this->shares->give($this->north->id, null, 'openrouter:a/b', 1);
        self::assertSame(['openrouter:a/b'], self::names($this->shares->availableTo($this->north)));
        self::assertTrue($this->shares->take($this->north->id, null, 'openrouter:a/b'));
        self::assertSame([], $this->shares->availableTo($this->north));
        self::assertFalse($this->shares->take($this->north->id, null, 'openrouter:a/b'), 'nothing to take');
    }

    public function testRoleGrantReachesNewMember(): void {
        $this->shares->give(null, 'guests', 'claude', 1);
        $east = $this->members->createAgent('east', Role::of('guests'));
        self::assertSame(['claude:claude-opus-5'], self::names($this->shares->availableTo($east)));
        self::assertEqualsCanonicalizing([$this->north->id, $east->id], $this->shares->affected(null, 'guests'));

        $east = $this->members->setRole($east->id, Role::of('friends'), $east->status);
        self::assertNotNull($east);
        self::assertSame([], $this->shares->availableTo($east));
    }

    public function testGrantNamesOneReceiver(): void {
        foreach ([[null, null], [$this->north->id, 'guests']] as [$principal, $role]) {
            try {
                $this->shares->give($principal, $role, 'claude', 1);
                self::fail('one receiver');
            } catch (DomainException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        foreach (['', 'claude:a b', 'Bad Provider'] as $what) {
            try {
                $this->shares->give($this->north->id, null, $what, 1);
                self::fail($what);
            } catch (DomainException) {
                self::assertSame([], $this->shares->all());
            }
        }
    }

    public function testAliasHidesTheRef(): void {
        $this->shares->give($this->north->id, null, 'claude', 1);
        $this->shares->alias('claude:claude-opus-5', 'opus');

        self::assertSame(['opus'], self::names($this->shares->availableTo($this->north)));
        $found = $this->shares->find($this->north, 'opus');
        self::assertNotNull($found);
        self::assertSame('claude:claude-opus-5', $found->ref);
        // spec: brief/network.md#имена-моделей-соседа-и-псевдонимы — the list does not name the real model
        self::assertSame('opus', $found->about->title, 'the title of the catalog would name the real model');
        self::assertNull($this->shares->find($this->north, 'claude:claude-opus-5'), 'the ref is not called under an alias');

        $this->shares->alias('claude:claude-opus-5', null);
        self::assertSame(['claude:claude-opus-5'], self::names($this->shares->availableTo($this->north)));
    }

    public function testAliasMustBeFreeAndPlain(): void {
        $this->shares->alias('claude:claude-opus-5', 'opus');
        foreach ([['openrouter:a/b', 'op:us'], ['openrouter:a/b', 'opus'], ['openrouter:a/b', 'Opus'], ['nothing', 'x']] as [$ref, $alias]) {
            try {
                $this->shares->alias($ref, $alias);
                self::fail($ref . ' → ' . $alias);
            } catch (DomainException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        $this->shares->alias('claude:claude-opus-5', 'opus-5');
        self::assertSame(['claude:claude-opus-5' => 'opus-5'], $this->shares->aliases());
    }

    public function testPersonalLimitBeatsRole(): void {
        self::assertNull($this->shares->limitOf($this->north));
        $this->shares->limit(null, 'guests', 10.0, null);
        self::assertSame(['usd' => 10.0, 'tokens' => null, 'period' => 'day'], $this->shares->limitOf($this->north));
        $this->shares->limit($this->north->id, null, 2.0, 5000, 'week');
        self::assertSame(['usd' => 2.0, 'tokens' => 5000, 'period' => 'week'], $this->shares->limitOf($this->north));
        $this->shares->limit($this->north->id, null, null, null);
        self::assertSame(10.0, $this->shares->limitOf($this->north)['usd'] ?? null, 'both null take the personal limit off');
    }

    public function testDefaultPeriodIsDay(): void {
        $this->shares->limit($this->north->id, null, null, 1000);
        self::assertSame('day', $this->shares->limitOf($this->north)['period'] ?? null);
        try {
            $this->shares->limit($this->north->id, null, 1.0, null, 'year');
            self::fail('a year is not a period');
        } catch (DomainException) {
            self::assertSame(['usd' => null, 'tokens' => 1000, 'period' => 'day'], $this->shares->limitOf($this->north), 'nothing changed');
        }
    }

    public function testUnconnectedProviderGivesNothing(): void {
        $this->shares->give($this->north->id, null, 'gemini', 1);
        $this->shares->give($this->north->id, null, 'claude', 1);
        $this->connected = ['openrouter'];
        self::assertSame([], $this->shares->availableTo($this->north));
    }

    public function testSubscriptionIsPaidNone(): void {
        $this->shares->give($this->north->id, null, 'claude', 1);
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $paid = [];
        foreach ($this->shares->availableTo($this->north) as $model) {
            $paid[$model->name] = $model->about->paid;
        }
        self::assertSame(['claude:claude-opus-5' => 'none', 'openrouter:a/b' => 'key', 'openrouter:a/b:free' => 'none'], $paid);
        $priced = $this->shares->find($this->north, 'openrouter:a/b');
        self::assertNotNull($priced);
        self::assertEqualsWithDelta(3.0, $priced->about->price['mtok_in'] ?? 0.0, 1e-9);
        self::assertEqualsWithDelta(15.0, $priced->about->price['mtok_out'] ?? 0.0, 1e-9);
    }

    public function testTextModelServesItsKinds(): void {
        $this->catalog->replace('openrouter', [new ModelInfo('a/eye', 'Eye', 128000, 0.000001, 0.000002, ['text', 'image'], ['text'], ['tools'], 4000), new ModelInfo('a/pic', 'Pic', null, null, null, ['text'], ['image'])]);
        $this->catalog->replace('claude', [new ModelInfo('pic', 'Pic', null, null, null, ['text'], ['image'])]);
        $this->shares->give($this->north->id, null, 'openrouter', 1);
        $this->shares->give($this->north->id, null, 'claude', 1);
        $kinds = array_map(static fn(SharedModel $m): string => $m->name . ' ' . $m->kind, $this->shares->availableTo($this->north));
        sort($kinds);
        self::assertSame(['openrouter:a/eye chat', 'openrouter:a/eye vision', 'openrouter:a/pic image'], $kinds, 'pictures of a subscription are not drawn here: not given');
        $eye = $this->shares->find($this->north, 'openrouter:a/eye', 'vision');
        self::assertNotNull($eye);
        self::assertSame(4000, $eye->about->maxOutput);
        self::assertTrue($eye->about->tools);
    }

    public function testReSharedKeepsNeighboursPaid(): void {
        $this->registry->add('peer-east', ProviderRegistry::PEER, 'peer:east', 'east', [
            new OfferedModel('opus', 'chat', 'Opus', ['text'], 200000, ['mtok_in' => 15.0, 'mtok_out' => 75.0], paid: 'key'),
            new OfferedModel('haiku', 'chat', 'Haiku', ['text'], 200000, [], paid: 'none'),
        ]);
        $this->shares->give($this->north->id, null, 'peer-east', 1);
        $this->shares->alias('peer-east:opus', 'big');

        $models = [];
        foreach ($this->shares->availableTo($this->north) as $model) {
            $models[$model->name] = [$model->ref, $model->about->paid, $model->about->price];
        }
        ksort($models);
        self::assertSame([
            'big' => ['peer-east:opus', 'key', ['mtok_in' => 15.0, 'mtok_out' => 75.0]],
            'peer-east:haiku' => ['peer-east:haiku', 'none', []],
        ], $models);

        $this->registry->suspend('peer:east', 'no link');
        self::assertSame([], $this->shares->availableTo($this->north), 'an unavailable neighbour gives nothing on');
    }

    public function testAllListsGrants(): void {
        $this->shares->give($this->north->id, null, 'claude', 1);
        $this->shares->give(null, 'guests', 'openrouter:a/b', 1);
        $this->shares->give(null, 'guests', 'openrouter:a/b', 1);
        self::assertSame([
            ['principal' => $this->north->id, 'role' => null, 'what' => 'claude'],
            ['principal' => null, 'role' => 'guests', 'what' => 'openrouter:a/b'],
        ], $this->shares->all());
        self::assertSame([$this->north->id], $this->shares->affected($this->north->id, null));
    }

    /** spec: brief/models.md#медиа-у-провайдеров-по-ключу — a neighbour is given what this agent can call */
    public function testOnlyTheModelsThisAgentCanCallAreGiven(): void {
        $this->connected = ['groq', 'alibaba', 'xai'];
        $this->catalog->replace('groq', [new ModelInfo('whisper-large-v3', 'w', null, null, null, ['audio'], ['transcription'])]);
        $this->catalog->replace('alibaba', [new ModelInfo('qwen-image-2.1-pro', 'q', null, null, null, ['text'], ['image']), self::info('qwen4-max', 0.000001, 0.000004)]);
        $this->catalog->replace('xai', [new ModelInfo('grok-imagine-image', 'g', null, null, null, ['text'], ['image'])]);
        foreach (['groq', 'alibaba', 'xai'] as $provider) {
            $this->shares->give($this->north->id, null, $provider, 1);
        }

        self::assertSame(['alibaba:qwen4-max', 'groq:whisper-large-v3', 'xai:grok-imagine-image'], self::names($this->shares->availableTo($this->north)), 'pictures of Alibaba go by its own protocol: not called here, not given');
    }

    /**
     * @param list<SharedModel> $models
     * @return list<string>
     */
    private static function names(array $models): array {
        $names = array_map(static fn(SharedModel $m): string => $m->name, $models);
        sort($names);
        return $names;
    }

    private static function info(string $id, ?float $in, ?float $out): ModelInfo {
        return new ModelInfo($id, $id, 200000, $in, $out, ['text'], ['text'], ['tools']);
    }
}
