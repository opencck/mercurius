<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Model;

use Amp\Cancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Model\ProviderQuotas;
use OpenCCK\App\Agent\Model\ProviderPauses;

use function Amp\delay;
use function Mercurius\I18n\t;

/**
 * spec: brief/models.md#остатки-подписок-и-ключей — every connected provider at once, each within its time, kept a minute
 */
final class AccountQuotasTest extends AsyncTestCase {
    private float $now = 1000.0;
    private int $asked = 0;

    private function quotas(?ProviderPauses $pauses = null): ProviderQuotas {
        return new ProviderQuotas([
            'openrouter' => function (Cancellation $c): array {
                $this->asked++;
                return ['balance $12.50'];
            },
            'kimi' => static function (Cancellation $c): array {
                delay(5, cancellation: $c);
                return ['never'];
            },
            'claude' => static function (Cancellation $c): array {
                if (!$c->isRequested()) {
                    throw new \RuntimeException('the module is down');
                }
                return [];
            },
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
        $calls = [];
        $quotas = new ProviderQuotas(['openrouter' => static function (Cancellation $c) use (&$calls): array {
            $calls[] = 'asked';
            return ['balance $12.50'];
        }], [], null, fn(): float => $this->now, 0.2);
        $quotas->of('openrouter');
        $quotas->of('openrouter');
        self::assertCount(1, $calls);

        $this->now += 61.0;
        $quotas->of('openrouter');
        self::assertCount(2, $calls);
        self::assertNull($quotas->of('nobody'));
    }

    public function testAFailureIsNotKeptAndAskedAgain(): void {
        $failed = 0;
        $quotas = new ProviderQuotas(['claude' => static function (Cancellation $c) use (&$failed): array {
            $failed++;
            throw new \RuntimeException('down');
        }], [], null, fn(): float => $this->now, 0.2);

        $quotas->of('claude');
        $quotas->of('claude');

        self::assertSame(2, $failed, 'a failure or a timeout is asked again at the next question');
    }

    public function testALostSignInNamesTheCommandOfTheSubscription(): void {
        $pauses = new ProviderPauses(null, static fn(): int => 1000);
        $pauses->pause('chatgpt', 4600, ProviderPauses::SIGN_IN);

        $text = ProviderQuotas::render([(new ProviderQuotas([], ['chatgpt'], $pauses))->of('chatgpt')]);

        self::assertStringContainsString('/codex login', $text);
        self::assertStringNotContainsString('/chatgpt login', $text);
    }

    public function testThePauseOfAProviderComesWithItsQuota(): void {
        $pauses = new ProviderPauses(null, static fn(): int => 1000);
        $pauses->pause('openrouter', 4600, ProviderPauses::LIMIT);

        $text = ProviderQuotas::render([$this->quotas($pauses)->of('openrouter')]);

        self::assertStringContainsString('openrouter', $text);
        self::assertStringContainsString(sprintf(t('model.catalog.paused_limit'), gmdate('Y-m-d H:i', 4600) . ' UTC'), $text);
    }
}
