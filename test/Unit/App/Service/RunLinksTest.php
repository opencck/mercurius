<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use OpenCCK\App\Service\HomeMessenger;
use OpenCCK\App\Service\RunLinks;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/channels.md#сводка-хода
 */
final class RunLinksTest extends TestCase {
    protected function setUp(): void {
        HomeMessenger::usePrefixes(['ws' => 'ws:', 'slack' => 'slack:']);
    }

    protected function tearDown(): void {
        HomeMessenger::usePrefixes(['ws' => 'ws:']);
    }

    /** @return list<?string> */
    private static function of(RunLinks $links, string $chat): array {
        $link = $links->of($chat);
        return $link === null ? [null] : [$link(7, null), $link(7, 3)];
    }

    public function testTelegramOpensTheMiniAppAndTheOthersTheWebApp(): void {
        $both = new RunLinks('some_bot', 'https://a.example/');
        self::assertSame(['https://t.me/some_bot?startapp=run_7', 'https://t.me/some_bot?startapp=run_7_3'], self::of($both, '-100500'));
        self::assertSame(['https://a.example/?run=7', 'https://a.example/?run=7&step=3'], self::of($both, 'slack:C1'));
        self::assertSame([null], self::of($both, 'ws:p1'), 'the app shows its steps itself');
        self::assertSame(['https://a.example/?run=7', 'https://a.example/?run=7&step=3'], self::of(new RunLinks(null, 'https://a.example'), '42'), 'a bot without a main Mini App');
        self::assertSame([null], self::of(new RunLinks(null, null), '42'));
        self::assertSame(['https://t.me/some_bot?startapp=run_', 'https://a.example/?run='], $both->beginnings());
    }

    public function testTheStepsOfAChatAreKeptUnderTheAddressOfItsPlace(): void {
        self::assertSame(['ws:c5', 'telegram:42', 'telegram:-100500#7'], [RunLinks::chatOfSteps('ws:c5', null), RunLinks::chatOfSteps('42', null), RunLinks::chatOfSteps('-100500', '7')]);
    }
}
