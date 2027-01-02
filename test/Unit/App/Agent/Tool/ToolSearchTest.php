<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use Amp\NullCancellation;
use Mercurius\Llm\ToolCall;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\ToolCallValidator;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolRegistry;
use OpenCCK\App\Agent\Tool\ToolSearch;
use OpenCCK\App\Agent\Tool\ToolSearchTool;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeTool;
use PHPUnit\Framework\TestCase;

/**
 * Many tools of MCP servers do not go to the model whole: over a threshold it gets their names and three bridge tools.
 *
 * spec: brief/skills-mcp.md#mcp-ресурсы-и-поиск-инструментов — the search of MCP tools
 */
final class ToolSearchTest extends TestCase {
    /** @return list<ToolDefinition> */
    private static function defs(int $mcp = 3): array {
        $defs = [new ToolDefinition('read_file', 'Reads a file.', ['type' => 'object', 'properties' => ['path' => ['type' => 'string']]])];
        $defs[] = new ToolDefinition('mcp_resources', 'Resources of MCP servers.', ['type' => 'object']);
        $defs[] = new ToolDefinition('mcp_github_create_issue', 'Create an issue in a GitHub repository. Takes a title and a body.', ['type' => 'object', 'properties' => ['title' => ['type' => 'string'], 'body' => ['type' => 'string']]]);
        $defs[] = new ToolDefinition('mcp_mail_send', 'Send an email message to one or more people.', ['type' => 'object', 'properties' => ['to' => ['type' => 'string']]]);
        for ($i = 3; $i <= $mcp; $i++) {
            $defs[] = new ToolDefinition('mcp_big_tool_' . $i, str_repeat('Does a thing with many words. ', 3), ['type' => 'object', 'properties' => ['x' => ['type' => 'string', 'description' => str_repeat('a long text ', 20)]]]);
        }
        return $defs;
    }

    /**
     * @param list<ToolDefinition> $defs
     * @return list<string>
     */
    private static function names(array $defs): array {
        return array_map(static fn(ToolDefinition $d): string => $d->name, $defs);
    }

    /** @return list<ToolDefinition> */
    private static function core(): array {
        $long = ['type' => 'object', 'properties' => ['x' => ['type' => 'string', 'description' => str_repeat('about it ', 400)]]];
        return [new ToolDefinition('read_file', 'Reads a file.', ['type' => 'object']), new ToolDefinition('spending', 'Spend.', $long), new ToolDefinition('settings', 'Settings.', $long), new ToolDefinition('job_question', 'Question.', $long)];
    }

    /** spec: brief/agent-loop.md#редкие-инструменты--за-мостом */
    public function testRareToolsOfTheCoreAreBehindTheBridgeWhateverTheWindow(): void {
        $search = new ToolSearch(static fn(string $model): int => 1_000_000, deferred: ToolSearch::DEFERRED);

        $tools = $search->assemble(self::core(), 'm');
        self::assertSame(['read_file', ToolSearch::SEARCH, ToolSearch::DESCRIBE, ToolSearch::CALL], self::names($tools));
        self::assertStringContainsString('- spending: ' . \Mercurius\I18n\t('tool.line.spending'), $tools[1]->description);
        self::assertStringNotContainsString('about it', $tools[1]->description);

        self::assertSame(['read_file', 'job_question', ToolSearch::SEARCH, ToolSearch::DESCRIBE, ToolSearch::CALL], self::names($search->assemble(self::core(), 'm', ['job_question'])), 'what the run needs stays in sight');
        self::assertSame(['read_file', 'spending'], self::names($search->assemble(array_slice(self::core(), 0, 2), 'm')), 'a few characters are not worth the bridge');
        self::assertSame(self::names(self::core()), self::names((new ToolSearch(static fn(string $model): int => 1_000_000))->assemble(self::core(), 'm')));
    }

