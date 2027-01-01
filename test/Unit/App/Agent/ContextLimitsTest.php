<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Context\ContextLimits;
use OpenCCK\App\Agent\Tool\Memory\MyPreferencesTool;
use OpenCCK\App\Agent\Tool\Projects\ProjectEditTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Job\MemberClock;
use OpenCCK\Domain\Agent\ConversationMeta;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Repository\ContextLimitRepository;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryContextLimitRepository;
use OpenCCK\Test\Support\InMemoryMemberPrefRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;

use function Mercurius\I18n\t;

/**
 * The limits of a conversation in the context: the project's over the member's over the agent's, each value on
 * its own; the owner of a project and each member for their private chats set them through the agent.
 *
 * spec: brief/agent-loop.md#объём-беседы-и-порог-сжатия
 */
final class ContextLimitsTest extends AsyncTestCase {
    private AgentStack $stack;
    private InMemoryContextLimitRepository $limits;

    protected function setUp(): void {
        parent::setUp();
        $this->stack = new AgentStack();
        $this->limits = new InMemoryContextLimitRepository();
    }

    private function as(Member $sender, string $chat): ToolContext {
        return new ToolContext($sender->id, $this->stack->conversations->openConversation($sender->id, 'telegram', $chat), $sender, new NullCancellation());
    }

    public function testAProjectOverAMemberOverTheAgentEachValueOnItsOwn(): void {
        $agentOwner = $this->stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $private = $this->stack->conversations->openConversation($agentOwner->id, 'telegram', '42');
        $this->stack->conversations->setPrivateChat($private, true);
        $group = $this->stack->conversations->openConversation($agentOwner->id, 'telegram', '-100');
        $topic = $this->stack->conversations->openConversation($agentOwner->id, 'telegram', '-200');
        $resolver = new ContextLimits(
            $this->limits,
            $this->stack->conversations,
            static fn(ConversationMeta $meta): ?int => $meta->chatId === '-200' ? 7 : null,
            static fn(): array => [100_000, null],
        );

        self::assertSame([100_000, null], $resolver->of($private), 'the agent\'s');
        $this->limits->save(ContextLimitRepository::MEMBER, $agentOwner->id, null, 60);
        self::assertSame([100_000, 60], $resolver->of($private), 'the member\'s percent, the agent\'s tokens');
        self::assertSame([100_000, null], $resolver->of($group), 'a group without a project is not anyone\'s private chat');
        $this->limits->save(ContextLimitRepository::PROJECT, 7, 50_000, null);
        self::assertSame([50_000, null], $resolver->of($topic), 'the project\'s, not the member\'s');
    }

    public function testTheAgentOwnerOfAProjectSetsItsLimitsAndAMemberOnlySeesThem(): void {
        $agentOwner = $this->stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $member = $this->stack->members->createAgent('helper', Role::user());
        $projects = new InMemoryProjectRepository();
        $project = $projects->create('Новости', '');
        $projects->share($project->id, $member->id, 'write', null);
        $edit = new ProjectEditTool($projects, $this->stack->conversations);
        $edit->useLimits($this->limits);

        self::assertSame(sprintf(t('tool.project_edit.context_now'), 'Новости', ContextLimits::describe(null, null)), $edit->execute(['action' => 'context', 'project' => 'Новости'], $this->as($agentOwner, 'a'))->content);
        self::assertFalse($edit->execute(['action' => 'context', 'project' => 'Новости', 'tokens' => 60_000, 'percent' => 70], $this->as($agentOwner, 'a'))->isError);
        self::assertSame([60_000, 70], $this->limits->get(ContextLimitRepository::PROJECT, $project->id));
        self::assertTrue($edit->execute(['action' => 'context', 'project' => 'Новости', 'percent' => 50], $this->as($member, 'b'))->isError, 'a writer does not set them');
        self::assertTrue($edit->execute(['action' => 'context', 'project' => 'Новости', 'tokens' => 100], $this->as($agentOwner, 'a'))->isError, 'too few tokens');
        self::assertTrue($edit->execute(['action' => 'context', 'project' => 'Новости', 'percent' => 99], $this->as($agentOwner, 'a'))->isError);
        $edit->execute(['action' => 'context', 'project' => 'Новости', 'tokens' => 0], $this->as($agentOwner, 'a'));
        self::assertSame([null, 70], $this->limits->get(ContextLimitRepository::PROJECT, $project->id), '0 — back to the agent\'s');
    }

