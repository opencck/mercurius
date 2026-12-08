<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Model\ReasoningEfforts;
use OpenCCK\App\Service\ConversationContexts;
use OpenCCK\App\Service\EffortCommands;
use OpenCCK\Domain\Agent\EffortScope;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemoryConversationRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use OpenCCK\Test\Support\InMemoryReasoningEffortRepository;

use function Mercurius\I18n\t;

/**
 * spec: brief/models.md#усилие-мышления — the owner sees and overrides the effort of the roles in the context
 */
final class EffortCommandsTest extends AsyncTestCase {
    private InMemoryConversationRepository $conversations;
    private InMemoryProjectRepository $projects;
    private ConversationContexts $places;
    private InMemoryReasoningEffortRepository $store;
    private EffortCommands $effort;
    private Member $agentOwner;

    protected function setUp(): void {
        parent::setUp();
        $this->conversations = new InMemoryConversationRepository();
        $this->projects = new InMemoryProjectRepository();
        $this->projects->useConversations($this->conversations);
        $this->places = new ConversationContexts($this->conversations, $this->projects);
        $this->store = new InMemoryReasoningEffortRepository();
        $settings = ['LLM_REASONING_EFFORT' => 'low', 'LLM_STRONG_REASONING_EFFORT' => 'high'];
        $this->effort = new EffortCommands(new ReasoningEfforts(static fn(string $key): ?string => $settings[$key] ?? null, $this->store), $this->store, $this->places);
        $this->agentOwner = new Member(1, MemberType::Human, Role::admin(), 'Owner');
    }

    private function meta(string $chatId = '42'): \OpenCCK\Domain\Agent\ConversationMeta {
        $meta = $this->conversations->meta($this->conversations->openConversation($this->agentOwner->id, 'telegram', $chatId));
        self::assertNotNull($meta);
        return $meta;
    }

    public function testWithoutAnArgumentEachRoleSaysItsEffortAndWhereItComesFrom(): void {
        $text = $this->effort->handle($this->agentOwner, $this->meta(), '');

        self::assertStringContainsString('cheap: low (' . t('effort.source.default') . ')', $text);
        self::assertStringContainsString('strong: high (' . t('effort.source.role') . ')', $text);
    }

    public function testTheAgentOwnerSetsAndLiftsTheEffortOfARoleInTheContext(): void {
        $shop = $this->projects->create('Shop', 'goal');
        $this->places->switchTo($this->agentOwner, 'telegram', '42', 'Shop');

        $said = $this->effort->handle($this->agentOwner, $this->meta(), 'main max');

        self::assertSame(['main' => 'max'], $this->store->get(EffortScope::project($shop->id)));
        self::assertStringContainsString('main: max (' . t('effort.source.context') . ')', $said);
        $this->effort->handle($this->agentOwner, $this->meta(), 'main reset');
        self::assertSame([], $this->store->get(EffortScope::project($shop->id)));
    }

    public function testThePersonalContextIsTheAgentOwnersOwn(): void {
        $this->effort->handle($this->agentOwner, $this->meta(), 'cheap medium');

        self::assertSame(['cheap' => 'medium'], $this->store->get(EffortScope::member($this->agentOwner->id)));
    }

    public function testOnlyTheAgentOwnerAndOnlyKnownRolesAndLevels(): void {
        $user = new Member(2, MemberType::Human, Role::user(), 'User');

        self::assertSame(t('effort.owner_only'), $this->effort->handle($user, $this->meta(), 'main max'));
        self::assertStringContainsString('none, minimal, low, medium, high, xhigh, max', $this->effort->handle($this->agentOwner, $this->meta(), 'main extreme'));
        self::assertStringContainsString('cheap, main, strong', $this->effort->handle($this->agentOwner, $this->meta(), 'media max'));
        self::assertSame([], $this->store->efforts);
    }

    public function testTheAgentOwnerTypesTheCommandInTheChat(): void {
        $stack = new \OpenCCK\Test\Support\AgentStack(new \OpenCCK\Test\Support\ScriptedLlm());
        $places = new ConversationContexts($stack->conversations, $this->projects);
        $stack->chat->useEffort(new EffortCommands(new ReasoningEfforts(static fn(string $key): ?string => null, $this->store), $this->store, $places), $stack->conversations);
        $agentOwner = $stack->members->ensureAgentOwner('telegram', '42', 'Owner');

        $stack->say('/effort strong max');

        self::assertSame(['strong' => 'max'], $this->store->get(EffortScope::member($agentOwner->id)));
        $sent = $stack->messenger->texts('send');
        self::assertStringContainsString('strong: max (' . t('effort.source.context') . ')', (string) end($sent));
    }

    public function testAGroupOfAProjectSaysItIsTheProjectsEffort(): void {
        $shop = $this->projects->create('Shop', 'goal');
        $this->projects->activate('telegram', '-100500', $shop->id);

        $text = $this->effort->handle($this->agentOwner, $this->meta('-100500'), 'main high');

        self::assertSame(['main' => 'high'], $this->store->get(EffortScope::project($shop->id)));
        self::assertStringContainsString('Shop', $text, 'the heading names the project, not the personal context');
    }

    public function testAGroupWithoutAProjectHasNoContextToSetIn(): void {
        self::assertSame(t('effort.no_context'), $this->effort->handle($this->agentOwner, $this->meta('-100500'), 'main max'));
    }
}
