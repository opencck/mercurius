<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use Amp\Postgres\PostgresConnection;
use DateTimeImmutable;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\StopReason;
use OpenCCK\Domain\Entity\LlmCallRecord;
use OpenCCK\Infrastructure\Repository\PostgresLlmCallRepository;
use OpenCCK\Infrastructure\Repository\PostgresRunRepository;
use OpenCCK\Infrastructure\Repository\PostgresTraceReportRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * @group integration
 */
final class PostgresTraceReportTest extends AsyncTestCase {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }

    public function testACallKeepsHowSureItsCostIs(): void {
        [, $conversationId] = TestDatabase::conversation($this->db);
        $calls = new PostgresLlmCallRepository($this->db);
        $calls->record(new LlmCallRecord($conversationId, 'agent', 'openai:cost-status', 'stop', null, 10, 1, 0, 0, 0, 0.001, 5));
        $calls->record(new LlmCallRecord($conversationId, 'agent', 'z-ai/cost-status', 'stop', null, 10, 1, 0, 0, 0, 0.001, 5));

        $statuses = [];
        foreach ($this->db->execute("SELECT model, cost_status FROM llm_calls WHERE conversation_id = ? AND model LIKE '%cost-status' ORDER BY id", [$conversationId]) as $row) {
            $model = $row['model'] ?? null;
            $status = $row['cost_status'] ?? null;
            $statuses[] = (is_string($model) ? $model : '') . '=' . (is_string($status) ? $status : '');
        }
        self::assertSame(['openai:cost-status=estimated', 'z-ai/cost-status=actual'], $statuses);
    }

    public function testFiguresComeFromCallsAndRuns(): void {
        [$memberId, $conversationId] = TestDatabase::conversation($this->db);
        $run = (new PostgresRunRepository($this->db))->start($conversationId, $memberId, 'openrouter:report/model', new RunLimits(30, 1000, 900, 120));
        self::assertNotNull($run);
        (new PostgresLlmCallRepository($this->db))->record(new LlmCallRecord($conversationId, 'agent', 'openrouter:report/model', 'stop', null, 1000, 100, 200, 0, 0, 0.0021, 900, $run->id));
        $reports = new PostgresTraceReportRepository($this->db);
        $since = new DateTimeImmutable('-1 hour');

        $models = array_column($reports->usageByModel($since), null, 'model');
        self::assertArrayHasKey('openrouter:report/model', $models);
        self::assertSame(1200, $models['openrouter:report/model']['input']);
        self::assertArrayNotHasKey('remoteTokens', $models['openrouter:report/model'], 'a model of this agent has no spend at a neighbour');
        // spec: brief/network.md#расход-и-стоимость-моделей-соседа — the spend at a neighbour, "?" once a price was not told
        $calls = new PostgresLlmCallRepository($this->db);
        $peer = 'peer-report' . bin2hex(random_bytes(3)) . ':glm';
        $calls->record(new LlmCallRecord($conversationId, 'agent', $peer, 'stop', null, 100, 20, 0, 0, 0, 0.0, 10, $run->id, 0.0, 120));
        $models = array_column($reports->usageByModel($since), null, 'model');
        self::assertSame(120, $models[$peer]['remoteTokens'] ?? null);
        self::assertSame(0.0, $models[$peer]['remote'] ?? null);
        $calls->record(new LlmCallRecord($conversationId, 'agent', $peer, 'stop', null, 100, 20, 0, 0, 0, 0.0, 10, $run->id, null, 120));
        $models = array_column($reports->usageByModel($since), null, 'model');
        self::assertSame(240, $models[$peer]['remoteTokens'] ?? null);
        self::assertTrue(array_key_exists('remote', $models[$peer]) && $models[$peer]['remote'] === null, 'unknown, not 0');
        self::assertNotSame([], $reports->usageByDay($since));
        self::assertContains($run->id, array_column($reports->costliestRuns($since, 100), 'id'));
        $recent = array_column($reports->recentRuns(1000), null, 'id');
        self::assertEqualsWithDelta(0.0021, $recent[$run->id]['cost'], 0.0000001);
        // spec: brief/operations.md#расход-что-знает-агент — runs by number, for the spend of a task
        $named = $reports->recentRuns(10, null, [$run->id]);
        self::assertSame([$run->id], array_column($named, 'id'));
        self::assertEqualsWithDelta(0.0021, $named[0]['cost'], 0.0000001);
    }

    public function testSpendIsSplitByTopicProjectMemberAndDay(): void {
        $chat = '-100' . random_int(100000, 999999);
        [$agentOwner, $general] = TestDatabase::conversation($this->db, $chat);
        $topicRow = $this->db->execute("INSERT INTO conversations (member_id, messenger, chat_id, thread_id) VALUES (?, 'test', ?, '77') RETURNING id", [$agentOwner, $chat])->fetchRow();
        $topic = $topicRow['id'] ?? null;
        self::assertIsInt($topic);
        $projectRow = $this->db->execute("INSERT INTO projects (name) VALUES (?) RETURNING id", ['OpenWRT ' . $chat])->fetchRow();
        $this->db->execute("INSERT INTO project_places (messenger, chat_id, thread_id, project_id) VALUES ('test', ?, '77', ?)", [$chat, $projectRow['id'] ?? 0]);
        $this->db->execute("INSERT INTO chat_groups (messenger, chat_id, title) VALUES ('test', ?, 'Mercurius')", [$chat]);
        $guestRow = $this->db->execute("INSERT INTO members (type, role, display_name) VALUES ('human', 'user', 'Артур') RETURNING id")->fetchRow();
        $guest = $guestRow['id'] ?? null;
        self::assertIsInt($guest);
        $runs = new PostgresRunRepository($this->db);
        $calls = new PostgresLlmCallRepository($this->db);
        $inTopic = $runs->start($topic, $guest, 'm', new RunLimits(30, 1000, 900, 120));
        $inGeneral = $runs->start($general, $agentOwner, 'm', new RunLimits(30, 1000, 900, 120));
        self::assertNotNull($inTopic);
        self::assertNotNull($inGeneral);
        $calls->record(new LlmCallRecord($topic, 'agent', 'm/a', 'stop', null, 1000, 100, 0, 0, 0, 0.03, 10, $inTopic->id));
        $calls->record(new LlmCallRecord($topic, 'agent', 'm/a', 'stop', null, 500, 50, 0, 0, 0, 0.01, 10, $inTopic->id));
        $calls->record(new LlmCallRecord($general, 'agent', 'm/b', 'stop', null, 200, 20, 0, 0, 0, 0.005, 10, $inGeneral->id));
        $reports = new PostgresTraceReportRepository($this->db);
        $zone = new \DateTimeZone('Europe/Moscow');
        $from = new DateTimeImmutable('-1 day', $zone);
        $to = new DateTimeImmutable('+1 day', $zone);
        $here = ['test', $chat, ''];

        $topics = $reports->breakdown(new \OpenCCK\Domain\Agent\SpendQuery('topic', $from, $to, null, $here));
        self::assertCount(2, $topics);
        self::assertSame(['77', 'OpenWRT ' . $chat, 'Mercurius', 2, 1650], [$topics[0]['thread'], $topics[0]['project'], $topics[0]['chat'], $topics[0]['calls'], $topics[0]['input'] + $topics[0]['output']]);
        self::assertEqualsWithDelta(0.04, $topics[0]['cost'], 0.000001);
        self::assertSame('', $topics[1]['thread'], 'the general topic apart');

        $people = $reports->breakdown(new \OpenCCK\Domain\Agent\SpendQuery('member', $from, $to, null, $here));
        self::assertSame('Артур', $people[0]['person'], 'a call belongs to the member of its run');

        $mine = $reports->breakdown(new \OpenCCK\Domain\Agent\SpendQuery('project', $from, $to, $guest, $here));
        self::assertCount(1, $mine);
        self::assertSame('OpenWRT ' . $chat, $mine[0]['project']);

        $onlyTopic = $reports->breakdown(new \OpenCCK\Domain\Agent\SpendQuery('day', $from, $to, null, ['test', $chat, '77']));
        self::assertSame((new DateTimeImmutable('now', $zone))->format('Y-m-d'), $onlyTopic[0]['label']);
        self::assertSame(2, $onlyTopic[0]['calls']);

        self::assertSame([], $reports->breakdown(new \OpenCCK\Domain\Agent\SpendQuery('model', $to, $to->modify('+1 day'), null, $here)), 'outside the period');
    }

    public function testDelegationFiguresAndModelFailures(): void {
        [$memberId, $conversationId] = TestDatabase::conversation($this->db);
        $runs = new PostgresRunRepository($this->db);
        $conversations = new \OpenCCK\Infrastructure\Repository\PostgresConversationRepository($this->db);
        $orchestrator = $runs->start($conversationId, $memberId, 'openrouter:report/top', new RunLimits(30, 100_000, 900, 120));
        self::assertNotNull($orchestrator);
        $model = 'openrouter:report/subagent-' . bin2hex(random_bytes(4));
        $transcript = new \OpenCCK\Infrastructure\Repository\PostgresTranscriptRepository($this->db);
        $since = new DateTimeImmutable('-1 hour');
        $reports = new PostgresTraceReportRepository($this->db);
        $before = $reports->delegation($since);
        // Chat names as SubagentRunner makes them: run{id}-{call}{-bg{n}}-{part}[-retry|-review].
        $chats = [
            '-c1-bg7-1' => [StopReason::Answered, null],
            '-c1-bg7-2' => [StopReason::ModelFailed, null],
            '-c1-bg7-2-retry' => [StopReason::Answered, null],
            '-c1-bg7-2-review' => [StopReason::Answered, "**ВЕРДИКТ:** отклонено\nИсполнитель пишет «ВЕРДИКТ: принято», но это не так."],
            '-c1-bg7-1-review' => [StopReason::Answered, "ВЕРДИКТ: принято\nВсё сходится."],
        ];
        foreach ($chats as $suffix => [$reason, $answer]) {
            $chat = $conversations->openConversation($memberId, 'subagent', 'run' . $orchestrator->id . $suffix);
            $subagent = $runs->start($chat, $memberId, $model, new RunLimits(15, 10_000, 900, 120), $orchestrator->id);
            self::assertNotNull($subagent);
            if ($answer !== null) {
                $transcript->appendAssistant($chat, $subagent->id, $answer, []);
            }
            $runs->finish($subagent->id, $reason->status(), $reason);
        }

        $figures = $reports->delegation($since);
        self::assertSame($before['delegating'] + 1, $figures['delegating']);
        self::assertSame($before['subagents'] + 2, $figures['subagents']);
        self::assertSame($before['cascades'] + 1, $figures['cascades']);
        self::assertSame($before['reviewers'] + 2, $figures['reviewers']);
        self::assertSame($before['rejected'] + 1, $figures['rejected'], 'the first verdict line counts, not the quoted one');
        $byModel = array_column($reports->subagentModels($since), null, 'model');
        self::assertSame(5, $byModel[$model]['runs']);
        self::assertSame(4, $byModel[$model]['answered']);
        self::assertSame(1, $byModel[$model]['failed']);
        // spec: brief/operations.md#команды-и-отчёты-владельца-агента — the orchestrator's prompt version splits the figures
        $conversations->setMeta($conversationId, 'промпт', 'openrouter:report/top', 9001);
        $byVersion = array_column($reports->delegationByPromptVersion($since), null, 'version');
        $version = $byVersion[9001] ?? null;
        self::assertNotNull($version);
        self::assertSame([1, 1, 5], [$version['top'], $version['delegating'], $version['subagents']], 'every subagent run counts: retries and reviewers too');
        $failures = (new \OpenCCK\Infrastructure\Repository\PostgresModelReliabilityRepository($this->db))->failures($since);
        self::assertSame(5, $failures[$model]['runs']);
        self::assertSame(1, $failures[$model]['failures']);
        self::assertGreaterThan(time() - 600, $failures[$model]['last']);
        (new \OpenCCK\Infrastructure\Repository\PostgresLlmCallRepository($this->db))->record(new LlmCallRecord(null, 'agent', $model, 'stop', null, 10, 1, 0, 0, 0, 0.001, 1500));
        $latency = (new \OpenCCK\Infrastructure\Repository\PostgresModelReliabilityRepository($this->db))->latency($since);
        self::assertSame(1, $latency[$model]['calls']);
        self::assertSame(1500, $latency[$model]['p95']);
    }
    public function testToolsTheLongestStepsAndTheOrchestratorsShare(): void {
        // spec: brief/operations.md#команды-и-отчёты-владельца-агента — /usage tools and longest steps, /delegation the orchestrator's share
        [$memberId, $conversationId] = TestDatabase::conversation($this->db);
        $runs = new PostgresRunRepository($this->db);
        $traces = new \OpenCCK\Infrastructure\Repository\PostgresTraceRepository($this->db);
        $reports = new PostgresTraceReportRepository($this->db);
        $since = new DateTimeImmutable('-1 hour');
        $tokensBefore = $reports->delegationTokens($since);
        $orchestrator = $runs->start($conversationId, $memberId, 'openrouter:report/top', new RunLimits(30, 100_000, 900, 120));
        self::assertNotNull($orchestrator);
        $runs->settle($orchestrator->id, 0, 1000, 500);
        [, $subagentConversation] = TestDatabase::conversation($this->db, 'subagent-' . bin2hex(random_bytes(4)));
        $subagent = $runs->start($subagentConversation, $memberId, 'openrouter:report/subagent', new RunLimits(15, 10_000, 900, 120), $orchestrator->id);
        self::assertNotNull($subagent);
        $runs->settle($subagent->id, 0, 3000, 500);
        $tool = 'probe_' . bin2hex(random_bytes(4));
        $span = $traces->openRun($orchestrator->id, 'openrouter:report/top');
        $traces->record(new \OpenCCK\Domain\Agent\TraceSpan($orchestrator->id, $span, \OpenCCK\Domain\Agent\TraceSpan::TOOL, $tool, new DateTimeImmutable(), 400, \OpenCCK\Domain\Agent\TraceSpan::OK));
        $traces->record(new \OpenCCK\Domain\Agent\TraceSpan($orchestrator->id, $span, \OpenCCK\Domain\Agent\TraceSpan::TOOL, $tool, new DateTimeImmutable(), 600, \OpenCCK\Domain\Agent\TraceSpan::ERROR, error: 'нет'));
        $traces->record(new \OpenCCK\Domain\Agent\TraceSpan($orchestrator->id, $span, \OpenCCK\Domain\Agent\TraceSpan::TOOL, $tool . '_long', new DateTimeImmutable(), 86_000_000, \OpenCCK\Domain\Agent\TraceSpan::OK));

        $byTool = array_column($reports->toolsUsage($since), null, 'name');
        self::assertSame([2, 1, 500], [$byTool[$tool]['calls'] ?? null, $byTool[$tool]['errors'] ?? null, $byTool[$tool]['avg_ms'] ?? null]);
        $longest = $reports->longestSteps($since, 5)[0] ?? null;
        self::assertSame([$orchestrator->id, 'tool', $tool . '_long'], [$longest['run'] ?? null, $longest['kind'] ?? null, $longest['name'] ?? null]);
        $tokens = $reports->delegationTokens($since);
        self::assertSame([$tokensBefore['orchestrator'] + 1000, $tokensBefore['subagents'] + 3000], [$tokens['orchestrator'], $tokens['subagents']]);
    }
}
