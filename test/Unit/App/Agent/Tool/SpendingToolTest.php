<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Tool\Self\SpendingTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Service\TraceReports;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeTraceReports;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryRunRepository;
use OpenCCK\Test\Support\InMemoryTraceRepository;

/**
 * The agent answers "how many tokens did this take" from the run's own records, not a guess.
 */
final class SpendingToolTest extends AsyncTestCase {
    public function testARunIsFoundByTheMessageItWrote(): void {
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $runs = new InMemoryRunRepository();
        $limits = new RunLimits(30, 100_000, 900, 120);
        $old = $runs->start(1, $agentOwner->id, 'm', $limits);
        self::assertNotNull($old);
        $runs->settle($old->id, 0, 10_071, 0);
        $runs->finish($old->id, \OpenCCK\Domain\Agent\RunStatus::Done, \OpenCCK\Domain\Agent\StopReason::Answered);
        $now = $runs->start(1, $agentOwner->id, 'm', $limits);
        self::assertNotNull($now);
        $conversations = new \OpenCCK\Test\Support\InMemoryConversationRepository();
        $conversation = $conversations->openConversation($agentOwner->id, 'telegram', '42');
        $messages = new \OpenCCK\Test\Support\InMemoryRunMessageRepository();
        $messages->record($old->id, 'telegram', '42', '295');
        $tool = new SpendingTool(new TraceReports(new FakeTraceReports(), new InMemoryTraceRepository()), $runs, $messages, $conversations);
        $context = new ToolContext($now->id, $conversation, $agentOwner, new NullCancellation());

        $found = $tool->execute(['message_id' => 295], $context);
        self::assertStringContainsString('Сообщение #295 написал запуск #' . $old->id, $found->content);
        self::assertTrue($tool->execute(['message_id' => 296], $context)->isError, 'an unknown message is not guessed');
    }

    public function testTheAgentAsksWhatIsLeftOnTheSubscriptionsAndKeys(): void {
        // spec: brief/models.md#остатки-подписок-и-ключей
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $tool = new SpendingTool(new TraceReports(new FakeTraceReports(), new InMemoryTraceRepository()), new InMemoryRunRepository());
        $tool->useQuotas(new \OpenCCK\App\Agent\Model\ProviderQuotas(['openrouter' => static fn(\Amp\Cancellation $c): array => ['баланс $12.50']], ['openai']));
        $context = new ToolContext(1, 1, $agentOwner, new NullCancellation());

        self::assertStringContainsString('"quota"', (string) json_encode($tool->definition()->parameters));
        $all = $tool->execute(['action' => 'quota'], $context);
        self::assertStringContainsString('• openrouter: баланс $12.50', $all->content);
        self::assertStringContainsString('• openai: ' . \Mercurius\I18n\t('quota.not_reported'), $all->content);
        self::assertStringNotContainsString('openrouter', $tool->execute(['action' => 'quota', 'provider' => 'openai'], $context)->content);
        self::assertTrue($tool->execute(['action' => 'quota', 'provider' => 'gemini'], $context)->isError);
    }

    public function testTheSpendOfATaskIsTheSumOfItsRuns(): void {
        // spec: brief/operations.md#расход-что-знает-агент — the spend of a task is counted from its runs, never estimated
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $figures = new FakeTraceReports();
        $row = static fn(int $id, float $cost): array => ['id' => $id, 'status' => 'done', 'reason' => 'answered', 'model' => 'openrouter:z-ai/glm-5.3-flash', 'turns' => 3, 'tokens' => 100_000, 'active_ms' => 5000, 'cost' => $cost, 'started' => '2026-11-19 15:34'];
        $figures->runs = [$row(653, 0.0104), $row(652, 0.0119), $row(646, 0.0319), $row(645, 0.0)];
        $tool = new SpendingTool(new TraceReports($figures, new InMemoryTraceRepository()), new InMemoryRunRepository());
        $context = new ToolContext(1, 1, $agentOwner, new NullCancellation());

        $result = $tool->execute(['action' => 'runs', 'run_ids' => [646, 652, 653]], $context);

        self::assertFalse($result->isError, $result->content);
        self::assertSame([646, 652, 653], $figures->idsAsked);
        self::assertStringContainsString('$0.0542', $result->content, 'the total of the three runs');
        self::assertStringNotContainsString('#645', $result->content);
        self::assertTrue($tool->execute(['action' => 'runs'], $context)->isError, 'no numbers — no guess');
    }