    /** a service or a machine that comes and goes does not change the request */
    public function testTheListingOfRareToolsDoesNotFollowWhatIsOff(): void {
        $search = new ToolSearch(static fn(string $model): int => 1_000_000, deferred: ToolSearch::DEFERRED);
        $core = self::core();
        $whole = $search->assemble($core, 'm');

        self::assertEquals($whole, $search->assemble([$core[0], $core[2], $core[3]], 'm', [], [$core[1]]));
        self::assertEquals($search->assemble([$core[0], $core[2], $core[3]], 'm', ['spending']), $search->assemble([$core[0], $core[2], $core[3]], 'm', ['spending'], [$core[1]]), 'one in sight is not offered while it is off');
        self::assertSame(['spending'], self::names($search->assemble([$core[1]], 'm', [], [$core[0]])), 'nor is one that is not rare');
    }

    public function testAToolThatIsOffIsDescribedWithTheReason(): void {
        $registry = new ToolRegistry();
        $registry->register(new \OpenCCK\Test\Support\MachineToolStub(false));
        $tool = new ToolSearchTool(ToolSearchTool::DESCRIBE, $registry, ['machine_stub']);
        $limits = new RunLimits(30, 100_000, 900, 120);
        $member = new Member(1, MemberType::Human, Role::admin(), null);
        $context = static fn(MemberPolicy $policy): ToolContext => new ToolContext(1, 1, $member, new NullCancellation(), policy: $policy);

        self::assertStringContainsString('"off":"' . sprintf(\Mercurius\I18n\t('tool.tool_call_validator.off_machine'), 'machine_stub') . '"', $tool->execute(['names' => ['machine_stub']], $context(new MemberPolicy(null, $limits, null, true)))->content);
        self::assertStringContainsString('not_found', $tool->execute(['names' => ['machine_stub']], $context(new MemberPolicy(['read_file'], $limits, null, true)))->content);
    }

    /** «Which voices can you speak with» went to the voices of people: the lines tell the two tools apart. */
    public function testTheLinesTellSpeechFromKnownVoicesOfPeople(): void {
        self::assertStringContainsString('voice_generate', \Mercurius\I18n\t('tool.line.voices'));
        self::assertStringContainsString('голоса озвучки', \Mercurius\I18n\t('tool.line.voice_generate'));
    }

    public function testTheSettingReplacesTheListButNotTheWayToTheRest(): void {
        self::assertSame(ToolSearch::DEFERRED, ToolSearch::deferredBy(' '));
        self::assertSame([], ToolSearch::deferredBy('none'));
        self::assertSame(['git', 'browser'], ToolSearch::deferredBy('git, self_info, browser, tool_search, ask_choice'));
    }

    /** a tool of the core described through the bridge is the agent's own text: no frame of outside data */
    public function testOnlyTextsOfMcpServersAreFramed(): void {
        $registry = new \OpenCCK\App\Agent\Tool\ToolRegistry();
        $registry->register(new FakeTool('spending'));
        $registry->register(new FakeTool('mcp_github_create_issue'));
        $context = new \OpenCCK\App\Agent\Tool\ToolContext(1, 1, new \OpenCCK\Domain\Entity\Member(1, \OpenCCK\Domain\Entity\MemberType::Human, Role::admin(), 'Owner'), new \Amp\NullCancellation(), new MemberPolicy(null, new RunLimits(30, 1000, 900, 120), null, true));
        $describe = new \OpenCCK\App\Agent\Tool\ToolSearchTool(ToolSearch::DESCRIBE, $registry, ToolSearch::DEFERRED);

        self::assertTrue($describe->execute(['names' => ['spending']], $context)->own);
        self::assertFalse($describe->execute(['names' => ['spending', 'mcp_github_create_issue']], $context)->own);
        $find = new \OpenCCK\App\Agent\Tool\ToolSearchTool(ToolSearch::SEARCH, $registry, ToolSearch::DEFERRED);
        self::assertStringContainsString('"matches":["spending"]', $find->execute(['queries' => ['spending']], $context)->content);
        self::assertStringContainsString('"matches":["spending"]', $find->execute(['queries' => ['сколько денег мы потратили, расход по моделям']], $context)->content, 'a question in plain words finds it by its line');
    }

