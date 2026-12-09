<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use Amp\NullCancellation;
use Mercurius\Memory\App\WordAliases;
use Mercurius\Memory\Domain\ContentScreen;
use Mercurius\Memory\Domain\TextAnalyzer;
use Mercurius\Memory\Infrastructure\InMemoryWordAliasStore;
use Mercurius\Memory\Infrastructure\InMemoryMemoryStore;
use OpenCCK\App\Agent\Tool\Memory\WordAliasTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use PHPUnit\Framework\TestCase;

/**
 * The agent fills the owner's table of words itself, in a conversation of the owner only; reading it is harmless.
 *
 * spec: brief/memory.md#словари
 */
final class MemoryAliasToolTest extends TestCase {
    public function testTheAgentAddsAGroupForTheAgentOwnerOnly(): void {
        $tool = new WordAliasTool(new WordAliases(new InMemoryWordAliasStore(), new TextAnalyzer(), new InMemoryMemoryStore(), new ContentScreen()));
        $agentOwner = new ToolContext(1, 1, new Member(1, MemberType::Human, Role::admin(), 'owner'), new NullCancellation());
        $guest = new ToolContext(2, 2, new Member(5, MemberType::Human, Role::user(), 'guest'), new NullCancellation());

        self::assertFalse($tool->execute(['action' => 'add', 'words' => ['прокс', 'proxmox']], $agentOwner)->isError);
        self::assertTrue($tool->execute(['action' => 'add', 'words' => ['кубер', 'kubernetes']], $guest)->isError);
        self::assertStringContainsString('#1: прокс, proxmox', $tool->execute(['action' => 'list'], $guest)->content);
        self::assertSame(DangerClass::Read, $tool->danger(['action' => 'list']));
        self::assertSame(DangerClass::Write, $tool->danger(['action' => 'add']));
    }
}
