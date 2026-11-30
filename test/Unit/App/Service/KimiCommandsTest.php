<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\Moonshot\KimiCodeUsage;
use OpenCCK\App\Agent\Model\ProviderPauses;
use OpenCCK\App\Service\KimiCommands;
use OpenCCK\Test\Support\QueuedHttp;

use function Mercurius\I18n\t;

final class KimiCommandsTest extends AsyncTestCase {
    public function testWithoutAKeyTheCommandSaysHowToConnect(): void {
        $kimi = new KimiCommands(null, 'https://api.kimi.ai/coding/v1', new ProviderPauses());

        self::assertSame(t('kimi.no_key'), $kimi->handle(''));
    }

    public function testTheQuotaShowsTheWindowsTheWalletAndThePause(): void {
        // spec: brief/models.md#подписка-kimi-code-условия-и-лимиты
        // the window reopens in an hour from now: a pause in the past is not shown
        $reset = (intdiv(time(), 60) + 60) * 60;
        $shown = gmdate('Y-m-d H:i', $reset) . ' UTC';
        $http = (new QueuedHttp())->stream('{"usages":{"limit_5h":{"used_ratio":1,"reset_time":"' . gmdate('Y-m-d\TH:i:s\Z', $reset) . '"},"limit_month_total":{"used_ratio":0.4}},'
            . '"boosterWallet":{"balance":{"type":"BOOSTER","amount":"1000000000","amountLeft":"250000000"}}}');
        $pauses = new ProviderPauses();
        $pauses->pause('kimi', $reset, ProviderPauses::LIMIT);
        $kimi = new KimiCommands(new KimiCodeUsage($http->client(), 'sk-kimi', 'dev'), 'https://api.kimi.ai/coding/v1', $pauses);

        $text = $kimi->handle('');

        self::assertStringContainsString(sprintf(t('kimi.state'), 'https://api.kimi.ai/coding/v1'), $text);
        self::assertStringContainsString('• ' . t('kimi.window.5h') . ': 100% (' . $shown . ')', $text);
        self::assertStringContainsString('• ' . t('kimi.window.month') . ': 40%', $text);
        self::assertStringContainsString(sprintf(t('kimi.extra_usage'), 2.5, 10.0), $text);
        self::assertStringContainsString(sprintf(t('kimi.paused_limit'), $shown), $text);
        self::assertStringNotContainsString('sk-kimi', $text);

        self::assertSame(t('kimi.resumed'), $kimi->handle('resume'));
        self::assertFalse($pauses->paused('kimi'));
    }

    public function testAModelOutsideThePlanIsNamedAndResumeTriesItAgain(): void {
        // spec: brief/models.md#модель-вне-плана-подписки
        $http = (new QueuedHttp())->stream('{"usages":{"limit_5h":{"used_ratio":0.1}}}');
        $pauses = new ProviderPauses();
        $until = (intdiv(time(), 60) + 360) * 60;
        $pauses->pause('kimi:kimi-for-coding-highspeed', $until, ProviderPauses::PLAN);
        $kimi = new KimiCommands(new KimiCodeUsage($http->client(), 'sk-kimi', 'dev'), 'https://api.kimi.ai/coding/v1', $pauses);

        $text = $kimi->handle('');

        self::assertStringContainsString('kimi:kimi-for-coding-highspeed — ' . sprintf(t('model.catalog.paused_plan'), gmdate('Y-m-d H:i', $until) . ' UTC'), $text);
        self::assertStringNotContainsString(sprintf(t('kimi.paused_key'), gmdate('Y-m-d H:i', $until) . ' UTC'), $text, 'not a refused key');
        $kimi->handle('resume');
        self::assertSame([], $pauses->outsidePlan('kimi'));
    }
}
