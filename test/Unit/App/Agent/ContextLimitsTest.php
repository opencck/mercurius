<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Context\ContextLimits;
use OpenCCK\Domain\Agent\ConversationMeta;
use OpenCCK\Domain\Repository\ContextLimitRepository;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryContextLimitRepository;

/**
 * The former pair of a conversation, where a level still has it: the project's over the member's over the agent's, each
 * value on its own.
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
        $this->limits->former(ContextLimitRepository::MEMBER, $agentOwner->id, null, 60);
        self::assertSame([100_000, 60], $resolver->of($private), 'the member\'s percent, the agent\'s tokens');
        self::assertSame([100_000, null], $resolver->of($group), 'a group without a project is not anyone\'s private chat');
        $this->limits->former(ContextLimitRepository::PROJECT, 7, 50_000, null);
        self::assertSame([50_000, null], $resolver->of($topic), 'the project\'s, not the member\'s');
    }
}