    public function testTheCurrentRunReportsWhatItHasSpentSoFar(): void {
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $visitor = $members->createVisitor('telegram', '7', 'Гость');
        $members->decideVisitor($visitor->id, Role::user(), MemberStatus::Active);
        $user = $members->find($visitor->id);
        self::assertNotNull($user);
        $runs = new InMemoryRunRepository();
        $limits = new RunLimits(30, 100_000, 900, 120);
        $mine = $runs->start(1, $agentOwner->id, 'm', $limits);
        $theirs = $runs->start(2, $user->id, 'm', $limits);
        self::assertNotNull($mine);
        self::assertNotNull($theirs);
        $runs->settle($mine->id, 0, 3391, 0);
        $runs->settle($mine->id, 0, 1200, 0);
        $tool = new SpendingTool(new TraceReports(new FakeTraceReports(), new InMemoryTraceRepository()), $runs);

        $now = $tool->execute([], new ToolContext($mine->id, 1, $agentOwner, new NullCancellation()))->content;
        self::assertStringContainsString('Запуск #' . $mine->id . ' идёт сейчас: потрачено 4591 токенов за 2 вызовов модели', $now);

        $context = new ToolContext($theirs->id, 2, $user, new NullCancellation());
        self::assertStringContainsString('0 токенов', $tool->execute(['action' => 'run'], $context)->content);
        self::assertTrue($tool->execute(['run_id' => $mine->id], $context)->isError, 'a member sees only their own runs');
        self::assertTrue($tool->execute(['action' => 'days'], $context)->isError, 'overall spend is the owner\'s');
    }

    /** @return array{SpendingTool, FakeTraceReports, \OpenCCK\Domain\Entity\Member, \OpenCCK\Domain\Entity\Member, int} */
    private static function spendTool(): array {
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Сергей');
        $visitor = $members->createVisitor('telegram', '7', 'Артур');
        $user = $members->decideVisitor($visitor->id, Role::user(), MemberStatus::Active) ?? $visitor;
        $conversations = new \OpenCCK\Test\Support\InMemoryConversationRepository();
        $topic = $conversations->openConversation($agentOwner->id, 'telegram', '-100500', '119');
        $figures = new FakeTraceReports();
        $figures->breakdown = [
            ['chat' => 'Mercurius', 'chatId' => '-100500', 'thread' => '119', 'project' => 'OpenWRT', 'person' => null, 'label' => '', 'calls' => 10, 'input' => 300_000, 'output' => 7_000, 'cost' => 0.0221],
            ['chat' => null, 'chatId' => '42', 'thread' => '', 'project' => null, 'person' => 'Сергей', 'label' => '', 'calls' => 3, 'input' => 9_000, 'output' => 500, 'cost' => 0.5],
        ];
        $tool = new SpendingTool(new TraceReports($figures, new InMemoryTraceRepository()), new InMemoryRunRepository(), null, $conversations, $members, 'Europe/Moscow');
        return [$tool, $figures, $agentOwner, $user, $topic];
    }

    public function testSpendIsBrokenDownByTopicForAPeriodInTheAgentOwnersZone(): void {
        [$tool, $figures, $agentOwner, , $topic] = self::spendTool();

        $result = $tool->execute(['action' => 'breakdown', 'by' => 'topic', 'from' => '2026-11-01', 'to' => '2026-11-17'], new ToolContext(1, $topic, $agentOwner, new NullCancellation()));

        self::assertFalse($result->isError, $result->content);
        $query = $figures->lastQuery;
        self::assertNotNull($query);
        self::assertSame('topic', $query->by);
        self::assertSame('2026-11-01T00:00:00+03:00', $query->from->format('c'), 'days are the owner\'s days');
        self::assertSame('2026-11-18T00:00:00+03:00', $query->to->format('c'), 'the last day is included');
        self::assertNull($query->memberId);
        self::assertStringContainsString('Mercurius / OpenWRT', $result->content);
        self::assertStringContainsString('личный чат: Сергей', $result->content);
        self::assertStringContainsString('$0.5221', $result->content, 'the total');
    }

    public function testHereNarrowsToThisTopicAndAPersonIsFoundByName(): void {
        [$tool, $figures, $agentOwner, $user, $topic] = self::spendTool();
        $context = new ToolContext(1, $topic, $agentOwner, new NullCancellation());

        $tool->execute(['action' => 'breakdown', 'by' => 'day', 'days' => 7, 'here' => true, 'member' => 'артур'], $context);

        $query = $figures->lastQuery;
        self::assertNotNull($query);
        self::assertSame(['telegram', '-100500', '119'], $query->place);
        self::assertSame($user->id, $query->memberId);
        self::assertTrue($tool->execute(['action' => 'breakdown', 'by' => 'chat', 'member' => 'Никто'], $context)->isError);
        self::assertTrue($tool->execute(['action' => 'breakdown', 'by' => 'chat', 'from' => '17.11.2026'], $context)->isError, 'a date is YYYY-MM-DD');
    }

    public function testAMemberSeesOnlyTheirOwnSpend(): void {
        [$tool, $figures, $agentOwner, $user, $topic] = self::spendTool();

        $result = $tool->execute(['action' => 'breakdown', 'by' => 'topic', 'member' => 'Сергей'], new ToolContext(1, $topic, $user, new NullCancellation()));

        self::assertFalse($result->isError);
        $query = $figures->lastQuery;
        self::assertNotNull($query);
        self::assertSame($user->id, $query->memberId, 'whoever they name, they get their own figures');
        self::assertNotSame($agentOwner->id, $query->memberId);
    }
}
