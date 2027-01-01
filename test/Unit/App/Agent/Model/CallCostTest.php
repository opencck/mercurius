<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Model;

use Mercurius\Llm\ModelCatalog\ModelInfo;
use Mercurius\Llm\Usage;
use OpenCCK\App\Agent\Model\CallCost;
use OpenCCK\App\Agent\Model\GeminiBilling;
use OpenCCK\Test\Support\InMemoryModelStores;
use OpenCCK\Test\Support\InMemorySettingRepository;
use PHPUnit\Framework\TestCase;

/** spec: brief/operations.md#расход-что-знает-агент */
final class CallCostTest extends TestCase {
    private static function cost(string $gemini = GeminiBilling::PAID): CallCost {
        $catalog = new InMemoryModelStores();
        $catalog->replace('openai', [new ModelInfo('painter', 'Painter', 1000, 0.001, 0.01, cacheReadPricePerToken: 0.0001)]);
        $catalog->replace('gemini', [new ModelInfo('flash', 'Flash', 1000, 0.001, 0.01)]);
        return new CallCost($catalog, new GeminiBilling(static fn(): string => $gemini, new InMemorySettingRepository()), ['whisper']);
    }

    public function testTheCostAProviderReportedWins(): void {
        self::assertSame(0.5, self::cost()->of('openai:painter', new Usage(100, 10, costUsd: 0.5)));
    }

    public function testACallOfAMeteredModelIsEstimatedByTheCatalog(): void {
        self::assertEqualsWithDelta(0.1 + 0.1 + 0.02, self::cost()->of('openai:painter', new Usage(100, 10, 200)), 1e-9);
    }

    public function testACallThatCostsNothingIsZeroAndNotUnknown(): void {
        foreach (['claude-code:claude-opus-5-6', 'nvidia:some/picture', 'whisper:small', 'peer-bob:glm'] as $model) {
            self::assertSame(0.0, self::cost()->of($model, null), $model);
        }
        self::assertSame(0.0, self::cost(GeminiBilling::FREE)->of('gemini:flash', new Usage(100, 10)));
    }

    public function testWhatIsNotKnownStaysUnknown(): void {
        self::assertNull(self::cost()->of('openai:painter', null), 'a paid call broken off: its tokens are not known');
        self::assertNull(self::cost()->of('openai:painter', new Usage()));
        self::assertNull(self::cost()->of('openai:not-in-the-catalog', new Usage(100, 10)));
        self::assertNull(self::cost()->of('custom:mine/model', new Usage(100, 10)));
    }
}