    public function testFewMcpToolsGoAsTheyAre(): void {
        $search = new ToolSearch(static fn(string $model): int => 200_000);

        self::assertSame(self::names(self::defs()), self::names($search->assemble(self::defs(), 'm')));
    }

    public function testManyMcpToolsAreReplacedByTheBridge(): void {
        $search = new ToolSearch(static fn(string $model): int => 20_000);

        $tools = $search->assemble(self::defs(40), 'm');

        self::assertSame(['read_file', 'mcp_resources', ToolSearch::SEARCH, ToolSearch::DESCRIBE, ToolSearch::CALL], self::names($tools), 'mcp_resources is a core tool');
        self::assertStringContainsString('mcp_github_create_issue', $tools[2]->description, 'the names are listed');
        self::assertStringContainsString('Create an issue in a GitHub repository.', $tools[2]->description, 'with the first sentence');
    }

    public function testATightListingKeepsOnlyTheNames(): void {
        $search = new ToolSearch(static fn(string $model): int => 20_000, listingMaxTokens: 300);

        $description = $search->assemble(self::defs(40), 'm')[2]->description;

        self::assertStringContainsString('mcp_github_create_issue', $description);
        self::assertStringNotContainsString('Create an issue', $description);
    }

    public function testATooBigCatalogIsOnlyCounted(): void {
        $search = new ToolSearch(static fn(string $model): int => 20_000, listingMaxTokens: 20);

        $description = $search->assemble(self::defs(40), 'm')[2]->description;

        self::assertStringNotContainsString('mcp_github_create_issue', $description);
        self::assertStringContainsString('40', $description);
    }

    public function testTheBridgeIsNeverOfferedTwice(): void {
        $search = new ToolSearch(static fn(string $model): int => 20_000);
        $tools = $search->assemble(self::defs(40), 'm');

        self::assertSame(self::names($tools), self::names($search->assemble([...self::defs(40), ...array_slice($tools, 2)], 'm')));
    }

    public function testSearchFindsByTheWordsOfTheQuery(): void {
        $hits = ToolSearch::search(self::defs(40), 'github issue create', 5);

        self::assertSame('mcp_github_create_issue', $hits[0]->name ?? null);
        self::assertNotContains('mcp_mail_send', self::names($hits));
        self::assertSame(['mcp_mail_send'], self::names(ToolSearch::search(self::defs(40), 'mcp_mail_send', 5)), 'an exact name');
        self::assertSame([], ToolSearch::search(self::defs(40), 'calendar', 5));
    }

    private static function registry(): ToolRegistry {
        $registry = new ToolRegistry();
        $registry->register(new FakeTool('read_file'));
        $registry->register(new FakeTool('mcp_github_create_issue', DangerClass::Write, ['type' => 'object', 'properties' => ['title' => ['type' => 'string']], 'required' => ['title']]));
        $registry->register(new FakeTool('mcp_secret_drop'));
        $registry->register(new ToolSearchTool(ToolSearchTool::SEARCH, $registry));
        $registry->register(new ToolSearchTool(ToolSearchTool::DESCRIBE, $registry));
        return $registry;
    }

    private static function policy(): MemberPolicy {
        return new MemberPolicy(['read_file', 'mcp_github_create_issue'], new RunLimits(30, 1000, 900, 120), null, true);
    }

    public function testToolCallRunsTheToolItNames(): void {
        $validator = new ToolCallValidator(self::registry());

        $call = $validator->validate([new ToolCall('c1', ToolSearch::CALL, '{"name":"mcp_github_create_issue","arguments":{"title":"Bug"}}')], self::policy())->calls[0];

        self::assertNull($call->error);
        self::assertSame('mcp_github_create_issue', $call->call->name);
        self::assertSame(['title' => 'Bug'], $call->args);
        self::assertSame(DangerClass::Write, $call->danger, 'the danger of the tool itself');
        self::assertSame(ToolSearch::CALL, $call->wire?->name, 'the transcript keeps the call as the model made it');
        self::assertSame('c1', $call->call->id);
    }

