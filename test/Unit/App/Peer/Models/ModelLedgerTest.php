<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer\Models;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Peer\Models\ModelCallError;
use Mercurius\Peer\Models\PeerModel;
use OpenCCK\App\Agent\Model\ProviderRegistry;
use OpenCCK\App\Peer\Models\ModelLedger;
use OpenCCK\App\Peer\Models\SharedModels;
use OpenCCK\Domain\Agent\SharedModel;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryModelStores;
use OpenCCK\Test\Support\InMemoryPeerModelShares;

/**
 * Before a call the worst case is reserved in the counter of the member; after it the reserve is replaced by the
 * fact. The limit is one per member over everything given to it, for a day, a week or a month of the instance.
 *
 * spec: brief/network.md#предоставление-и-пределы
 */
final class ModelLedgerTest extends AsyncTestCase {
    private InMemoryPeerModelShares $store;
    private SharedModels $shares;
    private ModelLedger $ledger;
    private Member $north;
    /** 2026-12-02 12:00 UTC, a Wednesday */
    private int $now = 1_796_212_800;

    protected function setUp(): void {
        parent::setUp();
        $this->store = new InMemoryPeerModelShares();
        $this->store->clock = fn(): int => $this->now;
        $members = new InMemoryMemberRepository();
        $members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->north = $members->createAgent('north', Role::of('guests'));
        $this->shares = new SharedModels($this->store, new InMemoryModelStores(), static fn(): array => [], new ProviderRegistry(), $members);
        $this->ledger = new ModelLedger($this->store, $this->shares, fn(): int => $this->now);
    }

    public function testNoLimitNeverRefuses(): void {
        $this->ledger->reserve($this->north, self::model(), 1_000_000, 1_000_000, 'c1');
        $this->ledger->settle($this->north, 'c1', 10, 20, 0.5, 'key', 'completed');
        $state = $this->ledger->state($this->north);
        self::assertSame([null, null, 30, 0.5], [$state['tokens'], $state['usd'], $state['usedTokens'], $state['usedUsd']]);
        self::assertNull($state['resetsAt']);
    }

    public function testAgentOwnerToldOncePerPeriod(): void {
        // spec: brief/network.md#расход-и-стоимость-моделей-соседа — the owner of the giver learns of a used-up limit once a period
        $told = [];
        $ledger = new ModelLedger($this->store, $this->shares, fn(): int => $this->now, static function (Member $agent, int $until) use (&$told): void {
            $told[] = [$agent->id, $until];
        });
        $this->shares->limit($this->north->id, null, null, 100);
        foreach (['c1', 'c2', 'c3'] as $key) {
            try {
                $ledger->reserve($this->north, self::model(), 100, 100, $key);
            } catch (ModelCallError) {
            }
        }
        self::assertSame([[$this->north->id, 1_796_256_000]], $told);

        $this->now += 86400;
        try {
            $ledger->reserve($this->north, self::model(), 100, 100, 'c4');
        } catch (ModelCallError) {
        }
        self::assertCount(2, $told, 'a new period tells again');
    }

    public function testTokensLimitRefusesWithNextPeriod(): void {
        $this->shares->limit($this->north->id, null, null, 1000);
        $this->ledger->reserve($this->north, self::model(), 400, 500, 'c1');
        $this->ledger->settle($this->north, 'c1', 400, 500, 0.0, 'key', 'completed');
        try {
            $this->ledger->reserve($this->north, self::model(), 100, 100, 'c2');
            self::fail('over the limit');
        } catch (ModelCallError $e) {
            self::assertSame('limit', $e->reason);
            self::assertSame(1_796_256_000, $e->resetsAt, 'midnight of the next day of the instance');
        }
        $this->ledger->reserve($this->north, self::model(), 50, 50, 'c3');
        self::assertSame(1000, $this->ledger->state($this->north)['usedTokens'] + $this->store->usage[$this->north->id . '|1796169600']['reservedTokens']);
    }

    public function testSettleReplacesReserve(): void {
        $this->shares->limit($this->north->id, null, null, 100_000);
        $this->ledger->reserve($this->north, self::model(), 1000, 4000, 'c1');
        self::assertSame(5000, $this->store->usage[$this->north->id . '|1796169600']['reservedTokens']);
        $this->ledger->settle($this->north, 'c1', 120, 80, 0.01, 'key', 'completed');
        $this->ledger->settle($this->north, 'c1', 120, 80, 0.01, 'key', 'completed');
        self::assertSame(['tokens' => 200, 'usd' => 0.01, 'reservedTokens' => 0, 'reservedUsd' => 0.0], $this->store->usage[$this->north->id . '|1796169600'], 'settled once');
    }

