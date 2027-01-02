<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\Message;
use OpenCCK\Domain\Agent\MessageView;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\ScriptedLlm;

/** The stack reads a window of 10 messages when the history is not pinned. */
final class HistoryStartTest extends AsyncTestCase {
    private static function stack(bool $pinned, int $turns): AgentStack {
        $stack = new AgentStack(new ScriptedLlm(array_fill(0, $turns, ScriptedLlm::text('ok'))));
        $stack->conversations->pinned = $pinned;
        return $stack;
    }

    private static function settle(): void {
        \Amp\delay(0.05);
    }

    /** @return list<string> */
    private static function texts(ChatRequest $request): array {
        return array_map(static fn(Message $message): string => $message->content, $request->messages);
    }

    private static function talk(AgentStack $stack, int $turns): void {
        for ($i = 0; $i < $turns; $i++) {
            $stack->say('word ' . $i);
            self::settle();
        }
    }

    public function testThePinnedHistoryOnlyGrows(): void {
        $stack = self::stack(true, 9);
        self::talk($stack, 9);

        $before = self::texts($stack->llm->requests[7]);
        self::assertSame($before, array_slice(self::texts($stack->llm->requests[8]), 0, count($before)));
    }

    public function testWithoutThePinTheWindowMoves(): void {
        $stack = self::stack(false, 9);
        self::talk($stack, 9);

        $before = self::texts($stack->llm->requests[7]);
        self::assertNotSame($before, array_slice(self::texts($stack->llm->requests[8]), 0, count($before)));
    }

    public function testOutsideTextOfTheHistoryMarksTheNextRunButNotAfterNew(): void {
        $stack = self::stack(true, 4);
        self::talk($stack, 1);
        $stack->runs->markOutside(1, 'web_read');
        self::talk($stack, 1);
        self::assertSame('web_read', $stack->runs->find(2)?->outside);

        $stack->say('/new');
        self::talk($stack, 1);
        self::assertNull($stack->runs->find(3)?->outside);
    }

    public function testWithoutThePinTheHistoryDoesNotMark(): void {
        $stack = self::stack(false, 2);
        self::talk($stack, 1);
        $stack->runs->markOutside(1, 'web_read');
        self::talk($stack, 1);
        self::assertNull($stack->runs->find(2)?->outside);
    }

    /** spec: brief/agent-loop.md#происхождение-контекста */
    public function testWordsOfLastWeekStillNarrowTheRunOfAGroup(): void {
        foreach ([true, false] as $pinned) {
            $stack = self::stack($pinned, 2);
            // nobody spoke in the last day
            $stack->scheduler->useGroupSenders(static fn(string $messenger, string $chat, string $thread): array => []);
            $stack->sayInGroup('first');
            self::settle();
            $agentOwner = $stack->members->findByMessengerAccount('telegram', '42');
            self::assertNotNull($agentOwner);
            $conversation = $stack->runs->find(1)->conversationId ?? 0;
            $whole = $stack->scheduler->policyFor($conversation, $agentOwner);

            $stack->transcript->views[0] = new MessageView(MessageView::MEMBER, [], [0]);
            $now = $stack->scheduler->policyFor($conversation, $agentOwner);

            self::assertSame($pinned, $now->tools !== $whole->tools || $now->readOnly !== $whole->readOnly, $pinned ? 'pinned' : 'window');
        }
    }

    public function testAMessageOfAGroupKeepsWhoseWordsWereShownWithIt(): void {
        $stack = self::stack(true, 1);
        $stack->scheduler->useGroupSenders(static fn(string $messenger, string $chat, string $thread): array => ['42', '777']);
        $stack->sayInGroup('hello');
        self::settle();

        self::assertSame([0], $stack->transcript->views[0]?->authors);
    }
}
