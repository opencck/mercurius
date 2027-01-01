<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Context;

use OpenCCK\App\Agent\Context\CompactionSummary;
use PHPUnit\Framework\TestCase;

/** spec: brief/agent-loop.md#шаблон-резюме-сжатия-скилл-context-compact */
final class CompactionSummaryTest extends TestCase {
    public function testTheTemplateNamesTheSectionsTheCoreCountsOn(): void {
        $template = CompactionSummary::fromSkills(dirname(__DIR__, 5) . '/skills');
        if ($template === null) {
            self::markTestSkipped('the submodule of the skill is not checked out');
        }

        foreach (['## Последняя незакрытая просьба', '## Сделано', '## В работе', '## Следующий шаг'] as $section) {
            self::assertStringContainsString($section, $template);
        }
        self::assertStringNotContainsString('пересказ', mb_strtolower($template), 'the thing is called a summary');
    }
}
