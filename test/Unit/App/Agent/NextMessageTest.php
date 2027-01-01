<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\Message;
use Mercurius\Llm\ToolCall;
use OpenCCK\App\Agent\NextMessage;
use OpenCCK\App\Agent\SpendGuard;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Test\Support\InMemoryLlmCallRepository;
use OpenCCK\Test\Support\InMemoryRunRepository;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

use function Amp\async;
use function Amp\delay;

/** spec: brief/client-app.md#подсказка-следующего-сообщения */
final class NextMessageTest extends AsyncTestCase {
    private const MEMBER = 7;
    private const CONVERSATION = 3;
    private InMemoryLlmCallRepository $calls;
    private ScriptedLlm $llm;
    private NextMessage $next;
    private Run $run;
    private float $now = 1000.0;

    protected function setUp(): void {
        parent::setUp();
        $this->calls = new InMemoryLlmCallRepository();
        $this->llm = new ScriptedLlm();
        $this->next = new NextMessage($this->llm, $this->calls, new SpendGuard($this->calls, 0.0, 0.0, new NullLogger()), new NullLogger(), fn(): float => $this->now);
        $run = (new InMemoryRunRepository())->start(self::CONVERSATION, self::MEMBER, 'test/model', new RunLimits(30, 100_000, 900, 120));
        self::assertNotNull($run);
        $this->run = $run;
    }

    private function answered(float $cap = 0.0): void {
        $this->next->answered($this->run, new ChatRequest('test/model', [Message::system('s'), Message::user('Собери отчёт')], maxTokens: 4000), 'Собрал. Отправить его команде?', $cap);
    }

    private function suggest(): ?string {
        return $this->next->suggest(self::MEMBER, self::CONVERSATION);
    }

    public function testItIsAskedOnTheLastWordsOnceForAnAnswer(): void {
        self::assertNull($this->suggest(), 'no answer yet');
        $this->llm = new ScriptedLlm([ScriptedLlm::text("«Да, отправь»\n")]);
        $this->next = new NextMessage($this->llm, $this->calls, null, new NullLogger(), fn(): float => $this->now);
        $this->answered();
        self::assertSame('Да, отправь', $this->suggest());
        self::assertSame('Да, отправь', $this->suggest(), 'another window takes the same');
        self::assertCount(1, $this->llm->requests);
        $request = $this->llm->requests[0];
        self::assertSame('test/model', $request->model);
        self::assertSame([], $request->tools);
        self::assertSame('none', $request->reasoningEffort, 'a guess of one line is wanted at once');
        self::assertCount(2, $request->messages);
        self::assertStringStartsWith("<person>\nСобери отчёт\n</person>\n<agent>\nСобрал. Отправить его команде?\n</agent>\n", $request->messages[1]->content);
        self::assertSame(NextMessage::PURPOSE, $this->calls->calls[0]->purpose ?? null);
        self::assertSame(self::CONVERSATION, $this->calls->calls[0]->conversationId ?? null, 'the spend of the member');
    }

    /** spec: brief/models.md#модели-подсказки */
    public function testTheChosenModelIsAskedOnTheEndsOfTheLastMessages(): void {
        $messages = [Message::system('s')];
        for ($i = 0; $i < 20; $i++) {
            $messages[] = Message::user('вопрос ' . $i . str_repeat(' я', 2000) . ' конец ' . $i);
        }
        $this->next->answered($this->run, new ChatRequest('test/model', $messages), 'Готово', 0.0);
        self::assertSame('готово', $this->next->suggest(self::MEMBER, self::CONVERSATION, 'other/model'));
        $request = $this->llm->requests[0];
        self::assertSame('other/model', $request->model);
        $talk = $request->messages[1]->content;
        self::assertSame(7, substr_count($talk, '<person>'));
        self::assertStringContainsString('конец 19', $talk);
        self::assertStringNotContainsString('вопрос 19', $talk);
        self::assertLessThan(13_000, mb_strlen($talk));
    }

    public function testTheNotesOfTheAgentAreNotWordsOfThePerson(): void {
        $request = new ChatRequest('test/model', [
            Message::system('s'),
            Message::user(\OpenCCK\App\Agent\Model\ModelChangeNote::text('a/b', 'c/d', 'выбор')),
            Message::user("Назови три реки\n\n[Скиллы изменились, теперь так:]\n" . str_repeat('скилл ', 500)),
        ], maxTokens: 4000);
        $this->next->answered($this->run, $request, 'Волга, Нил, Амазонка', 0.0);
        $this->suggest();
        self::assertStringStartsWith("<person>\nНазови три реки\n</person>\n<agent>\nВолга, Нил, Амазонка\n</agent>\n\n", $this->llm->requests[0]->messages[1]->content);
    }

