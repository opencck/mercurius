<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool\Self;

use Amp\NullCancellation;
use OpenCCK\App\Agent\Tool\Self\ConversationContextTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Service\ConversationContexts;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemoryConversationRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use PHPUnit\Framework\TestCase;

use function Mercurius\I18n\t;

/**
 * spec: brief/participants.md#контекст-беседы-в-личном-чате — the agent switches the context when asked in words
 */
final class ConversationContextToolTest extends TestCase {
    public function testTheAgentShowsAndSwitchesTheContextOfThisConversation(): void {
        $conversations = new InMemoryConversationRepository();
        $projects = new InMemoryProjectRepository();
        $projects->useConversations($conversations);
        $agentOwner = new Member(1, MemberType::Human, Role::admin(), 'Owner');
        $projects->create('Shop', 'goal', 1);
        $tool = new ConversationContextTool(new ConversationContexts($conversations, $projects), $conversations);
        $id = $conversations->openConversation(1, 'telegram', '42');
        $context = new ToolContext(1, $id, $agentOwner, new NullCancellation());

        self::assertSame(DangerClass::Read, $tool->danger(['action' => 'show']));
        self::assertSame(DangerClass::Write, $tool->danger(['action' => 'switch', 'target' => 'global']));
        $shown = $tool->execute(['action' => 'show'], $context);
        self::assertStringContainsString(t('place.name_personal'), $shown->content);
        self::assertStringContainsString('Shop', $shown->content, 'the projects to switch to');

        $switched = $tool->execute(['action' => 'switch', 'target' => 'Shop'], $context);
        self::assertFalse($switched->isError, $switched->content);
        self::assertStringContainsString(t('tool.conversation_context.next'), $switched->content);
        self::assertStringStartsWith('project:', (string) $conversations->meta($id)?->context);

        $group = new ToolContext(1, $conversations->openConversation(1, 'telegram', '-100'), $agentOwner, new NullCancellation());
        self::assertTrue($tool->execute(['action' => 'switch', 'target' => 'global'], $group)->isError);
    }

    public function testTheAgentSetsTheEffortOfARoleInThisContextWhenTheAgentOwnerAsks(): void {
        // spec: brief/models.md#усилие-мышления — in words, through the tool
        $conversations = new InMemoryConversationRepository();
        $projects = new InMemoryProjectRepository();
        $projects->useConversations($conversations);
        $places = new ConversationContexts($conversations, $projects);
        $store = new \OpenCCK\Test\Support\InMemoryReasoningEffortRepository();
        $effort = new \OpenCCK\App\Service\EffortCommands(new \OpenCCK\App\Agent\Model\ReasoningEfforts(static fn(string $key): ?string => null, $store), $store, $places);
        $tool = new ConversationContextTool($places, $conversations, $effort);
        $agentOwner = new Member(1, MemberType::Human, Role::admin(), 'Owner');
        $context = new ToolContext(1, $conversations->openConversation(1, 'telegram', '42'), $agentOwner, new NullCancellation());

        self::assertSame(DangerClass::Write, $tool->danger(['action' => 'effort', 'role' => 'main', 'effort' => 'high']));
        self::assertSame(DangerClass::Read, $tool->danger(['action' => 'effort']), 'without a level it only shows');
        $result = $tool->execute(['action' => 'effort', 'role' => 'main', 'effort' => 'high'], $context);

        self::assertFalse($result->isError, $result->content);
        self::assertSame(['main' => 'high'], $store->get(\OpenCCK\Domain\Agent\EffortScope::member(1)));
        self::assertStringContainsString('main: high', $tool->execute(['action' => 'effort'], $context)->content);
    }
}
