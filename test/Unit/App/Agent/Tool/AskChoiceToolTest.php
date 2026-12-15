<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\ChoiceQuestions;
use OpenCCK\App\Agent\Tool\Messaging\AskChoiceTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryConversationRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;

use function Amp\async;
use function Amp\delay;
use function Mercurius\I18n\t;

/** spec: brief/agent-loop.md#вопрос-с-вариантами */
final class AskChoiceToolTest extends AsyncTestCase {
    public function testTheQuestionGoesToTheChatOfTheRunAndItsAnswerToTheModel(): void {
        $messenger = new FakeMessenger();
        $members = new InMemoryMemberRepository();
        $vera = $members->createVisitor('telegram', '77', 'Vera');
        $vera = $members->decideVisitor($vera->id, Role::user(), MemberStatus::Active) ?? $vera;
        $conversations = new InMemoryConversationRepository();
        $conversation = $conversations->openConversation($vera->id, 'telegram', '-5', '12');
        $questions = new ChoiceQuestions($messenger, $members, 5.0);
        $tool = new AskChoiceTool($questions, $conversations, ['telegram', 'slack', 'ws']);
        $context = new ToolContext(1, $conversation, $vera, new NullCancellation());

        $result = async(fn() => $tool->execute(['question' => 'Формат?', 'options' => ['PDF', 'Таблица'], 'recommended' => 1], $context));
        delay(0.01);
        self::assertSame(['send', '-5', $messenger->log[0][2]], $messenger->log[0]);
        self::assertSame(['12'], $messenger->threads, 'into the topic of the run');
        self::assertTrue($questions->heard($conversation, $vera, '2'));

        $done = $result->await();
        self::assertInstanceOf(\OpenCCK\App\Agent\Tool\ToolResult::class, $done);
        self::assertFalse($done->isError);
        self::assertSame('{"outcome":"answered","choice":"Таблица","number":2}', $done->content);
        self::assertSame(AskChoiceTool::NAME, $tool->definition()->name);
    }

    public function testNobodyToAskWithoutAPersonInAChat(): void {
        $members = new InMemoryMemberRepository();
        $vera = $members->createVisitor('telegram', '77', 'Vera');
        $conversations = new InMemoryConversationRepository();
        $job = $conversations->openConversation($vera->id, 'subagent', 'part-1');
        $tool = new AskChoiceTool(new ChoiceQuestions(new FakeMessenger(), $members), $conversations, ['telegram', 'slack', 'ws']);

        $result = $tool->execute(['question' => 'Формат?'], new ToolContext(1, $job, $vera, new NullCancellation()));

        self::assertTrue($result->isError);
        self::assertSame(t('tool.ask_choice.nobody'), $result->content);
    }
}
