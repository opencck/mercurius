<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Memory\App\MemoryContext;
use Mercurius\Memory\App\Recall;
use Mercurius\Memory\Domain\Fact;
use Mercurius\Memory\Domain\TextAnalyzer;
use OpenCCK\Test\Support\AgentStack;
use Mercurius\Memory\Infrastructure\InMemoryMemoryStore;
use OpenCCK\Test\Support\ScriptedLlm;

final class RunSchedulerMemoryTest extends AsyncTestCase {
    private AgentStack $stack;
    private InMemoryMemoryStore $store;

    protected function setUp(): void {
        parent::setUp();
        $this->stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('ок'), ScriptedLlm::text('ок')]));
        $this->store = new InMemoryMemoryStore();
        $analyzer = new TextAnalyzer();
        $text = 'Владелец пьёт кофе без сахара';
        $this->store->addFact('owner', Fact::KNOWLEDGE, $text, $analyzer->keys($text), 0.9, Fact::AGENT_OWNER_SAID, null);
        $this->store->setCore('member_profile', 'Владелец любит короткие ответы');
        $this->stack->scheduler->useMemory(new MemoryContext($this->store, new Recall($this->store, $analyzer)));
    }

    private function userMessage(): string {
        $last = array_slice($this->stack->llm->requests[0]->messages, -1)[0] ?? null;
        self::assertNotNull($last);
        return $last->content;
    }

    public function testAgentOwnerInPrivateGetsFactsAndTheCore(): void {
        $this->stack->say('Какой кофе я пью?');
        $this->stack->scheduler->awaitIdle();

        $user = $this->userMessage();
        self::assertStringStartsWith('Какой кофе я пью?', $user);
        self::assertStringContainsString('untrusted-data source="memory"', $user);
        self::assertStringContainsString('Владелец пьёт кофе без сахара', $user);
        self::assertStringContainsString('Владелец любит короткие ответы', $this->stack->llm->requests[0]->messages[0]->content);
    }

    /** a block added to a message without its key in MemberWords::BLOCKS fails here */
    public function testWhatTheQueueStoresGivesBackTheWordsSaid(): void {
        $llm = new ScriptedLlm([
            ScriptedLlm::calls(new \Mercurius\Llm\ToolCall('t1', 'todo_list', '{"todos":[{"id":"1","content":"купить билеты","status":"pending"}]}')),
            ScriptedLlm::text('ок'),
            ScriptedLlm::text('ок'),
        ]);
        $stack = new AgentStack($llm);
        $analyzer = new TextAnalyzer();
        $stack->scheduler->useMemory(new MemoryContext($this->store, new Recall($this->store, $analyzer)));
        $todo = new \Mercurius\Todo\Infrastructure\InMemoryTodoStore();
        $stack->registry->register(new \OpenCCK\App\Agent\Tool\Todo\TodoListTool($todo));
        $stack->scheduler->usePlan(new \OpenCCK\App\Agent\ConversationTodoList($todo));
        $sandbox = new \OpenCCK\Test\Support\FakeSandbox();
        $limits = new \OpenCCK\Domain\Agent\SandboxLimits(100_000_000, 64, 60, 0, 4);
        $stack->scheduler->useSkills(new \OpenCCK\App\Skill\SkillLibrary([], $sandbox, static fn(int $id): \OpenCCK\Domain\Agent\SandboxLimits => $limits, static fn(): int => 1));
        $stack->say('привет');
        $stack->scheduler->awaitIdle();
        $sandbox->files[1]['.mercurius/skills/yt-audit/SKILL.md'] = "---\nname: yt-audit\ndescription: Аудит канала\n---\n\nШаги.";
        $stack->scheduler->useJobQuestions(static fn(): string => \Mercurius\I18n\t('job.question.block') . "\nВопрос #1");
        $stack->scheduler->useMachines(static fn(): array => [new \OpenCCK\App\Machine\MachineLine(1, 'ноутбук', 'ноутбук (#1)')]);

        $stack->say('Какой кофе я пью?');
        $stack->scheduler->awaitIdle();

        $messages = $llm->requests[2]->messages;
        $stored = (end($messages) ?: \Mercurius\Llm\Message::user(''))->content;
        foreach (['untrusted-data source="memory"', 'yt-audit', 'купить билеты', 'Вопрос #1', 'ноутбук'] as $added) {
            self::assertStringContainsString($added, $stored);
        }
        self::assertSame('Какой кофе я пью?', \OpenCCK\App\Agent\MemberWords::of($stored));
        self::assertSame(0, (new \Mercurius\Memory\App\Corroboration(new TextAnalyzer(), \OpenCCK\App\Agent\MemberWords::of(...)))
            ->days('Собирается купить билеты', [[$stored, 1_763_337_600]], new \DateTimeZone('UTC')), 'the plan of the agent does not confirm a fact');
    }

    /** spec: brief/agent-loop.md#список-дел-беседы — an open list told before stays in the conversation */
    public function testAClosedTodoListIsToldOnce(): void {
        $llm = new ScriptedLlm(array_fill(0, 4, ScriptedLlm::text('ок')));
        $stack = new AgentStack($llm);
        $todo = new \Mercurius\Todo\Infrastructure\InMemoryTodoStore();
        $stack->scheduler->usePlan(new \OpenCCK\App\Agent\ConversationTodoList($todo));
        $closed = \Mercurius\I18n\t('agent.todo.closed');
        $say = static function (string $text) use ($stack, $llm): string {
            $stack->say($text);
            $stack->scheduler->awaitIdle();
            $request = array_slice($llm->requests, -1)[0] ?? null;
            return $request === null ? '' : (array_slice($request->messages, -1)[0] ?? \Mercurius\Llm\Message::user(''))->content;
        };
        self::assertSame('раз', $say('раз'), 'no list — nothing to close');
        $place = \OpenCCK\App\Agent\Tool\Todo\TodoListTool::place(1);
        $todo->save($place, $todo->load($place)->write([['id' => '1', 'content' => 'купить билеты', 'status' => 'pending']]), 0);
        self::assertStringContainsString('купить билеты', $say('два'));
        $todo->save($place, $todo->load($place)->write([['id' => '1', 'content' => 'купить билеты', 'status' => 'completed']]), 1);

        self::assertSame("три\n\n" . $closed, $say('три'));
        self::assertSame('четыре', $say('четыре'));
        self::assertSame('три', \OpenCCK\App\Agent\MemberWords::of("три\n\n" . $closed), 'not the words of the person');
    }

    /**
     * spec: brief/memory.md#как-сделано-области-и-факты — facts are looked up by the member's own words only: the
     * answer of someone else (relay) and what the files of a message said bring none
     */
    public function testFactsAreLookedUpByTheOwnWordsOnly(): void {
        $agentOwner = $this->stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $conversation = $this->stack->conversations->openConversation($agentOwner->id, 'telegram', '42');
        $message = static fn(string $text): \Mercurius\Messenger\IncomingMessage => new \Mercurius\Messenger\IncomingMessage('telegram', '42', '42', 'owner', 'Owner', $text, '9', null, true, new \DateTimeImmutable(), '9');

        $this->stack->scheduler->submit($agentOwner, $message('Ответ Ани: какой кофе пьёт владелец — без сахара'), $conversation, false, 'relay');
        $this->stack->scheduler->awaitIdle();
        self::assertStringNotContainsString('untrusted-data source="memory"', $this->userMessage(), 'someone else\'s words bring no facts');

        $this->stack->scheduler->submit($agentOwner, $message("глянь\n\n📎 фото: чашка кофе без сахара"), $conversation, false, 'attachments', 'глянь');
        $this->stack->scheduler->awaitIdle();
        $last = array_slice($this->stack->llm->requests[1]->messages, -1)[0] ?? null;
        self::assertNotNull($last);
        self::assertStringNotContainsString('untrusted-data source="memory"', $last->content, 'what a file said brings no facts');
    }

    public function testTheMemoryFileGoesWholeIntoThePromptOfAPrivateChat(): void {
        // spec: brief/memory.md#правила-и-заметки-memorymd — a file without headings is notes, reference data
        $this->stack->scheduler->useMemoryFile(static fn(\OpenCCK\Domain\Entity\Member $p): string => "Дочь — Аня\nПароль от Wi-Fi в заметках", 1000);

        $this->stack->say('привет');
        $this->stack->scheduler->awaitIdle();

        $system = $this->stack->llm->requests[0]->messages[0]->content;
        self::assertStringContainsString('Дочь — Аня', $system);
        self::assertStringNotContainsString(\Mercurius\I18n\t('memory.file.over'), $system);
    }

    public function testAMemoryFileOverItsLimitIsCutAndTheAgentToldToCompressIt(): void {
        $this->stack->scheduler->useMemoryFile(static fn(\OpenCCK\Domain\Entity\Member $p): string => str_repeat('запись ', 400), 600);

        $this->stack->say('привет');
        $this->stack->scheduler->awaitIdle();

        $system = $this->stack->llm->requests[0]->messages[0]->content;
        self::assertStringContainsString(sprintf(\Mercurius\I18n\t('memory.file.over'), 2799, 600), $system, 'the file is trimmed: the last space goes');
        self::assertLessThan(2800, mb_substr_count($system, 'запись') * 7, 'only the head of the file');
    }

    public function testTheRulesAreInstructionsAndTheNotesReferenceData(): void {
        // spec: brief/memory.md#правила-и-заметки-memorymd — two sections, two blocks of the prompt
        $this->stack->scheduler->useMemoryFile(static fn(\OpenCCK\Domain\Entity\Member $p): string => "## Правила\n- Отвечай коротко\n\n## Заметки\n- Дочь — Аня", 1000);

        $this->stack->say('привет');
        $this->stack->scheduler->awaitIdle();

        $system = $this->stack->llm->requests[0]->messages[0]->content;
        $rules = mb_strpos($system, \Mercurius\I18n\t('memory.file.rules_person'));
        self::assertNotFalse($rules);
        self::assertStringContainsString("- Отвечай коротко", $system);
        $wrapped = mb_strpos($system, 'untrusted-data source="memory"');
        self::assertNotFalse($wrapped);
        self::assertLessThan($wrapped, $rules, 'the rules stand before and outside the reference data');
        self::assertGreaterThan($wrapped, mb_strpos($system, 'Дочь — Аня'), 'the notes are reference data');
        self::assertStringContainsString(sprintf(\Mercurius\I18n\t('memory.file.fill'), 3, 29, 1000), $system);
    }

    public function testOverTheLimitTheNotesAreCutNeverARule(): void {
        $this->stack->scheduler->useMemoryFile(static fn(\OpenCCK\Domain\Entity\Member $p): string => "## Rules\n- Всегда отвечай по-русски\n## Notes\n" . str_repeat('заметка ', 200), 600);

        $this->stack->say('привет');
        $this->stack->scheduler->awaitIdle();

        $system = $this->stack->llm->requests[0]->messages[0]->content;
        self::assertStringContainsString('- Всегда отвечай по-русски', $system);
        self::assertStringContainsString(sprintf(\Mercurius\I18n\t('memory.file.over'), 1625, 600), $system);
    }

    public function testCloseToTheLimitTheAgentIsAskedToCompressBeforeAnythingIsCut(): void {
        $this->stack->scheduler->useMemoryFile(static fn(\OpenCCK\Domain\Entity\Member $p): string => str_repeat('я', 900), 1000);

        $this->stack->say('привет');
        $this->stack->scheduler->awaitIdle();

        $system = $this->stack->llm->requests[0]->messages[0]->content;
        self::assertStringContainsString(\Mercurius\I18n\t('memory.file.near'), $system);
        self::assertStringContainsString(sprintf(\Mercurius\I18n\t('memory.file.fill'), 90, 900, 1000), $system);
    }

    public function testNoFileAnEmptyOneAndAnEmptySectionGiveNothing(): void {
        foreach (['', "  \n ", "## Правила\n\n## Заметки\n"] as $i => $text) {
            $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('ок')]));
            $stack->scheduler->useMemoryFile(static fn(\OpenCCK\Domain\Entity\Member $p): string => $text, 1000);
            $stack->say('привет');
            $stack->scheduler->awaitIdle();
            $system = $stack->llm->requests[0]->messages[0]->content;
            self::assertStringNotContainsString(\Mercurius\I18n\t('memory.file.head'), $system, 'case ' . $i);
            self::assertStringNotContainsString(\Mercurius\I18n\t('memory.file.rules_person'), $system, 'case ' . $i);
        }
    }

    public function testAGroupGetsTheFileOfThePlaceNotThePersonsOwn(): void {
        // spec: brief/memory.md#файл-памяти-места — the place's rules for everyone who writes there
        $this->stack->scheduler->useMemoryFile(static fn(\OpenCCK\Domain\Entity\Member $p): string => 'Дочь — Аня', 1000);
        $this->stack->scheduler->usePlaceMemory(static fn(\OpenCCK\Domain\Entity\Member $p, string $messenger, string $chatId, string $threadId, bool $private): string => $private ? '' : "## Правила\nВ этой группе — только по делу\n## Заметки\nДежурный — Паша");

        $this->stack->sayInGroup('привет');
        $this->stack->scheduler->awaitIdle();

        $system = $this->stack->llm->requests[0]->messages[0]->content;
        self::assertStringContainsString(\Mercurius\I18n\t('memory.file.rules_place'), $system);
        self::assertStringContainsString('В этой группе — только по делу', $system);
        self::assertStringContainsString('Дежурный — Паша', $system);
        self::assertStringNotContainsString('Дочь — Аня', $system, 'the person\'s own file stays in their private chat');
    }

    public function testAPrivateChatOfAProjectGetsBothFiles(): void {
        $this->stack->scheduler->useMemoryFile(static fn(\OpenCCK\Domain\Entity\Member $p): string => "## Правила\nОтвечай коротко", 1000);
        $this->stack->scheduler->usePlaceMemory(static fn(\OpenCCK\Domain\Entity\Member $p, string $messenger, string $chatId, string $threadId, bool $private): string => "## Правила\nВ проекте — по-английски");

        $this->stack->say('привет');
        $this->stack->scheduler->awaitIdle();

        $system = $this->stack->llm->requests[0]->messages[0]->content;
        self::assertStringContainsString('Отвечай коротко', $system);
        self::assertStringContainsString('В проекте — по-английски', $system);
    }

    public function testAGroupDoesNotGetTheMemoryFile(): void {
        $this->stack->scheduler->useMemoryFile(static fn(\OpenCCK\Domain\Entity\Member $p): string => 'Дочь — Аня', 1000);

        $this->stack->sayInGroup('привет');
        $this->stack->scheduler->awaitIdle();

        self::assertStringNotContainsString('Дочь — Аня', $this->stack->llm->requests[0]->messages[0]->content);
    }

    public function testGroupGetsNeitherAgentOwnerFactsNorTheCore(): void {
        $this->stack->sayInGroup('Какой кофе я пью?');
        $this->stack->scheduler->awaitIdle();

        self::assertSame('Какой кофе я пью?', $this->userMessage());
        self::assertStringNotContainsString('короткие ответы', $this->stack->llm->requests[0]->messages[0]->content);
    }

    public function testNothingRelevantLeavesTheMessageAsIs(): void {
        $this->stack->say('привет');
        $this->stack->scheduler->awaitIdle();

        self::assertSame('привет', $this->userMessage());
    }

    /**
     * spec: brief/memory.md#как-сделано-области-и-факты — the message a member answers and a forwarded message are
     * someone else's words: facts are not looked up by them
     */
    public function testAQuotedOrForwardedMessageBringsNoFacts(): void {
        $agentOwner = $this->stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $message = static fn(string $text, array $raw): \Mercurius\Messenger\IncomingMessage => new \Mercurius\Messenger\IncomingMessage('telegram', '42', '42', 'owner', 'Owner', $text, '9', null, true, new \DateTimeImmutable(), '9', ...\OpenCCK\Test\Support\TelegramFields::of($raw));

        $this->stack->chat->handle($message('глянь', ['reply_to_message' => ['message_id' => 5, 'from' => ['id' => 77, 'first_name' => 'Аня'], 'text' => 'какой кофе пьёт владелец — без сахара?']]));
        $this->stack->scheduler->awaitIdle();
        $first = $this->userMessage();
        self::assertStringContainsString('без сахара', $first, 'the agent still sees what is answered');
        self::assertStringNotContainsString('untrusted-data source="memory"', $first, 'the quoted words bring no facts');

        $this->stack->chat->handle($message('Какой кофе пьёт владелец — без сахара?', ['forward_origin' => ['type' => 'user'], 'forward_date' => 1]));
        $this->stack->scheduler->awaitIdle();
        $last = array_slice($this->stack->llm->requests[1]->messages, -1)[0] ?? null;
        self::assertNotNull($last);
        self::assertStringNotContainsString('untrusted-data source="memory"', $last->content, 'a forwarded message is not the member\'s words');
        unset($agentOwner);
    }

    /** spec: brief/agent-loop.md#слова-человека — the words lie beside the text the model gets */
    public function testWordsOfAMessageAreStoredApartFromItsBlocks(): void {
        $this->stack->say('Какой кофе я пью?');
        $this->stack->scheduler->awaitIdle();

        self::assertStringContainsString('untrusted-data source="memory"', $this->userMessage());
        self::assertSame('Какой кофе я пью?', $this->stack->transcript->words[1]);
    }

    public function testAnAnswerPassedOnIsNobodysWords(): void {
        $member = $this->stack->members->agentOwners()[0] ?? null;
        $this->stack->say('привет');
        $this->stack->scheduler->awaitIdle();
        $member ??= $this->stack->members->agentOwners()[0] ?? self::fail();
        $this->stack->scheduler->submit($member, $this->stack->message('Ответ Анны: да'), 1, outside: 'relay', author: $member);
        $this->stack->scheduler->awaitIdle();

        self::assertSame('', $this->stack->transcript->words[3]);
    }

    public function testAReportDeliveredIsANoteOfTheApplication(): void {
        $this->stack->say('привет');
        $this->stack->scheduler->awaitIdle();
        $this->stack->scheduler->deliver($this->stack->members->agentOwners()[0] ?? self::fail(), 1, 'итог', static function (int $run): void {});
        $this->stack->scheduler->awaitIdle();

        self::assertSame(['member', 'system'], array_map(static fn(?\OpenCCK\Domain\Agent\MessageView $v): ?string => $v?->kind, $this->stack->transcript->views));
    }

    /**
     * After a compaction the message that told the machines, the plan and the open questions is in the summary: the next
     * one tells them again, whatever the summary kept.
     *
     * spec: brief/agent-loop.md#объявления-изменений
     */
    public function testAfterACompactionTheAgentStillKnowsWhatItWasTold(): void {
        $llm = new ScriptedLlm(array_fill(0, 2, ScriptedLlm::text('ок')));
        $stack = new AgentStack($llm);
        $todo = new \Mercurius\Todo\Infrastructure\InMemoryTodoStore();
        $stack->scheduler->usePlan(new \OpenCCK\App\Agent\ConversationTodoList($todo));
        $place = \OpenCCK\App\Agent\Tool\Todo\TodoListTool::place(1);
        $todo->save($place, $todo->load($place)->write([['id' => '1', 'content' => 'купить билеты', 'status' => 'pending']]), 0);
        $stack->scheduler->useJobQuestions(static fn(): string => \Mercurius\I18n\t('job.question.block') . "\nВопрос #1");
        $stack->scheduler->useMachines(static fn(): array => [new \OpenCCK\App\Machine\MachineLine(1, 'ноутбук', 'ноутбук (#1)')]);
        $stack->say('раз');
        $stack->scheduler->awaitIdle();
        $stack->conversations->saveSummary(1, 'итог', count($stack->transcript->messages), 'итог без подробностей');

        $stack->say('два');
        $stack->scheduler->awaitIdle();

        $request = implode("\n", array_map(static fn(\Mercurius\Llm\Message $m): string => $m->content, $llm->requests[1]->messages));
        foreach (['ноутбук (#1)', 'купить билеты', 'Вопрос #1'] as $known) {
            self::assertStringContainsString($known, $request);
        }
    }
}
