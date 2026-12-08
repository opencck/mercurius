<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Service\ConversationContexts;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use OpenCCK\Test\Support\ScriptedLlm;

/**
 * spec: brief/participants.md#контекст-беседы-в-личном-чате — a run works in the context of its conversation
 */
final class RunSchedulerContextTest extends AsyncTestCase {
    public function testARunInTheSharedContextGetsTheAgentOwnersConnectionsAndAMark(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('Привет!')]));
        $projects = new InMemoryProjectRepository();
        $projects->useConversations($stack->conversations);
        $places = new ConversationContexts($stack->conversations, $projects);
        $stack->scheduler->useConversationPlaces($places);
        $agentOwner = $stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        self::assertTrue($places->switchTo($agentOwner, 'telegram', '42', 'global')[0]);

        $stack->say('привет');
        $stack->scheduler->awaitIdle();

        $id = $stack->conversations->openConversation($agentOwner->id, 'telegram', '42');
        self::assertSame('owners', $stack->scheduler->policyFor($id, $agentOwner)->mcpContext);
        $edits = $stack->messenger->texts('edit');
        self::assertSame("🌐 global\n\nПривет!", end($edits));
    }

    /**
     * spec: brief/skills-mcp.md#как-сделано-каталог-замок-и-проверка-скиллов — the prompt keeps the index it was opened
     *       with; a skill saved later is told by a note even after a restart emptied the memory of what was told
     *       (found on F: eleven skills saved a day after the topic's conversation opened were never seen in it)
     */
    public function testASkillSavedLaterIsToldAfterARestartToo(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('ok'), ScriptedLlm::text('ok'), ScriptedLlm::text('ok')]));
        $stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $sandbox = new \OpenCCK\Test\Support\FakeSandbox();
        $limits = new \OpenCCK\Domain\Agent\SandboxLimits(100_000_000, 64, 60, 0, 4);
        $stack->scheduler->useSkills(new \OpenCCK\App\Skill\SkillLibrary([], $sandbox, static fn(int $id): \OpenCCK\Domain\Agent\SandboxLimits => $limits, static fn(): int => 1));

        $stack->say('привет');
        $stack->scheduler->awaitIdle();
        $sandbox->files[1]['.mercurius/skills/yt-audit/SKILL.md'] = "---\nname: yt-audit\ndescription: Аудит канала\n---\n\nШаги.";
        // a restart: what each conversation was told lives in memory only
        (new \ReflectionProperty(\OpenCCK\App\Agent\RunScheduler::class, 'skillSnapshots'))->setValue($stack->scheduler, []);
        $stack->say('что умеешь?');
        $stack->scheduler->awaitIdle();
        $stack->say('а ещё?');
        $stack->scheduler->awaitIdle();

        $last = static function (\Mercurius\Llm\ChatRequest $request): string {
            $text = '';
            foreach ($request->messages as $message) {
                $text = $message->role === \Mercurius\Llm\Role::User ? $message->content : $text;
            }
            return $text;
        };
        self::assertStringNotContainsString('yt-audit', $stack->llm->requests[1]->messages[0]->content, 'the prompt stays as it was');
        self::assertStringContainsString('yt-audit: Аудит канала', $last($stack->llm->requests[1]));
        self::assertStringNotContainsString('yt-audit', $last($stack->llm->requests[2]), 'told once');
    }

    public function testARunInAProjectWorksInTheFolderOfTheProjectAndTheAgentOwnersContextInTheRoot(): void {
        // spec: brief/agent-loop.md#папка-контекста — the folder of a run follows its context
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('ok'), ScriptedLlm::text('ok')]));
        $projects = new InMemoryProjectRepository();
        $projects->useConversations($stack->conversations);
        $places = new ConversationContexts($stack->conversations, $projects);
        $stack->scheduler->useConversationPlaces($places);
        $stack->scheduler->useProjectPolicies(new \OpenCCK\App\Service\ProjectPolicies(new \OpenCCK\Test\Support\InMemoryProjectPolicyRepository(), $projects, $stack->members, $stack->policies, $stack->registry->names(...), new \Psr\Log\NullLogger()));
        $stack->scheduler->useProjects(new \OpenCCK\App\Agent\ProjectContext($projects));
        $stack->scheduler->useSandboxHolders(new \OpenCCK\App\Service\SandboxHolders(static fn(): int => 1));
        $agentOwner = $stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $shop = $projects->create('Shop', 'goal');
        $id = $stack->conversations->openConversation($agentOwner->id, 'telegram', '42');

        $places->switchTo($agentOwner, 'telegram', '42', 'Shop');
        self::assertSame(\OpenCCK\Sandbox\Workspace::projectHolder($shop->id, 1), $stack->scheduler->policyFor($id, $agentOwner)->holder, 'the project of the owner of the agent lies in the owner\'s folder');
        $places->switchTo($agentOwner, 'telegram', '42', 'global');
        self::assertSame(0, $stack->scheduler->policyFor($id, $agentOwner)->holder);
        $places->switchTo($agentOwner, 'telegram', '42', 'personal');
        self::assertSame($agentOwner->id, $stack->scheduler->policyFor($id, $agentOwner)->holder);
    }

    public function testARunKeepsItsRoleAndTheContextOfItsEffortAndTheRequestCarriesIt(): void {
        // spec: brief/models.md#усилие-мышления — the context overrides the role, the role the common setting
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('ok'), ScriptedLlm::text('ok'), ScriptedLlm::text('ok')]));
        $projects = new InMemoryProjectRepository();
        $projects->useConversations($stack->conversations);
        $places = new ConversationContexts($stack->conversations, $projects);
        $stack->scheduler->useConversationPlaces($places);
        $overrides = new \OpenCCK\Test\Support\InMemoryReasoningEffortRepository();
        /** @var array<string, string|null> $settings */
        $settings = ['LLM_REASONING_EFFORT' => 'low', 'LLM_STRONG_REASONING_EFFORT' => 'high'];
        $stack->loop->useEfforts(new \OpenCCK\App\Agent\Model\ReasoningEfforts(static fn(string $key): ?string => $settings[$key] ?? null, $overrides));
        $stack->scheduler->useRunRoles(static fn(int $conversation): string => 'strong');
        $agentOwner = $stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $shop = $projects->create('Shop', 'goal');

        $stack->say('привет');
        $stack->scheduler->awaitIdle();
        $first = $stack->runs->find(1);
        self::assertSame(['strong', 'member:' . $agentOwner->id], [$first?->role, $first?->effortScope]);
        self::assertSame('high', $stack->llm->requests[0]->reasoningEffort, 'the setting of the role');

        $overrides->set(\OpenCCK\Domain\Agent\EffortScope::project($shop->id), 'strong', 'max');
        $places->switchTo($agentOwner, 'telegram', '42', 'Shop');
        $stack->say('ещё');
        $stack->scheduler->awaitIdle();
        self::assertSame('project:' . $shop->id, $stack->runs->find(2)?->effortScope);
        self::assertSame('max', $stack->llm->requests[1]->reasoningEffort, 'the override of the project');
    }

    public function testARunInAGroupWithoutAProjectHasNoContextOfEffort(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('ok')]));
        $projects = new InMemoryProjectRepository();
        $projects->useConversations($stack->conversations);
        $places = new ConversationContexts($stack->conversations, $projects);
        $agentOwner = $stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $id = $stack->conversations->openConversation($agentOwner->id, 'telegram', '-100500');
        $meta = $stack->conversations->meta($id);

        self::assertNotNull($meta);
        self::assertNull($places->effortScope($meta, $agentOwner));
        $shop = $projects->create('Shop', 'goal');
        $projects->activate('telegram', '-100500', $shop->id);
        self::assertSame('project:' . $shop->id, $places->effortScope($meta, $agentOwner)?->toString());
    }

    public function testALostContextIsSaidInTheAnswer(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('Привет!')]));
        $projects = new InMemoryProjectRepository();
        $projects->useConversations($stack->conversations);
        $stack->scheduler->useConversationPlaces(new ConversationContexts($stack->conversations, $projects));
        $agentOwner = $stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $id = $stack->conversations->openConversation($agentOwner->id, 'telegram', '42');
        $stack->conversations->setContext($id, 'project:999');

        $stack->say('привет');
        $stack->scheduler->awaitIdle();

        $edits = $stack->messenger->texts('edit');
        self::assertSame(\Mercurius\I18n\t('place.lost_project') . "\n\nПривет!", end($edits));
        self::assertSame('member:' . $agentOwner->id, $stack->scheduler->policyFor($id, $agentOwner)->mcpContext);
    }
}
