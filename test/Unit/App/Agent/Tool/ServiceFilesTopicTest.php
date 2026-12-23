<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use OpenCCK\App\Agent\Tool\Self\ServiceFilesTopic;
use OpenCCK\App\Mcp\McpFile;
use OpenCCK\App\Service\SettingsFile;
use OpenCCK\App\Skill\ImportedSkill;
use PHPUnit\Framework\TestCase;

/**
 * Asked for the format of a file of its own, the agent gives an example its own code reads without a remark.
 *
 * spec: brief/agent-loop.md#служебные-файлы
 */
final class ServiceFilesTopicTest extends TestCase {
    public function testTheExamplesAreReadByTheCodeThatReadsTheFiles(): void {
        $mcp = McpFile::parse(ServiceFilesTopic::mcp());
        self::assertSame([], $mcp->errors);
        self::assertSame(['tracker', 'files', 'old_server'], array_keys($mcp->entries));
        self::assertSame(['TRACKER_TOKEN'], $mcp->entries['tracker']->placeholders());
        self::assertSame(['FILES_KEY'], $mcp->entries['files']->placeholders());
        self::assertTrue($mcp->entries['old_server']->disabled);

        self::assertNull(SettingsFile::problem(ServiceFilesTopic::settings()));
        self::assertSame(['spinnerVerbs', ...SettingsFile::FLAGS], array_keys(SettingsFile::parse(ServiceFilesTopic::settings()) ?? []));

        $skill = ImportedSkill::fromFiles(['SKILL.md' => ServiceFilesTopic::skill()], '', '');
        self::assertSame('weekly-report', $skill->name);
        self::assertNotSame('', $skill->body);
    }

    public function testTheTopicNamesEveryFileInEveryLanguage(): void {
        foreach (['ru', 'en', 'zh'] as $lang) {
            $catalog = \Mercurius\I18n\Catalogs::bundled()[$lang];
            $text = sprintf($catalog['self.files'] ?? '', ServiceFilesTopic::mcp(), ServiceFilesTopic::settings(), ServiceFilesTopic::skill());
            foreach (['.mcp.json', 'projects/', '.mercurius/settings.json', '.mercurius/skills/', 'SKILL.md', 'MEMORY.md', '"mcpServers"', 'job_create', 'daemon', 'mcp_manage'] as $named) {
                self::assertStringContainsString($named, $text, $lang . ': ' . $named);
            }
            // spec: brief/agent-loop.md#поиск-и-части-справки — the index names no details, the search finds them
            $found = \OpenCCK\App\Agent\Tool\Self\HelpText::search([$text, $catalog['self.settings_file'] ?? ''], ['ru' => 'слова строки состояния', 'en' => 'words of the status line', 'zh' => '状态行'][$lang], 3);
            self::assertSame(1, $found[0] ?? null, $lang . ': the search finds what settings.json is for');
        }
        self::assertStringContainsString("'files' =>", (string) file_get_contents(dirname(__DIR__, 5) . '/bootstrap/11-http.php'));
    }
}
