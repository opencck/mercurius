<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool\Self;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Tool\Self\UnavailableToolsTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolRegistry;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\ParticipantPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeTool;
use OpenCCK\Test\Support\ServiceToolStub;

use function Mercurius\I18n\t;

/**
 * What the one the agent talks to lacks now and how it could come: the owner hears where to switch it on, a
 * participant only what to ask the owner for; names of tools, modules and MCP servers, never of projects.
 *
 * spec: brief/agent-loop.md#чего-у-собеседника-нет-и-как-это-получить
 */
final class UnavailableToolsToolTest extends AsyncTestCase {
    private function registry(): ToolRegistry {
        $registry = new ToolRegistry();
        $registry->register(new FakeTool('read_file'));
        $registry->register(new FakeTool('web_fetch'));
        $registry->register(new FakeTool('set_participant_policy'));
        $registry->register(new ServiceToolStub());
        $registry->withServices(static fn(string $name): bool => false);
        return $registry;
    }

    private function tool(ToolRegistry $registry): UnavailableToolsTool {
        $tool = new UnavailableToolsTool($registry, static fn(string $context): array => $context === 'project:7'
            ? [['name' => 'notion', 'status' => 'pending', 'note' => 'needs NOTION_TOKEN'], ['name' => 'github', 'status' => 'connected', 'note' => '']]
            : []);
        $registry->register($tool);
        return $tool;
    }

    private function context(Member $member, ParticipantPolicy $policy): ToolContext {
        return new ToolContext(1, 1, $member, new NullCancellation(), $policy);
    }

    public function testTheOwnerHearsWhatIsOffAndWhereToSwitchItOn(): void {
        $tool = $this->tool($this->registry());
        $owner = new Member(1, MemberType::Human, Role::admin(), 'Owner');

        $text = $tool->execute([], $this->context($owner, new ParticipantPolicy(null, new RunLimits(30, 1000, 900, 120), null, true)))->content;

        self::assertSame(DangerClass::Read, $tool->danger([]));
        self::assertStringContainsString('docs', $text);
        self::assertStringContainsString(sprintf(t('tool.unavailable_tools.module_how'), 'media-docs', 'MEDIA_DOCS_TOKEN'), $text, 'the owner hears how');
        self::assertStringNotContainsString('read_file', $text, 'the owner has every tool');
    }

    public function testAParticipantHearsWhatToAskTheOwnerForWithoutTheNameOfTheProject(): void {
        $tool = $this->tool($this->registry());
        $user = new Member(5, MemberType::Human, Role::user(), 'Ann');
        $policy = new ParticipantPolicy(['web_fetch'], new RunLimits(30, 1000, 900, 120), null, true, mcpContext: 'project:7');

        $text = $tool->execute([], $this->context($user, $policy))->content;

        self::assertStringContainsString(t('tool.unavailable_tools.rights'), $text);
        self::assertStringContainsString('- read_file: Fake tool read_file', $text, 'a line: the name and the first sentence of its description');
        self::assertStringContainsString('set_participant_policy (participants)', $text, 'a tool of a permission of a role');
        self::assertStringContainsString('docs', $text);
        self::assertStringNotContainsString('MEDIA_DOCS_TOKEN', $text, 'no details of the setup of the server');
        self::assertStringContainsString('notion: ' . t('service.mcp_commands.state.pending'), $text);
        self::assertStringNotContainsString('NOTION_TOKEN', $text, 'the note of a server is the owner\'s');
        self::assertStringNotContainsString('github', $text, 'a working connection is not missing');
        self::assertStringNotContainsString('project:7', $text, 'never the project');
        self::assertStringNotContainsString('web_fetch', $text, 'what it has is not listed');
    }

    public function testNothingMissingIsSaid(): void {
        $registry = new ToolRegistry();
        $registry->register(new FakeTool('read_file'));
        $tool = $this->tool($registry);
        $owner = new Member(1, MemberType::Human, Role::admin(), 'Owner');

        self::assertSame(t('tool.unavailable_tools.none'), $tool->execute([], $this->context($owner, new ParticipantPolicy(null, new RunLimits(30, 1000, 900, 120), null, true)))->content);
    }
}
