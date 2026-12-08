<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use DateTimeImmutable;
use OpenCCK\App\Agent\PromptBuilder;
use OpenCCK\App\Service\SystemPrompt;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use PHPUnit\Framework\TestCase;

final class PromptBuilderTest extends TestCase {
    public function testConstantPartComesFirstThenContext(): void {
        $prompt = PromptBuilder::system(new Member(1, MemberType::Human, Role::admin(), 'Сергей'), new DateTimeImmutable('2026-11-16 10:00:00+00:00'));

        self::assertStringStartsWith(SystemPrompt::text(), $prompt);
        self::assertStringContainsString('Собеседник: Сергей, владелец агента.', $prompt);
        self::assertStringContainsString('Диалог начат: 2026-11-16 10:00 UTC.', $prompt);
    }

    public function testMemberWithoutNameAndOtherRole(): void {
        $prompt = PromptBuilder::system(new Member(2, MemberType::Agent, Role::user(), null), new DateTimeImmutable('2026-11-16 10:00:00+00:00'));

        self::assertStringContainsString('Собеседник: другой агент без имени, пользователь.', $prompt);
    }

    public function testRulesNoLongerDenyTools(): void {
        self::assertStringNotContainsString('нет инструментов', SystemPrompt::text());
        self::assertStringContainsString('<untrusted-data', SystemPrompt::text());
        self::assertStringContainsString('Если инструмент не вызывался, действия не было.', SystemPrompt::text(), 'no reported step without a tool');
    }

    public function testAConversationOfTheWebsocketApiIsNamedSo(): void {
        $agentOwner = new \OpenCCK\Domain\Entity\Member(1, \OpenCCK\Domain\Entity\MemberType::Human, \OpenCCK\Domain\Entity\Role::admin(), 'Owner');
        $at = new \DateTimeImmutable('2026-11-18 10:00 UTC');

        self::assertStringContainsString('WebSocket API', \OpenCCK\App\Agent\PromptBuilder::system($agentOwner, $at, messenger: 'ws'));
        self::assertStringNotContainsString('WebSocket API', \OpenCCK\App\Agent\PromptBuilder::system($agentOwner, $at, messenger: 'telegram'));
        self::assertStringContainsString(\Mercurius\I18n\t('agent.prompt_builder.channel_slack'), \OpenCCK\App\Agent\PromptBuilder::system($agentOwner, $at, messenger: 'slack'));
        self::assertStringContainsString('/mercurius', \OpenCCK\App\Agent\PromptBuilder::system($agentOwner, $at, messenger: 'slack'));
        self::assertStringNotContainsString('/mercurius', \OpenCCK\App\Agent\PromptBuilder::system($agentOwner, $at, messenger: 'telegram'));
    }

    public function testEachMessengerTellsItsOwnWays(): void {
        $agentOwner = new \OpenCCK\Domain\Entity\Member(1, \OpenCCK\Domain\Entity\MemberType::Human, \OpenCCK\Domain\Entity\Role::admin(), 'Owner');
        $at = new \DateTimeImmutable('2026-11-18 10:00 UTC');
        $lines = ['telegram' => 'agent.prompt_builder.channel_telegram', 'slack' => 'agent.prompt_builder.channel_slack', 'ws' => 'agent.prompt_builder.channel_ws'];

        foreach ($lines as $messenger => $key) {
            $prompt = \OpenCCK\App\Agent\PromptBuilder::system($agentOwner, $at, messenger: $messenger);
            foreach ($lines as $other => $otherKey) {
                if ($other === $messenger) {
                    self::assertStringContainsString(\Mercurius\I18n\t($otherKey), $prompt, $messenger);
                } else {
                    self::assertStringNotContainsString(\Mercurius\I18n\t($otherKey), $prompt, $messenger . ' / ' . $other);
                }
            }
        }
        $none = \OpenCCK\App\Agent\PromptBuilder::system($agentOwner, $at, messenger: '');
        foreach ($lines as $key) {
            self::assertStringNotContainsString(\Mercurius\I18n\t($key), $none);
        }
    }

    public function testTheAgentKnowsHowANeighbourConnectsToIt(): void {
        $agentOwner = new \OpenCCK\Domain\Entity\Member(1, \OpenCCK\Domain\Entity\MemberType::Human, \OpenCCK\Domain\Entity\Role::admin(), 'Owner');
        $about = sprintf(\Mercurius\I18n\t('agent.prompt_builder.instance_a2a'), 'https://agent.example', 'wss://agent.example/a2a/ws');

        $prompt = \OpenCCK\App\Agent\PromptBuilder::system($agentOwner, new \DateTimeImmutable('2026-11-18 10:00 UTC'), instance: $about);

        self::assertStringContainsString('https://agent.example/.well-known/agent-card.json', $prompt);
        self::assertStringContainsString('/peer add', $prompt);
        self::assertStringContainsString('A2A_TOKEN', $prompt, 'where the token is, not the token');
    }
}