    public function testUsdLimitCountsThePrice(): void {
        $this->shares->limit($this->north->id, null, 1.0, null);
        // 100 000 in at 3 $ and 50 000 out at 15 $ per million: 0.3 + 0.75
        try {
            $this->ledger->reserve($this->north, self::model(['mtok_in' => 3.0, 'mtok_out' => 15.0], 'key', 100_000), 100_000, 50_000, 'c1');
            self::fail('1.05 $ is over 1 $');
        } catch (ModelCallError $e) {
            self::assertSame('limit', $e->reason);
        }
        $this->ledger->reserve($this->north, self::model(['mtok_in' => 3.0, 'mtok_out' => 15.0], 'key', 100_000), 100_000, 40_000, 'c2');
        self::assertEqualsWithDelta(0.9, $this->store->usage[$this->north->id . '|1796169600']['reservedUsd'], 1e-9);
    }

    public function testSubscriptionSpendsOnlyTokens(): void {
        $this->shares->limit($this->north->id, null, 1.0, 1_000_000);
        $model = self::model(['mtok_in' => 3.0, 'mtok_out' => 15.0], 'none');
        $this->ledger->reserve($this->north, $model, 100_000, 100_000, 'c1');
        self::assertSame(0.0, $this->store->usage[$this->north->id . '|1796169600']['reservedUsd']);
        $this->ledger->settle($this->north, 'c1', 100_000, 100_000, 0.0, 'none', 'completed');
        $state = $this->ledger->state($this->north);
        self::assertSame([200_000, 0.0], [$state['usedTokens'], $state['usedUsd']]);
    }

    public function testUnknownPriceReservesZeroUsd(): void {
        $this->shares->limit($this->north->id, null, 0.5, null);
        $this->ledger->reserve($this->north, self::model([]), 1_000_000, 1_000_000, 'c1');
        self::assertSame(0.0, $this->store->usage[$this->north->id . '|1796169600']['reservedUsd']);
    }

    public function testMediaReservesItsCallPrice(): void {
        // spec: brief/network.md#предоставление-и-пределы — a model of media has no price per token: a call reserves the
        //       most such a call may cost, so a dollar limit holds for pictures and videos too
        $this->shares->limit($this->north->id, null, 1.0, null);
        $this->ledger->reserve($this->north, self::model([], 'key', null, 'image'), 10, 1, 'c1');
        self::assertSame(ModelLedger::MEDIA_RESERVE['image'], $this->store->usage[$this->north->id . '|1796169600']['reservedUsd']);
        $this->ledger->reserve($this->north, self::model([], 'none', null, 'film'), 10, 1, 'c2');
        self::assertSame(ModelLedger::MEDIA_RESERVE['image'], $this->store->usage[$this->north->id . '|1796169600']['reservedUsd'], 'nobody pays for a subscription');
        $this->ledger->reserve($this->north, self::model([], 'key', null, 'film'), 10, 1, 'c3');
        self::assertEqualsWithDelta(1.0, $this->store->usage[$this->north->id . '|1796169600']['reservedUsd'], 1e-9, 'a video takes what is left');
        try {
            $this->ledger->reserve($this->north, self::model([], 'key', null, 'image'), 10, 1, 'c4');
            self::fail('nothing is left');
        } catch (ModelCallError $e) {
            self::assertSame('limit', $e->reason);
        }
    }

    public function testMediaUnderASmallLimitReservesWhatIsLeft(): void {
        // a picture of 0.04 $ under a limit of 0.30 $ a day goes ahead: the reserve of media is no more than what is left
        $this->shares->limit($this->north->id, null, 0.3, null);
        $this->ledger->reserve($this->north, self::model([], 'key', null, 'image'), 10, 1, 'c1');
        self::assertEqualsWithDelta(0.3, $this->store->usage[$this->north->id . '|1796169600']['reservedUsd'], 1e-9);
        try {
            $this->ledger->reserve($this->north, self::model([], 'key', null, 'image'), 10, 1, 'c2');
            self::fail('nothing is left while the first is reserved');
        } catch (ModelCallError $e) {
            self::assertSame('limit', $e->reason);
        }
        $this->ledger->settle($this->north, 'c1', 0, 0, 0.04, 'key', 'done');
        $this->ledger->reserve($this->north, self::model([], 'key', null, 'image'), 10, 1, 'c3');
        self::assertEqualsWithDelta(0.3, $this->store->usage[$this->north->id . '|1796169600']['reservedUsd'] + 0.04, 1e-9, 'the rest of the limit');
    }

