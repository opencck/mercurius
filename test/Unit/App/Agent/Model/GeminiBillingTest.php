<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Model;

use OpenCCK\App\Agent\Model\GeminiBilling;
use OpenCCK\Test\Support\InMemorySettingRepository;
use PHPUnit\Framework\TestCase;

/** spec: brief/models.md#тариф-ключа-gemini */
final class GeminiBillingTest extends TestCase {
    private const FREE_QUOTA = 'Gemini (429): You exceeded your current quota. * Quota exceeded for metric: generativelanguage.googleapis.com/generate_content_free_tier_requests, limit: 20, model: gemini-3.5-flash-lite';
    private const FREE_ZERO = 'Gemini (429): You exceeded your current quota. * Quota exceeded for metric: generativelanguage.googleapis.com/generate_content_free_tier_requests, limit: 0, model: gemini-4-carbon';
    private const PAID_QUOTA = 'Gemini (429): Quota exceeded for metric: generativelanguage.googleapis.com/generate_content_paid_tier_input_token_count, limit: 1000000';

    private InMemorySettingRepository $store;
    private string $setting = 'auto';

    protected function setUp(): void {
        $this->store = new InMemorySettingRepository();
    }

    private function billing(): GeminiBilling {
        return new GeminiBilling(fn(): string => $this->setting, $this->store);
    }

    public function testNothingSeenIsNoTier(): void {
        $billing = $this->billing();

        self::assertNull($billing->tier());
        self::assertFalse($billing->free(), 'an unknown tier keeps the estimate: a paid key must not look free');
    }

    public function testARefusalThatNamesTheFreeTierMakesTheKeyFreeAndIsRemembered(): void {
        $this->billing()->refused('gemini-3.5-flash-lite', self::FREE_QUOTA);

        $later = $this->billing();
        self::assertSame(GeminiBilling::FREE, $later->tier(), 'kept over a restart');
        self::assertTrue($later->free());
    }

    public function testAnotherRefusalSaysNothing(): void {
        $billing = $this->billing();
        $billing->refused('gemini-3.5-flash-lite', self::PAID_QUOTA);
        $billing->refused('gemini-3.5-flash-lite', 'Gemini (503): This model is currently experiencing high demand.');

        self::assertNull($billing->tier());
    }

    public function testAnAnswerOfAModelTheFreeTierDoesNotServeMakesTheKeyPaid(): void {
        $billing = $this->billing();
        $billing->refused('gemini-4-carbon', self::FREE_ZERO);
        $billing->answered('gemini-3.5-flash-lite');
        self::assertSame(GeminiBilling::FREE, $billing->tier(), 'a model of the free tier answers on it too');

        $billing->answered('gemini-4-carbon');

        self::assertSame(GeminiBilling::PAID, $this->billing()->tier());
        self::assertFalse($billing->free());
    }

    public function testAPaidKeyThatMeetsTheFreeTierAgainIsFreeAgain(): void {
        $billing = $this->billing();
        $billing->refused('gemini-4-carbon', self::FREE_ZERO);
        $billing->answered('gemini-4-carbon');

        $billing->refused('gemini-3.5-flash-lite', self::FREE_QUOTA);

        self::assertSame(GeminiBilling::FREE, $billing->tier(), 'billing was unlinked from the project');
    }

    public function testTheSettingOfTheOwnerIsOverWhatWasSeen(): void {
        $billing = $this->billing();
        $billing->refused('gemini-3.5-flash-lite', self::FREE_QUOTA);

        $this->setting = 'paid';
        self::assertSame(GeminiBilling::PAID, $billing->tier());
        self::assertFalse($billing->free());
        $this->setting = 'free';
        self::assertTrue($this->billing()->free());
        $this->setting = 'nonsense';
        self::assertSame(GeminiBilling::FREE, $billing->tier(), 'a value the catalog would refuse counts as auto');
    }

    public function testWhatWasSeenIsWrittenOnlyWhenItChanges(): void {
        $billing = $this->billing();
        $billing->refused('gemini-3.5-flash-lite', self::FREE_QUOTA);
        $kept = $this->store->settings;
        $this->store->settings = [];

        $billing->refused('gemini-3.5-flash-lite', self::FREE_QUOTA);
        $billing->answered('gemini-3.5-flash-lite');

        self::assertSame([], $this->store->settings, 'an answer of every call writes nothing');
        self::assertNotSame([], $kept);
    }
}