    /** spec: brief/agent-loop.md#объём-беседы-и-порог-сжатия — the line tells what holds, not what was asked */
    public function testTheLineTellsWhatHoldsAndWhy(): void {
        $big = ['a/big', 131_072, 1_000_000];
        $small = ['a/small', 32_000, 32_000];

        $unset = ContextLimits::describe(null, null, $big);
        self::assertStringContainsString(t('agent.context_limits.unset'), $unset);
        self::assertStringNotContainsString(t('agent.context_limits.window'), $unset);
        self::assertStringEndsWith(sprintf(t('agent.context_limits.why_cap'), 'a/big', 1_000_000, 131_072), $unset);
        self::assertSame(
            sprintf(t('agent.context_limits.in_force'), '300000', '131072', '60%') . sprintf(t('agent.context_limits.why_cap'), 'a/big', 1_000_000, 131_072),
            ContextLimits::describe(300_000, 60, $big),
        );
        self::assertSame(
            sprintf(t('agent.context_limits.in_force'), '60000', '32000', '60%') . sprintf(t('agent.context_limits.why_model'), 'a/small', 32_000),
            ContextLimits::describe(60_000, 60, $small),
        );
        self::assertSame(sprintf(t('agent.context_limits.in_force'), '60000', '60000', '60%'), ContextLimits::describe(60_000, 60, $big));
        self::assertSame(sprintf(t('agent.context_limits.in_force'), t('agent.context_limits.unset'), '50000', '40%'), ContextLimits::describe(null, null, $big, [50_000, 40]), 'the agent\'s own values hold');
    }

    public function testTheToolsTellWhatIsInForceInTheConversationAsked(): void {
        $agentOwner = $this->stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $projects = new InMemoryProjectRepository();
        $projects->create('Новости', '');
        $line = static fn(int $conversation, ?int $tokens, ?int $percent): string => "беседа $conversation: действует " . ($tokens ?? 0);
        $edit = new ProjectEditTool($projects, $this->stack->conversations);
        $edit->useLimits($this->limits);
        $edit->useLimitsInForce($line);
        $prefs = new InMemoryMemberPrefRepository();
        $mine = new MyPreferencesTool($prefs, new MemberClock($prefs, new \DateTimeZone('UTC'), null), $this->limits, null, $line);
        $context = $this->as($agentOwner, 'a');

        self::assertStringContainsString("беседа {$context->conversationId}: действует 60000", $edit->execute(['action' => 'context', 'project' => 'Новости', 'tokens' => 60_000], $context)->content);
        self::assertStringContainsString("беседа {$context->conversationId}: действует 0", $mine->execute([], $context)->content);
    }

    public function testAMemberSetsTheLimitsOfTheirOwnPrivateChats(): void {
        $sender = $this->stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $prefs = new InMemoryMemberPrefRepository();
        $tool = new MyPreferencesTool($prefs, new MemberClock($prefs, new \DateTimeZone('UTC'), null), $this->limits);

        $set = $tool->execute(['compact_percent' => 60], $this->as($sender, 'p'));
        self::assertFalse($set->isError, $set->content);
        self::assertStringContainsString(ContextLimits::describe(null, 60), $set->content);
        self::assertSame([null, 60], $this->limits->get(ContextLimitRepository::MEMBER, $sender->id));
        self::assertTrue($tool->execute(['context_tokens' => 10], $this->as($sender, 'p'))->isError);
    }
}
