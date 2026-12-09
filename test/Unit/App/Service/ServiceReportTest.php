<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use OpenCCK\App\Service\ServiceReport;
use PHPUnit\Framework\TestCase;

use function Mercurius\I18n\t;

/**
 * spec: brief/agent-loop.md#знания-агента-о-себе — a module that is off is named, with how it is switched on
 */
final class ModuleReportTest extends TestCase {
    public function testAModuleThatIsOffIsNamedWithTheWayToSwitchItOn(): void {
        $text = implode("\n", ServiceReport::lines(['browser' => true, 'media-docs' => false, 'extra' => true]));

        self::assertStringContainsString('- browser: ' . t('self.modules.up'), $text);
        self::assertStringContainsString('- media-docs: ' . t('self.modules.down'), $text);
        self::assertStringNotContainsString('- mail:', $text, 'mail is an MCP, not a module of compose');
        self::assertStringContainsString('COMPOSE_PROFILES', $text);
        self::assertStringContainsString('- media-video: ', $text);
        self::assertStringContainsString('- telegram-api: ' . sprintf(t('self.modules.off'), 'telegram-api', 'TELEGRAM_API_URL'), $text, 'the local Bot API is a module too');
        self::assertStringContainsString('- extra: ' . t('self.modules.up'), $text, 'a module the list does not know is still shown');
    }

    /** spec: brief/internet.md#монтаж-видео — the running media-video module gives the editing tool */
    public function testARunningMediaVideoNamesTheEditingTool(): void {
        $up = implode("
", ServiceReport::lines(['media-video' => true]));
        $down = implode("
", ServiceReport::lines(['media-video' => false]));

        self::assertStringContainsString('- media-video: ' . t('self.modules.up') . ' — ' . t('self.modules.media_video'), $up);
        self::assertStringContainsString('video_edit', $up);
        self::assertStringNotContainsString('video_edit', $down);
    }
}
