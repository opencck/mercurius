<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\ProjectContext;
use OpenCCK\App\Agent\Tool\Projects\ProjectEditTool;
use OpenCCK\App\Agent\Tool\Projects\ProjectTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use Mercurius\Memory\App\Audience;
use Mercurius\Memory\App\MemoryContext;
use OpenCCK\Test\Support\InMemoryConversationRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;

/**
 * spec: brief/participants.md#несколько-пользователей
 */
final class MultiUserTest extends AsyncTestCase {
    public function testAUserWorksWithTheirOwnProjectsOnly(): void {
        $members = new \OpenCCK\Test\Support\InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $visitor = $members->createVisitor('telegram', '7', 'Сергей');
        $user = $members->decideVisitor($visitor->id, Role::user(), MemberStatus::Active);
        self::assertNotNull($user);
        $projects = new InMemoryProjectRepository();
        $conversations = new InMemoryConversationRepository();
        $agentOwnerChat = $conversations->openConversation($agentOwner->id, 'telegram', '42');
        $userChat = $conversations->openConversation($user->id, 'telegram', '7');
        $edit = new ProjectEditTool($projects, $conversations);
        $view = new ProjectTool($projects, $conversations);
        $asAgentOwner = new ToolContext(1, $agentOwnerChat, $agentOwner, new NullCancellation());
        $asUser = new ToolContext(2, $userChat, $user, new NullCancellation());

        self::assertFalse($edit->execute(['action' => 'create', 'project' => 'Дом', 'text' => 'ремонт владельца'], $asAgentOwner)->isError);
        self::assertFalse($edit->execute(['action' => 'create', 'project' => 'Дом', 'text' => 'дача Сергея'], $asUser)->isError, 'the same name for another owner');

        self::assertStringContainsString('дача Сергея', $view->execute(['name' => 'Дом'], $asUser)->content);
        self::assertStringNotContainsString('ремонт владельца', $view->execute([], $asUser)->content . $view->execute(['name' => 'Дом'], $asUser)->content);
        self::assertStringContainsString('ремонт владельца', $view->execute(['name' => 'Дом'], $asAgentOwner)->content);

        // A chat bound to the owner's project gives the user nothing of it.
        $projects->activate('telegram', '7', 1);
        self::assertSame('', (new ProjectContext($projects))->block($user, 'telegram', '7'));
        self::assertTrue($edit->execute(['action' => 'brief', 'text' => 'чужое'], $asUser)->isError);
    }

    public function testLayerOneIsKeptPerMember(): void {
        self::assertSame('profile', MemoryContext::section('profile', Audience::AGENT_OWNER));
        self::assertSame('profile@member:7', MemoryContext::section('profile', Audience::member(7)));
    }
}