    public function testMissingMaxTokensReservesModelCeiling(): void {
        $this->shares->limit($this->north->id, null, null, 1_000_000);
        $this->ledger->reserve($this->north, self::model([], 'key', 4000), 100, null, 'c1');
        $this->ledger->reserve($this->north, self::model([], 'key', 4000), 100, 0, 'c2');
        $this->ledger->reserve($this->north, self::model([], 'key', null), 100, -5, 'c3');
        self::assertSame(4100 + 4100 + 100 + ModelLedger::OUTPUT_DEFAULT, $this->store->usage[$this->north->id . '|1796169600']['reservedTokens']);
        $this->ledger->reserve($this->north, self::model([], 'key', 4000), 100, 9000, 'c4');
        self::assertSame(4100 + 4100 + 100 + ModelLedger::OUTPUT_DEFAULT + 4100, $this->store->usage[$this->north->id . '|1796169600']['reservedTokens'], 'not above the ceiling of the model');
    }

    public function testWeekAndMonthBoundaries(): void {
        self::assertSame([1_795_996_800, 1_796_601_600], ModelLedger::bounds('week', $this->now), 'Monday 2026-11-30 to Monday 2026-12-07');
        self::assertSame([1_796_083_200, 1_798_761_600], ModelLedger::bounds('month', $this->now), '2026-12-01 to 2027-01-01');
        self::assertSame([1_796_169_600, 1_796_256_000], ModelLedger::bounds('day', $this->now));
        // a Sunday is the end of the week that began on Monday
        self::assertSame([1_795_996_800, 1_796_601_600], ModelLedger::bounds('week', 1_796_558_400));
    }

    public function testNewPeriodLeavesOldReserve(): void {
        $this->shares->limit($this->north->id, null, null, 10_000);
        $this->now = 1_796_255_940; // 23:59
        $this->ledger->reserve($this->north, self::model(), 100, 900, 'c1');
        $this->now = 1_796_256_060; // 00:01 of the next day
        $this->ledger->settle($this->north, 'c1', 100, 200, 0.0, 'key', 'completed');
        self::assertSame(300, $this->store->usage[$this->north->id . '|1796169600']['tokens']);
        self::assertSame(0, $this->store->usage[$this->north->id . '|1796169600']['reservedTokens']);
        self::assertSame(0, $this->ledger->state($this->north)['usedTokens'], 'the new day starts empty');
    }

    public function testSweepReleasesStale(): void {
        $this->shares->limit($this->north->id, null, null, 10_000);
        $this->ledger->reserve($this->north, self::model(), 100, 900, 'old');
        $this->now += 1300;
        $this->ledger->reserve($this->north, self::model(), 100, 900, 'new');
        self::assertSame(1, $this->ledger->sweep());
        self::assertSame(1000, $this->store->usage[$this->north->id . '|1796169600']['reservedTokens']);
        self::assertSame('lost', $this->store->calls[$this->north->id . '|old']['state']);
        self::assertSame(1, $this->ledger->sweep(0), 'after a restart every open call is lost');
    }

    public function testUsageByModel(): void {
        $this->ledger->reserve($this->north, self::model(), 10, 10, 'c1');
        $this->ledger->settle($this->north, 'c1', 10, 20, 0.25, 'key', 'completed');
        $this->ledger->reserve($this->north, self::model(), 10, 10, 'c2');
        $this->ledger->settle($this->north, 'c2', 5, 5, 0.25, 'key', 'failed', 'server');
        self::assertSame([['model' => 'opus', 'calls' => 2, 'tokens' => 40, 'usd' => 0.5]], $this->ledger->usage($this->north, 'day'));
    }

    /** @param array<string, float> $price */
    private static function model(array $price = [], string $paid = 'key', ?int $maxOutput = 8000, string $kind = 'chat'): SharedModel {
        return new SharedModel('opus', 'claude:claude-opus-5', $kind, new PeerModel('opus', $kind, 'Opus', ['text'], 200000, $maxOutput, true, [], [], $price, $paid));
    }
}