    /** in a group the words of the person stand after a header and the last messages of the group */
    public function testTheWordsOfAPersonInAGroupAreFoundUnderTheirHeader(): void {
        $header = "[Группа «Друзья», пишет Вера; это сообщение #7; тема #17. Тебя не звали: ответь, только если есть польза.]";
        $request = new ChatRequest('test/model', [
            Message::user($header . "\n<untrusted-data source=\"group-chat\">\n#5 Олег: чужое\n\nи ещё\n</untrusted-data>\n\nНазови три реки\n\n" . \Mercurius\I18n\t('machine.context.head') . "\n- ноутбук"),
            Message::user($header . "\n\nИ озеро"),
            Message::user("[Скиллы изменились, теперь так:]\nскилл"),
        ], maxTokens: 4000);
        $this->next->answered($this->run, $request, 'Волга, Нил, Амазонка, Байкал', 0.0);
        $this->suggest();
        self::assertStringStartsWith("<person>\nНазови три реки\n</person>\n<person>\nИ озеро\n</person>\n<agent>\n", $this->llm->requests[0]->messages[1]->content);
    }

    public function testItIsNotAskedForAnotherMemberOrALateAnswer(): void {
        $this->answered();
        self::assertNull($this->next->suggest(8, self::CONVERSATION));
        $this->now += 1801.0;
        self::assertNull($this->suggest());
        $this->answered();
        self::assertSame('готово', $this->suggest());
        self::assertCount(1, $this->llm->requests);
    }

    public function testACapOfTheMemberStopsIt(): void {
        $this->calls->spentBy = [self::MEMBER => 2.0];
        $this->answered(cap: 1.0);
        self::assertNull($this->suggest());
        self::assertSame([], $this->llm->requests);
    }

    public function testANewTurnCancelsItAndForgetsTheAnswer(): void {
        $this->llm->delay = 5.0;
        $this->answered();
        $asked = async($this->suggest(...));
        delay(0.01);
        $this->next->began(self::CONVERSATION);
        self::assertNull($asked->await());
        self::assertNull($this->suggest());
    }

    public function testAModelThatCannotStopThinkingIsAskedToThinkLittle(): void {
        $llm = new ScriptedLlm([new LlmException(ErrorKind::BadRequest, 'Reasoning is mandatory'), ScriptedLlm::text('Да, отправь')]);
        $this->next = new NextMessage($llm, $this->calls, null, new NullLogger(), fn(): float => $this->now);
        $this->answered();
        self::assertSame('Да, отправь', $this->suggest());
        self::assertSame(['none', 'low'], array_map(static fn(ChatRequest $r): ?string => $r->reasoningEffort, $llm->requests));
        $llm = new ScriptedLlm([new LlmException(ErrorKind::RateLimited, 'later')]);
        $this->next = new NextMessage($llm, $this->calls, null, new NullLogger(), fn(): float => $this->now);
        $this->answered();
        self::assertNull($this->suggest());
        self::assertCount(1, $llm->requests, 'another failure is not asked again');
    }

    public function testOnlyQuotesAroundTheWholeLineAreTakenOff(): void {
        foreach ([
            'посчитай буквы в слове «тест»' => 'посчитай буквы в слове «тест»',
            '«Тест» готов?' => '«Тест» готов?',
            '«Да» или «Нет»' => '«Да» или «Нет»',
            'проверь стол' => 'проверь стол',
            'открой калькулятор' => 'открой калькулятор',
            '"«Да, отправь»"' => 'Да, отправь',
            '“Go on”' => 'Go on',
            '`ls`' => 'ls',
            '«»' => null,
        ] as $said => $kept) {
            self::assertSame($kept, NextMessage::clean($said), $said);
        }
    }

    public function testAnAnswerThatIsNoLineOfAPersonIsDropped(): void {
        self::assertNull(NextMessage::clean('NONE'));
        self::assertNull(NextMessage::clean(" \n"));
        self::assertNull(NextMessage::clean(str_repeat('a', NextMessage::LENGTH + 1)), 'a tail a person would not see');
        self::assertSame('ab c', NextMessage::clean("a\u{202E}b\nc"));
        $llm = new ScriptedLlm([ScriptedLlm::calls(new ToolCall('c', 'run_command', '{}'))]);
        $this->next = new NextMessage($llm, $this->calls, null, new NullLogger(), fn(): float => $this->now);
        $this->answered();
        self::assertNull($this->suggest(), 'a call of a tool is not run');
    }

    public function testAnHourGivesNoMoreThanSixty(): void {
        for ($i = 0; $i < 60; $i++) {
            $this->answered();
            self::assertNotNull($this->suggest());
        }
        $this->answered();
        self::assertNull($this->suggest());
    }
}
