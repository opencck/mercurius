<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Delegation;

use OpenCCK\App\Agent\Delegation\SubagentReport;
use OpenCCK\App\Agent\Delegation\SubagentReports;
use PHPUnit\Framework\TestCase;

final class SubagentReportsTest extends TestCase {
    public function testTheShareOfEachPartFollowsTheRoomLeftInTheOrchestratorsWindow(): void {
        // spec: brief/orchestration.md#часть-1--синхронное-делегирование — min(4000, free room ÷ number of parts)
        $long = str_repeat('x', 10_000);
        $reports = [new SubagentReport(1, 11, 'done', 'm', 1, 10, $long), new SubagentReport(2, 12, 'done', 'm', 1, 10, $long)];

        $roomy = SubagentReports::text($reports, 100_000);
        $tight = SubagentReports::text($reports, 2_000);
        $none = SubagentReports::text($reports, 0);

        self::assertSame(2 * 4000, substr_count($roomy, 'x'), 'never above 4000 a part');
        self::assertSame(2 * 1000, substr_count($tight, 'x'), 'the room shared by the parts');
        self::assertSame(2 * 500, substr_count($none, 'x'), 'never under 500: the orchestrator must see something');
        self::assertSame(substr_count(SubagentReports::text($reports), 'x'), 2 * 4000, 'unknown room — the old fixed share');
    }

    public function testTheReportNamesTheModelThatAnsweredAndTheOneItStartedOn(): void {
        // spec: brief/orchestration.md#усилие-и-модель-субагента — a model does not know itself; the run does
        $switched = new \OpenCCK\Domain\Agent\Run(250, 1, 1, 249, 'kimi:kimi-for-coding-highspeed', \OpenCCK\Domain\Agent\RunStatus::Done, null, new \OpenCCK\Domain\Agent\RunLimits(5, 1000, 60, 30), fallbackModel: 'kimi:kimi-for-coding');
        $plain = new \OpenCCK\Domain\Agent\Run(251, 1, 1, 249, 'kimi:k3', \OpenCCK\Domain\Agent\RunStatus::Done, null, new \OpenCCK\Domain\Agent\RunLimits(5, 1000, 60, 30));

        self::assertSame(['kimi:kimi-for-coding', 'kimi:kimi-for-coding-highspeed'], \OpenCCK\App\Agent\Delegation\SubagentRunner::answered($switched));
        self::assertSame(['kimi:k3', null], \OpenCCK\App\Agent\Delegation\SubagentRunner::answered($plain));

        $report = new SubagentReport(1, 250, 'done', 'kimi:kimi-for-coding', 2, 10, 'The weather is nice today.', startModel: 'kimi:kimi-for-coding-highspeed');
        self::assertStringContainsString(sprintf(\Mercurius\I18n\t('delegation.subagent_reports.model_hodov_tokenov'), 'kimi:kimi-for-coding-highspeed → kimi:kimi-for-coding', 2, 10, \Mercurius\I18n\t('delegation.subagent_reports.zapusk') . '250'), SubagentReports::text([$report]));
        self::assertSame('kimi:kimi-for-coding-highspeed', SubagentReport::fromArray($report->toArray())->startModel, 'a background delegation keeps it');
    }
}