    public function testToolCallChecksTheToolLikeADirectCall(): void {
        $validator = new ToolCallValidator(self::registry());

        $calls = $validator->validate([
            new ToolCall('c1', ToolSearch::CALL, '{"name":"mcp_secret_drop","arguments":{}}'),
            new ToolCall('c2', ToolSearch::CALL, '{"name":"mcp_github_create_issue","arguments":{}}'),
            new ToolCall('c3', ToolSearch::CALL, '{"name":"tool_call","arguments":{"name":"read_file","arguments":{}}}'),
            new ToolCall('c4', ToolSearch::CALL, '{"arguments":{}}'),
            new ToolCall('c5', ToolSearch::CALL, '{"name":"tool_search","arguments":{"queries":["x"]}}'),
        ], self::policy())->calls;

        self::assertNotNull($calls[0]->error, 'a tool the member may not use');
        self::assertNotNull($calls[1]->error, 'the schema of the tool');
        self::assertSame([null, 'read_file'], [$calls[2]->error, $calls[2]->call->name], 'a call wrapped once more is the same call');
        self::assertNotNull($calls[3]->error, 'no name');
        self::assertNotNull($calls[4]->error, 'the rest of the bridge is called itself');
        self::assertSame(ToolSearch::CALL, $calls[3]->call->name);
    }

    /** spec: brief/agent-loop.md#редкие-инструменты--за-мостом — a refusal tells the way on, else the model goes in circles */
    public function testARefusalOfTheBridgeNamesTheWayOn(): void {
        $calls = (new ToolCallValidator(self::registry()))->validate([
            new ToolCall('c1', ToolSearch::CALL, '{"name":"mcp_github_create_issue","arguments":{}}'),
            new ToolCall('c2', ToolSearch::CALL, '{"name":"tool_describe","arguments":{"names":["read_file"]}}'),
        ], self::policy())->calls;
        self::assertStringContainsString('title', (string) $calls[0]->error);
        self::assertStringContainsString(ToolSearch::DESCRIBE, (string) $calls[0]->error);
        self::assertStringContainsString(ToolSearch::DESCRIBE, (string) $calls[1]->error);
    }

    public function testSearchAndDescribeShowOnlyToolsOfTheMember(): void {
        $registry = self::registry();
        $context = new ToolContext(1, 1, new Member(1, MemberType::Human, Role::admin(), null), new NullCancellation(), self::policy());

        $found = $registry->get(ToolSearchTool::SEARCH)?->execute(['queries' => ['github issue', 'secret drop']], $context);
        $described = $registry->get(ToolSearchTool::DESCRIBE)?->execute(['names' => ['mcp_github_create_issue', 'mcp_secret_drop']], $context);

        self::assertNotNull($found);
        self::assertStringContainsString('mcp_github_create_issue', $found->content);
        self::assertStringNotContainsString('mcp_secret_drop"', str_replace('"secret drop"', '', $found->content));
        self::assertNotNull($described);
        self::assertStringContainsString('"required":["title"]', $described->content);
        self::assertStringContainsString('"not_found":["mcp_secret_drop"]', $described->content);
        self::assertTrue($registry->allows(self::policy(), ToolSearchTool::SEARCH), 'the bridge is open to anyone who has MCP tools');
    }

    /** spec: brief/agent-loop.md#редкие-инструменты--за-мостом */
    public function testASearchPointsToTheHelpOnlyWhenTheSenderHasIt(): void {
        $registry = self::registry();
        $registry->register(new FakeTool('self_info'));
        $found = static fn(MemberPolicy $policy): string => $registry->get(ToolSearchTool::SEARCH)?->execute(['queries' => ['volume of the conversation']], new ToolContext(1, 1, new Member(1, MemberType::Human, Role::admin(), null), new NullCancellation(), $policy))->content ?? '';

        self::assertStringContainsString(\Mercurius\I18n\t('tool.tool_search.about_self'), $found(new MemberPolicy(['self_info', 'mcp_github_create_issue'], new RunLimits(30, 1000, 900, 120), null, true)));
        self::assertStringNotContainsString(\Mercurius\I18n\t('tool.tool_search.about_self'), $found(self::policy()));
    }
}
