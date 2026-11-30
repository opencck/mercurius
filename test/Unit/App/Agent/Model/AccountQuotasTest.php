<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Model;

use Amp\Cancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Model\AccountQuotas;
use OpenCCK\App\Agent\Model\ProviderPauses;

use function Amp\delay;
use function Mercurius\I18n\t;

/**
 * spec: brief/models.md#остатки-подписок-и-ключей — every connected provider at once, each within its time, kept a minute
 */
final class AccountQuotasTest extends AsyncTestCase {
    private float $now = 1000.0;
    private int $asked = 0;

    private function quotas(?ProviderPauses $pauses = null): AccountQuotas {
        return new AccountQuotas([
            'openrouter' => function (Cancellation $c): array {
                $this->asked++;
                return ['balance $12.50'];
            },
            'kimi' => static function (Cancellation $c): array {
                delay(5, cancellation: $c);
                return ['never'];
            },
            'claude' => static fn(Cancellation $c): array => throw new \RuntimeException('the module is down'),
        ], ['openai'], $pauses, fn(): float => $this->now, 0.2);
    }

    public function testEachProviderAnswersOrSaysWhyNotWithinItsTime(): void {
        $started = microtime(true);
        $all = $this->quotas()->all();

        self::assertLessThan(1.5, microtime(true) - $started, 'a provider that hangs does not hold the others');
        $by = [];
        foreach ($all as $quota) {
            $by[$quota->provider] = $quota;
        }
        self::assertSame(['balance $12.50'], $by['openrouter']->lines);
        self::assertSame(t('quota.timeout'), $by['kimi']->note);
        self::assertSame(sprintf(t('quota.failed'), 'the module is down'), $by['claude']->note);
        self::assertSame(t('quota.not_reported'), $by['openai']->note);
    }

    public function testAnAnswerIsKeptAMinute(): void {
        $quotas = $this->quotas();
        $quotas->of('openrouter');
        $quotas->of('openrouter');
        self::assertSame(1, $this->asked);

        $this->now += 61;
        $quotas->of('openrouter');
        self::assertSame(2, $this->asked);
        self::assertNull($quotas->of('nobody'));
    }

    public function testThePauseOfAProviderComesWithItsQuota(): void {
        $pauses = new ProviderPauses(null, static fn(): int => 1000);
        $pauses->pause('openrouter', 4600, ProviderPauses::LIMIT);

        $text = AccountQuotas::render([$this->quotas($pauses)->of('openrouter')]);

        self::assertStringContainsString('openrouter', $text);
        self::assertStringContainsString(sprintf(t('model.catalog.paused_limit'), gmdate('Y-m-d H:i', 4600) . ' UTC'), $text);
    }
}
