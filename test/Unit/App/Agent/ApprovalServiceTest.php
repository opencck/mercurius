<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ToolCall;
use OpenCCK\Domain\Agent\ApprovalStatus;
use OpenCCK\Domain\Agent\RunStatus;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\FakeKeyedTool;
use OpenCCK\Test\Support\FakeTool;
use OpenCCK\Test\Support\RecordingEvents;
use OpenCCK\Test\Support\ScriptedLlm;

use function Amp\delay;

/**
 * The approval card in the chat: who may press, what a press does, silence, text and /stop while waiting.
 */
final class ApprovalServiceTest extends AsyncTestCase {
    private AgentStack $stack;
    private FakeKeyedTool $push;

    protected function setUp(): void {
        parent::setUp();
        $this->stack = new AgentStack(new ScriptedLlm([
            ScriptedLlm::calls(new ToolCall('c1', 'push', '{"remote":"origin"}')),
            ScriptedLlm::text('Готово.'),
            ScriptedLlm::calls(new ToolCall('c2', 'push', '{"remote":"origin"}')),
            ScriptedLlm::text('Снова готово.'),
        ]));
        $this->push = new FakeKeyedTool('push', 'git-push:origin');
        $this->stack->registry->register($this->push);
    }

    private function waitingRun(): void {
        $this->stack->say('отправь изменения');
        $this->stack->scheduler->awaitIdle();
        self::assertSame(RunStatus::WaitingApproval, $this->stack->runs->find(1)?->status);
    }

    private function card(): string {
        foreach ($this->stack->messenger->log as $entry) {
            if ($entry[0] === 'send' && str_starts_with($entry[2], 'Подтвердите действие')) {
                return $entry[2];
            }
        }
        self::fail('No approval card');
    }

    public function testCardGoesToAgentOwnerWithThreeButtons(): void {
        $this->waitingRun();

        $card = $this->card();
        self::assertStringContainsString('push действие', $card);
        self::assertStringContainsString('"remote": "origin"', $card);
        self::assertTrue($this->stack->messenger->previewOff('push действие'), 'an address in the arguments is not opened by Telegram');
        $buttons = array_values(array_filter($this->stack->messenger->buttons, static fn(array $rows) => $rows !== []));
        // spec: brief/agent-loop.md#разрешения-навсегда — three terms and a refusal
        self::assertSame(['ap:1:a', 'ap:1:s', 'ap:1:g', 'ap:1:d', 'ap:1:n'], array_map(static fn($b) => $b->data, array_merge(...$buttons[0])));
        self::assertSame(['Только в этот раз', 'На эту беседу', 'Навсегда: только это действие', 'Отказать', '⛔ Никогда'], array_map(static fn($b) => $b->text, array_merge(...$buttons[0])));
        self::assertStringContainsString('Разрешение: git-push:origin', $card, 'the card names what "for good" allows');
        self::assertContains('Жду подтверждения владельца агента…', $this->stack->messenger->texts('edit'));
    }

    public function testAGrantForTheConversationEndsWithIt(): void {
        $this->waitingRun();
        $this->stack->press('ap:1:s');
        $this->stack->scheduler->awaitIdle();

        $this->stack->say('и ещё раз');
        $this->stack->scheduler->awaitIdle();
        self::assertSame(2, $this->push->runs, 'the same conversation: no second card');
        self::assertFalse($this->stack->approvals->hasGrant(1, 'git-push:origin'), 'it is not a grant for good');

        $first = $this->stack->runs->find(1);
        self::assertNotNull($first);
        $conversation = $first->conversationId;
        self::assertNotNull($this->stack->approvals->grantFor(1, ['git-push:origin'], $conversation, false));
        self::assertNull($this->stack->approvals->grantFor(1, ['git-push:origin'], $conversation + 1, false), 'another conversation asks again');
    }

    public function testAToolWithoutAKeyOfItsOwnIsAllowedForGoodAsAWhole(): void {
        // spec: brief/agent-loop.md#разрешения-навсегда — there is no card without "for good"
        $stack = new AgentStack(new ScriptedLlm([
            ScriptedLlm::calls(new ToolCall('c1', 'wipe', '{}')),
            ScriptedLlm::text('Готово.'),
            ScriptedLlm::calls(new ToolCall('c2', 'wipe', '{"x":1}')),
            ScriptedLlm::text('И ещё раз.'),
        ]));
        $wipe = new \OpenCCK\Test\Support\FakeTool('wipe', \OpenCCK\Domain\Agent\DangerClass::Irreversible);
        $stack->registry->register($wipe);
        $stack->say('сотри');
        $stack->scheduler->awaitIdle();
        self::assertStringContainsString('любой вызов wipe', implode("\n", $stack->messenger->texts('send')));

        $stack->press('ap:1:g');
        $stack->scheduler->awaitIdle();
        $stack->say('ещё');
        $stack->scheduler->awaitIdle();

        self::assertTrue($stack->approvals->hasGrant(1, 'tool:wipe'));
        self::assertCount(2, $wipe->calls, 'the second call did not ask');
    }

    public function testAGrantGivenOnACardAfterOutsideDataAppliesAfterOutsideDataToo(): void {
        // spec: brief/agent-loop.md#запуск-начатый-внешними-данными — the owner saw the warning on that card
        $stack = new AgentStack(new ScriptedLlm([
            ScriptedLlm::calls(new ToolCall('c1', 'web', '{}')),
            ScriptedLlm::calls(new ToolCall('c2', 'push', '{"remote":"origin"}')),
            ScriptedLlm::text('Отправил.'),
            ScriptedLlm::calls(new ToolCall('c3', 'web', '{}')),
            ScriptedLlm::calls(new ToolCall('c4', 'push', '{"remote":"origin"}')),
            ScriptedLlm::text('И ещё раз.'),
        ]));
        $stack->registry->register($this->push);
        $stack->registry->register(new \OpenCCK\Test\Support\FakeOutsideTool('web'));
        $stack->approvals->addGrant(1, 'git-push:origin');
        $this->stack = $stack;
        $this->waitingRun();
        self::assertStringContainsString('⚠️', $this->card(), 'the card warns what "for good" means here');

        $stack->press('ap:1:g');
        $stack->scheduler->awaitIdle();
        $stack->say('ещё раз');
        $stack->scheduler->awaitIdle();

        self::assertSame(2, $this->push->runs, 'the second run read outside data and did not ask');
        self::assertTrue($stack->approvals->grants(1)[0]->outside);
        self::assertSame(1, $stack->approvals->grants(1)[0]->uses);
    }

    public function testTheAgentOwnerAllowsAScopeByCommand(): void {
        $this->stack->say('/grants allow job 5 outside');
        $this->stack->say('/grants allow server Base');
        $this->stack->say('/grants allow nonsense');

        $keys = array_map(static fn($g): string => $g->key . ($g->outside ? '!' : ''), $this->stack->approvals->grants(1));
        self::assertSame(['scope:job:5!', 'ssh-any:base'], $keys);
        self::assertStringContainsString('Формат: /grants allow', implode("\n", $this->stack->messenger->texts('send')));
    }

    public function testAfterOutsideDataTheCardSaysWhyAGrantWasNotUsed(): void {
        $stack = new AgentStack(new ScriptedLlm([
            ScriptedLlm::calls(new ToolCall('c1', 'web', '{}')),
            ScriptedLlm::calls(new ToolCall('c2', 'push', '{"remote":"origin"}')),
        ]));
        $stack->registry->register($this->push);
        $stack->registry->register(new \OpenCCK\Test\Support\FakeOutsideTool('web'));
        $stack->approvals->addGrant(1, 'git-push:origin');
        $this->stack = $stack;

        $this->waitingRun();

        $card = $this->card();
        self::assertStringContainsString('внешние данные', $card);
        self::assertStringContainsString('web', $card);
        self::assertSame(0, $this->push->runs);
    }

    public function testCardThatDidNotArriveIsARefusalAtOnce(): void {
        // The placeholder goes, the card does not.
        $this->stack->messenger->sendResults = [\Mercurius\Messenger\SendResult::ok('1'), \Mercurius\Messenger\SendResult::failed(\Mercurius\Messenger\SendErrorKind::Transient, 'down')];

        $this->stack->say('отправь изменения');
        $this->stack->scheduler->awaitIdle();
        // The refusal resumes the run once its pause is saved.
        \Amp\delay(0.01);
        $this->stack->scheduler->awaitIdle();

        self::assertSame(RunStatus::Done, $this->stack->runs->find(1)?->status, 'no 30-minute wait for a card nobody sees');
        self::assertSame(0, $this->push->runs);
        // spec: brief/agent-loop.md#три-отказа-подряд — the model hears not to try again: a new card would not arrive either
        $said = implode("
", array_map(static fn($m): string => $m->content, array_filter($this->stack->llm->requests[1]->messages ?? [], static fn($m): bool => $m->role === \Mercurius\Llm\MessageRole::Tool)));
        self::assertStringContainsString('Не повторяй', $said);
    }

    public function testActionThatCouldNotBeShownCanOnlyBeRefused(): void {
        $this->stack = new AgentStack(new ScriptedLlm([
            ScriptedLlm::calls(new ToolCall('c1', 'push', json_encode(['remote' => implode(' ', array_fill(0, 800, 'слово'))], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))),
            ScriptedLlm::text('Готово.'),
        ]));
        $this->stack->registry->register($this->push);
        $this->stack->messenger->sendFileFails = true;

        $this->stack->say('отправь изменения');
        $this->stack->scheduler->awaitIdle();

        self::assertStringContainsString('показать целиком не удалось', $this->card());
        $labels = [];
        foreach ($this->stack->messenger->buttons as $rows) {
            foreach ($rows as $row) {
                foreach ($row as $button) {
                    $labels[] = $button->text;
                }
            }
        }
        self::assertContains('Отказать', $labels);
        self::assertNotContains('Разрешить', $labels, 'nobody approves what they could not read');
    }

    public function testAfterThreeRefusalsInARowTheSameActionIsRefusedWithoutACard(): void {
        $script = [];
        for ($i = 1; $i <= 4; $i++) {
            $script[] = ScriptedLlm::calls(new ToolCall('c' . $i, 'push', '{"remote":"origin"}'));
            $script[] = ScriptedLlm::text('Понял.');
        }
        $stack = new AgentStack(new ScriptedLlm($script));
        $push = new FakeKeyedTool('push', 'git-push:origin');
        $stack->registry->register($push);
        $cards = static fn(): int => count(array_filter($stack->messenger->log, static fn(array $e): bool => $e[0] === 'send' && str_starts_with($e[2], 'Подтвердите действие')));

        for ($i = 1; $i <= 3; $i++) {
            $stack->say('отправь изменения');
            $stack->scheduler->awaitIdle();
            $stack->press(sprintf('ap:%d:d', $i));
            \Amp\delay(0.01);
            $stack->scheduler->awaitIdle();
        }
        self::assertSame(3, $cards());

        $stack->say('отправь изменения');
        $stack->scheduler->awaitIdle();
        \Amp\delay(0.01);
        $stack->scheduler->awaitIdle();

        self::assertSame(3, $cards(), 'the owner is not asked a fourth time');
        self::assertSame(0, $push->runs);
        $result = implode("\n", array_map(static fn(\Mercurius\Llm\Message $m): string => $m->content, $stack->llm->requests[7]->messages ?? []));
        self::assertStringContainsString('трижды', $result, 'the model is told why');
    }

    public function testApprovePressResumesTheRun(): void {
        $this->waitingRun();

        $this->stack->press('ap:1:a');
        $this->stack->scheduler->awaitIdle();

        self::assertSame(RunStatus::Done, $this->stack->runs->find(1)?->status);
        self::assertSame(1, $this->push->runs);
        self::assertSame('Разрешено.', $this->stack->messenger->answers[0][1]);
        self::assertStringContainsString('Разрешено владельцем агента', implode("\n", $this->stack->messenger->texts('edit')));
    }

    public function testSecondPressSaysDecided(): void {
        // spec: brief/members.md#свои-роли — the card reaches every owner; the second owner's press comes too late
        $this->waitingRun();

        $this->stack->press('ap:1:a');
        $this->stack->press('ap:1:d');
        $this->stack->scheduler->awaitIdle();

        self::assertSame(RunStatus::Done, $this->stack->runs->find(1)?->status);
        self::assertSame(\Mercurius\I18n\t('agent.approval_service.uzhe_resheno'), $this->stack->messenger->answers[1][1] ?? null);
        self::assertCount(1, array_filter($this->stack->messenger->texts('edit'), static fn(string $t): bool => str_contains($t, 'Разрешено владельцем агента')));
    }

    /** spec: brief/agent-loop.md#приостановленный-вызов-и-исход — the card is in this chat: the run goes on below it */
    public function testTheStatusIsRemovedWhenTheCardIsInTheSameChat(): void {
        $this->waitingRun();
        $status = $this->stack->approvals->lastOfRun(1)?->statusMessageId;
        self::assertNotNull($status);

        $this->stack->press('ap:1:a');
        $this->stack->scheduler->awaitIdle();

        self::assertContains(['42', $status], $this->stack->messenger->deleted);
        self::assertNotContains('Решение владельца агента получено — продолжаю.', [...$this->stack->messenger->texts('send'), ...$this->stack->messenger->texts('edit')]);
    }

    /** spec: brief/agent-loop.md#приостановленный-вызов-и-исход — the card is elsewhere: the same message goes on, after a restart too */
    public function testTheStatusOfARunGoesOnInTheSameMessageAfterAPressElsewhere(): void {
        $this->waitingRun();
        $status = $this->stack->approvals->lastOfRun(1)->statusMessageId ?? '';
        $this->stack->approvals->setCard(1, '777', '9');
        $sends = count($this->stack->messenger->texts('send'));

        $this->stack->press('ap:1:a');
        $this->stack->scheduler->awaitIdle();

        $edits = array_column(array_filter($this->stack->messenger->log, static fn(array $e): bool => $e[0] === 'edit' && $e[1] === $status), 2);
        self::assertContains('Решение владельца агента получено — продолжаю.', $edits);
        self::assertNotContains(['42', $status], $this->stack->messenger->deleted);
        self::assertCount($sends, $this->stack->messenger->texts('send'), 'no second status message, the answer is in the first');
    }

    public function testTheOutcomeReachesTheCardAfterAShortFlood(): void {
        $this->waitingRun();
        $this->stack->messenger->editResults[] = \Mercurius\Messenger\SendResult::failed(\Mercurius\Messenger\SendErrorKind::RateLimited, 'flood', 1);
        $this->stack->press('ap:1:a');
        $outcome = static fn(AgentStack $s): array => array_filter($s->messenger->texts('edit'), static fn(string $t): bool => str_contains($t, 'Разрешено владельцем агента'));
        self::assertSame([], $outcome($this->stack));
        \Amp\delay(1.1);
        self::assertCount(1, $outcome($this->stack));
    }

    /** spec: brief/internet.md#известные-голоса — a call granted only exactly: once, for good, or refuse */
    public function testACallGrantedOnlyExactlyHasOnceForGoodAndRefuse(): void {
        $stack = new AgentStack(new ScriptedLlm([
            ScriptedLlm::calls(new ToolCall('c1', 'remember', '{}')),
            ScriptedLlm::text('Готово.'),
            ScriptedLlm::calls(new ToolCall('c2', 'remember', '{}')),
            ScriptedLlm::text('И ещё раз.'),
        ]));
        $tool = new class ('remember', 'voice-remember') implements \OpenCCK\App\Agent\Tool\Tool, \OpenCCK\App\Agent\Tool\GrantKeyed, \OpenCCK\App\Agent\Tool\ExactGrantOnly {
            public int $runs = 0;
            public function __construct(private readonly string $name, private readonly string $key) {}
            public function definition(): \Mercurius\Llm\ToolDefinition {
                return new \Mercurius\Llm\ToolDefinition($this->name, 'Remember', ['type' => 'object']);
            }
            public function danger(array $args): \OpenCCK\Domain\Agent\DangerClass {
                return \OpenCCK\Domain\Agent\DangerClass::Irreversible;
            }
            public function untrusted(): bool {
                return false;
            }
            public function timeout(): int {
                return 30;
            }
            public function execute(array $args, \OpenCCK\App\Agent\Tool\ToolContext $context): \OpenCCK\App\Agent\Tool\ToolResult {
                $this->runs++;
                return \OpenCCK\App\Agent\Tool\ToolResult::ok('done');
            }
            public function grantKey(array $args): string {
                return $this->key;
            }
            public function describe(array $args): string {
                return 'запомнить голос';
            }
        };
        $stack->registry->register($tool);
        $stack->say('запомни голос');
        $stack->scheduler->awaitIdle();
        $buttons = array_values(array_filter($stack->messenger->buttons, static fn(array $rows) => $rows !== []));
        self::assertSame(['ap:1:a', 'ap:1:g', 'ap:1:d', 'ap:1:n'], array_map(static fn($b) => $b->data, array_merge(...$buttons[0])), 'no grant of the conversation, no wider one');

        $stack->press('ap:1:g');
        $stack->scheduler->awaitIdle();
        $stack->say('ещё');
        $stack->scheduler->awaitIdle();
        self::assertTrue($stack->approvals->hasGrant(1, 'voice-remember'));
        self::assertSame(2, $tool->runs, 'the member\'s grant for good: no second card');
        self::assertSame([], $stack->approvals->grantFor(1, ['tool:remember'], null, false) === null ? [] : ['wide'], 'nothing wider was saved');
    }

    public function testAlwaysSavesTheGrantSoTheNextPushDoesNotAsk(): void {
        $this->waitingRun();
        $this->stack->press('ap:1:g');
        $this->stack->scheduler->awaitIdle();

        $this->stack->say('и ещё раз');
        $this->stack->scheduler->awaitIdle();

        self::assertTrue($this->stack->approvals->hasGrant(1, 'git-push:origin'));
        self::assertSame(2, $this->push->runs);
        self::assertSame(RunStatus::Done, $this->stack->runs->find(2)?->status);
    }

    public function testNeverRefusesAndBansTheActionSoItIsRefusedWithoutACardEvenWithAGrant(): void {
        // spec: brief/agent-loop.md#запреты
        $this->waitingRun();
        $this->stack->press('ap:1:n');
        $this->stack->scheduler->awaitIdle();
        self::assertSame(['git-push:origin'], array_map(static fn(\OpenCCK\Domain\Agent\Ban $b): string => $b->key, $this->stack->approvals->bans()));
        self::assertStringContainsString('Запрещено владельцем агента навсегда', implode("\n", $this->stack->messenger->texts('edit')));

        // a grant of any call of the tool does not beat the ban
        $this->stack->approvals->addGrant(1, 'tool:push');
        $this->stack->say('и ещё раз');
        $this->stack->scheduler->awaitIdle();

        self::assertSame(0, $this->push->runs, 'banned: not run');
        self::assertCount(1, $this->stack->approvals->approvals, 'no second card');
        $tool = '';
        $requests = $this->stack->llm->requests;
        $last = end($requests);
        self::assertNotFalse($last);
        foreach ($last->messages as $message) {
            $tool = $message->role === \Mercurius\Llm\MessageRole::Tool ? $message->content : $tool;
        }
        self::assertStringContainsString('Запрещено владельцем агента', $tool);
        self::assertStringContainsString('не проси его снова', $tool);
    }

    /** spec: brief/connections.md#запись-содержимого-и-точечная-правка */
    public function testABanOfTheFilesOfAMachineStopsTheWritesToo(): void {
        $stack = new AgentStack(new ScriptedLlm([
            ScriptedLlm::calls(new ToolCall('c1', 'machine_edit', '{}'), new ToolCall('c2', 'machine_write', '{}')),
            ScriptedLlm::text('Готово.'),
        ]));
        $edit = new \OpenCCK\Test\Support\FakeTool('machine_edit');
        $write = new \OpenCCK\Test\Support\FakeTool('machine_write');
        $stack->registry->register($edit);
        $stack->registry->register($write);
        $stack->approvals->addBan(null, '', 'tool:machine_file', null, 1);

        $stack->say('поправь файл');
        $stack->scheduler->awaitIdle();

        self::assertSame([[], []], [$edit->calls, $write->calls]);
    }

    public function testABanOfARenamedToolStopsACallByItsOldName(): void {
        // spec: brief/agent-loop.md#запреты — the old name of a tool is the same tool: its ban is not passed by
        $stack = new AgentStack(new ScriptedLlm([
            ScriptedLlm::calls(new ToolCall('c1', 'participants', '{}')), // glossary: old name
            ScriptedLlm::text('Готово.'),
        ]));
        $members = new \OpenCCK\Test\Support\FakeTool('members');
        $stack->registry->register($members);
        $stack->approvals->addBan(null, '', 'tool:members', null, 1);

        $stack->say('покажи участников');
        $stack->scheduler->awaitIdle();

        self::assertSame([], $members->calls, 'banned under the new name, called by the old one');
    }

    public function testABanInTheOldFormOfAHardlineKeyStillStopsTheCall(): void {
        // spec: brief/agent-loop.md#запреты — a ban saved as "ssh-n*" before the prefix became ssh-hardline: is not
        //       passed by the call that has the new key
        $stack = new AgentStack(new ScriptedLlm([
            ScriptedLlm::calls(new ToolCall('c1', 'ssh_run', '{"server":"base","command":"x"}')),
            ScriptedLlm::text('Готово.'),
        ]));
        $tool = new \OpenCCK\Test\Support\FakeKeyedTool('ssh_run', 'ssh-hardline:v2:base:abc');
        $stack->registry->register($tool);
        $stack->approvals->addGrant(1, 'ssh-hardline:v2:base:abc');
        $stack->approvals->addBan(null, '', 'ssh-n*', null, 1);

        $stack->say('выполни на base');
        $stack->scheduler->awaitIdle();

        self::assertSame(0, $tool->runs, 'banned in the old form, called with the new key');

        // without the ban the same grant lets the same call run: the ban is what stopped it
        $free = new AgentStack(new ScriptedLlm([
            ScriptedLlm::calls(new ToolCall('c1', 'ssh_run', '{"server":"base","command":"x"}')),
            ScriptedLlm::text('Готово.'),
        ]));
        $other = new \OpenCCK\Test\Support\FakeKeyedTool('ssh_run', 'ssh-hardline:v2:base:abc');
        $free->registry->register($other);
        $free->approvals->addGrant(1, 'ssh-hardline:v2:base:abc');
        $free->say('выполни на base');
        $free->scheduler->awaitIdle();
        self::assertSame(1, $other->runs);
    }

    public function testABanOfAnotherMemberOrAreaDoesNotReachThisRunButAPatternDoes(): void {
        $ban = new \OpenCCK\Domain\Agent\Ban(1, 7, '', 'ssh:v1:prod:*');

        self::assertFalse($ban->reaches(1, []), 'a ban of member 7');
        self::assertTrue($ban->reaches(7, ['job:3']));
        self::assertTrue($ban->covers(['ssh:v1:prod:rm -rf /tmp']));
        self::assertFalse($ban->covers(['ssh:v1:stage:rm -rf /tmp']));
        self::assertFalse((new \OpenCCK\Domain\Agent\Ban(2, null, 'project:4', 'tool:push'))->reaches(1, ['project:5']));
        self::assertTrue((new \OpenCCK\Domain\Agent\Ban(2, null, 'project:4', 'tool:push'))->reaches(1, ['project:4']));
    }

    /** @param list<int> $online */
    private function inTheApp(array $online = [1]): void {
        $place = new \OpenCCK\App\Agent\CardPlace(
            static fn(string $messenger, string $chat, int $member): bool => $chat === 'ws:c5' && $member === 1,
            static fn(int $member): bool => in_array($member, $online, true),
            static fn(string $chat): string => str_starts_with($chat, 'ws:') ? 'ws' : 'telegram',
        );
        $this->stack->approvalService->usePlace($place, static fn(): array => ['ws', 'ws:c5', '']);
        $this->stack->loop->useCardPlace($this->stack->approvalService->where(...));
    }

    public function testTheCardOfAnOwnersRunGoesIntoTheChatOfTheAppWhereTheRunGoes(): void {
        $this->inTheApp();
        $this->waitingRun();

        self::assertSame('ws:c5', $this->stack->approvals->find(1)?->cardChatId);
        self::assertContains('Жду подтверждения: карточка в этом чате…', $this->stack->messenger->texts('edit'), 'the person is told where to look');
    }

    public function testWithTheClientClosedTheCardGoesWhereCardsWent(): void {
        $this->inTheApp(online: []);
        $this->waitingRun();

        self::assertSame('42', $this->stack->approvals->find(1)?->cardChatId);
        self::assertContains('Жду подтверждения: карточка в личном чате Telegram…', $this->stack->messenger->texts('edit'));
    }

    public function testTheModelIsToldWhereTheCardNobodyAnsweredWas(): void {
        $this->inTheApp(online: []);
        $this->waitingRun();

        $this->stack->approvals->expireNow(1);
        $this->stack->approvalService->expireDue();
        $this->stack->scheduler->awaitIdle();

        self::assertStringContainsString('Карточка была в личном чате Telegram.', (string) json_encode($this->stack->transcript->runMessages(1), JSON_UNESCAPED_UNICODE));
    }

    public function testAChatWhoseTurnWaitsForACardSaysSo(): void {
        // spec: brief/client-app.md#ход-ждёт-решения
        $this->waitingRun();

        self::assertSame(['telegram:42'], $this->stack->scheduler->waitingChats());
        self::assertSame('working waiting', implode(' ', $this->stack->messenger->statuses));

        $this->stack->press('ap:1:a');
        $this->stack->scheduler->awaitIdle();

        self::assertSame([], $this->stack->scheduler->waitingChats());
        self::assertSame('working waiting idle working idle', implode(' ', $this->stack->messenger->statuses));
    }

    /** @param list<string> $chats */
    private function reminded(array $chats = ['42']): void {
        $this->inTheApp();
        $this->stack->approvalService->useReminders(static fn(\OpenCCK\Domain\Agent\Approval $a): array => $chats, static fn(string $chat): string => 'Чат «' . $chat . '»');
        $this->waitingRun();
    }

    /** @return list<string> */
    private function reminders(): array {
        return array_values(array_filter($this->stack->messenger->texts('send'), static fn(string $t): bool => str_contains($t, 'Напоминание')));
    }

    public function testACardNobodyAnsweredInTheAppIsRepeatedOnceInTheMessenger(): void {
        // spec: brief/agent-loop.md#напоминание-о-карточке
        $this->reminded();

        $this->stack->approvalService->remindDue(new \DateTimeImmutable('+1 minute'));
        self::assertSame([], $this->reminders(), 'a minute is no reason yet');

        $this->stack->approvalService->remindDue(new \DateTimeImmutable('+4 minutes'));
        $this->stack->approvalService->remindDue(new \DateTimeImmutable('+9 minutes'));

        $sent = $this->reminders();
        self::assertCount(1, $sent);
        $text = implode('', $sent);
        self::assertStringContainsString('Чат «ws:c5»', $text, 'the person is told which chat waits');
        self::assertStringContainsString('push действие', $text);
        self::assertStringContainsString('ap:1:a', (string) json_encode(array_map(static fn(array $rows): array => array_map(static fn(array $row): array => array_map(static fn(\Mercurius\Messenger\Button $b): string => $b->data, $row), $rows), $this->stack->messenger->buttons)));
    }

    public function testADecisionFromTheReminderClosesBothCards(): void {
        $this->reminded();
        $this->stack->approvalService->remindDue(new \DateTimeImmutable('+4 minutes'));
        $edits = count($this->stack->messenger->texts('edit'));

        $this->stack->press('ap:1:a');
        $this->stack->scheduler->awaitIdle();

        $closed = array_filter(array_slice($this->stack->messenger->log, 0), static fn(array $e): bool => $e[0] === 'edit' && str_contains($e[2], 'Разрешено'));
        self::assertGreaterThan($edits, count($this->stack->messenger->texts('edit')));
        self::assertGreaterThanOrEqual(2, count($closed), 'the card and its reminder');
        self::assertSame(ApprovalStatus::Approved, $this->stack->approvals->find(1)?->status);
    }

    public function testACardDecidedInTimeIsNotReminded(): void {
        $this->reminded();
        $this->stack->press('ap:1:a');
        $this->stack->scheduler->awaitIdle();

        $this->stack->approvalService->remindDue(new \DateTimeImmutable('+4 minutes'));

        self::assertSame([], $this->reminders());
    }

    public function testNobodyToRemindOutsideTheAppMeansNoReminder(): void {
        $this->reminded([]);

        $this->stack->approvalService->remindDue(new \DateTimeImmutable('+4 minutes'));

        self::assertSame([], $this->reminders());
    }

    public function testAMemberPressesTheReminderInThePrivateChatItCameTo(): void {
        $this->reminded();
        $press = new \Mercurius\Messenger\IncomingCallback('telegram', 'cb', '42', '42', null, '1', 'ap:1:a', 'u1');
        self::assertFalse($this->stack->approvalService->ownPress($press), 'no reminder there yet');

        $this->stack->approvalService->remindDue(new \DateTimeImmutable('+4 minutes'));

        self::assertTrue($this->stack->approvalService->ownPress($press));
    }

    public function testAPressInAChatTheCardWasNotSentToIsNotTheMembersOwn(): void {
        $this->inTheApp();
        $this->waitingRun();
        $press = static fn(string $chat): \Mercurius\Messenger\IncomingCallback => new \Mercurius\Messenger\IncomingCallback('telegram', 'cb', $chat, '42', null, '1', 'ap:1:a', 'u1');

        self::assertFalse($this->stack->approvalService->ownPress($press('ws:c6')));
        self::assertTrue($this->stack->approvalService->ownPress($press('ws:c5')), 'the chat the member reads alone, and the card is there');
    }

    /** spec: brief/network.md#управление-по-a2a — a card of a peer's own thing comes to the peer, and only it decides */
    public function testAPeerDecidesItsCardAndAnotherPeerDoesNot(): void {
        $this->waitingRun();
        $run = $this->stack->runs->find(1);
        self::assertNotNull($run);
        \OpenCCK\App\Service\HomeMessenger::usePrefixes(['ws' => 'ws:']);
        $peer = $this->stack->members->createAgent('beta', \OpenCCK\Domain\Entity\Role::user());
        $other = $this->stack->members->createAgent('gamma', \OpenCCK\Domain\Entity\Role::user());
        foreach ([$peer, $other] as $agent) {
            $this->stack->members->bindMessengerAccount($agent->id, 'ws', 'p' . $agent->id);
        }
        $call = new \OpenCCK\App\Agent\Tool\ValidatedCall(new ToolCall('c9', 'push', '{"remote":"origin"}'), $this->push, ['remote' => 'origin'], null, \OpenCCK\Domain\Agent\DangerClass::Irreversible);
        $this->stack->approvalService->request($run, $call, $peer, $peer);

        $card = $this->stack->approvals->find(2);
        self::assertSame('ws:p' . $peer->id, $card?->cardChatId);
        $press = function (int $by): void {
            $this->stack->callbacks->handleCallback(new \Mercurius\Messenger\IncomingCallback('ws', 'cb' . $by, 'ws:p' . $by, 'p' . $by, null, '1', 'ap:2:a', 'u' . $by));
        };
        $press($other->id);
        self::assertSame(ApprovalStatus::Pending, $this->stack->approvals->find(2)?->status, 'the card of another peer');
        $press($peer->id);
        self::assertSame(ApprovalStatus::Approved, $this->stack->approvals->find(2)?->status);
    }

    public function testVisitorPressIsRefused(): void {
        $this->waitingRun();

        $this->stack->press('ap:1:a', '99');

        self::assertSame(['Это может только владелец агента.', true], array_slice($this->stack->messenger->answers[0], 1));
        self::assertSame(ApprovalStatus::Pending, $this->stack->approvals->find(1)?->status);
    }

    public function testSecondPressIsAlreadyDecided(): void {
        $this->waitingRun();
        $this->stack->press('ap:1:d');
        $this->stack->press('ap:1:a');
        $this->stack->scheduler->awaitIdle();

        self::assertSame('Уже решено.', $this->stack->messenger->answers[1][1]);
        self::assertSame(ApprovalStatus::Denied, $this->stack->approvals->find(1)?->status);
        self::assertSame(0, $this->push->runs);
    }

    public function testTextWhileWaitingDeniesWithThatReason(): void {
        $this->waitingRun();

        $this->stack->say('не надо, сначала тесты');
        $this->stack->scheduler->awaitIdle();

        $approval = $this->stack->approvals->find(1);
        self::assertNotNull($approval);
        self::assertSame(ApprovalStatus::Denied, $approval->status);
        self::assertSame('не надо, сначала тесты', $approval->reason);
        self::assertSame(0, $this->push->runs);
        self::assertSame(RunStatus::Done, $this->stack->runs->find(1)?->status);
    }

    public function testSilenceExpiresAsDenial(): void {
        $this->waitingRun();

        $this->stack->approvals->expireNow(1);
        $this->stack->approvalService->expireDue();
        $this->stack->scheduler->awaitIdle();

        self::assertSame(ApprovalStatus::Expired, $this->stack->approvals->find(1)?->status);
        self::assertSame(0, $this->push->runs);
        self::assertStringContainsString('Время вышло', implode("\n", $this->stack->messenger->texts('edit')));
    }

    public function testStopWhileWaitingStopsTheRun(): void {
        $this->waitingRun();

        $this->stack->say('/stop');
        delay(0.05);

        self::assertSame(RunStatus::Stopped, $this->stack->runs->find(1)?->status);
        self::assertSame(ApprovalStatus::Denied, $this->stack->approvals->find(1)?->status);
        self::assertSame(['working', 'waiting', 'idle'], $this->stack->messenger->statuses, 'the chat does not work for ever');
    }

    public function testADecisionEndsTheWorkOfThePausedRunBeforeItGoesOn(): void {
        $this->waitingRun();
        $this->stack->press('ap:1:a');
        $this->stack->scheduler->awaitIdle();

        self::assertSame(['working', 'waiting', 'idle', 'working', 'idle'], $this->stack->messenger->statuses, 'every beginning has its end');
    }

    public function testRunDecidedJustBeforeARestartContinuesAtStart(): void {
        $this->waitingRun();
        // The decision was saved, then the server stopped before the run went on.
        $this->stack->approvals->decide(1, ApprovalStatus::Approved, null, 1);

        $this->stack->scheduler->resumeAll();
        $this->stack->scheduler->awaitIdle();

        self::assertSame(RunStatus::Done, $this->stack->runs->find(1)?->status);
        self::assertSame(1, $this->push->runs);
    }

    public function testStoppedRunIsNotRevivedByALatePress(): void {
        $this->waitingRun();
        $this->stack->say('/stop');
        delay(0.05);

        $this->stack->scheduler->resumeRun(1);
        $this->stack->scheduler->awaitIdle();

        self::assertSame(RunStatus::Stopped, $this->stack->runs->find(1)?->status);
        self::assertSame(1, count($this->stack->llm->requests));
    }

    public function testTheApprovalStepLastsFromTheCardToTheDecision(): void {
        // spec: brief/operations.md#шаги-и-хранение — the approval step of a trace is the owner's wait
        $events = new RecordingEvents();
        $this->stack = new AgentStack(new ScriptedLlm([ScriptedLlm::calls(new ToolCall('c1', 'push', '{"remote":"origin"}')), ScriptedLlm::text('готово')]), events: $events);
        $this->stack->registry->register(new FakeKeyedTool('push', 'git-push:origin'));
        $this->waitingRun();
        delay(0.3);

        $this->stack->press('ap:1:a');
        $this->stack->scheduler->awaitIdle();

        self::assertContains('approval:1:approved', $events->events);
        self::assertGreaterThanOrEqual(0.25, $events->approvalSeconds[0] ?? 0.0, 'not 0: the wait is measured from the card');
    }

    public function testStopWhileWaitingClosesTheRunTrace(): void {
        $events = new RecordingEvents();
        $this->stack = new AgentStack(new ScriptedLlm([ScriptedLlm::calls(new ToolCall('c1', 'push', '{"remote":"origin"}'))]), events: $events);
        $this->stack->registry->register(new FakeKeyedTool('push', 'git-push:origin'));
        $this->waitingRun();

        $this->stack->say('/stop');
        delay(0.05);

        self::assertContains('finished:1:stopped', $events->events);
    }

    public function testStopClosesTheCardAsStopped(): void {
        $this->waitingRun();
        $this->stack->say('/stop');
        delay(0.05);

        self::assertStringContainsString('Остановлено владельцем агента', implode("\n", $this->stack->messenger->texts('edit')));
    }

    public function testWaitingRunIsLeftAloneOnRestartAndAPressContinuesIt(): void {
        $this->waitingRun();

        $this->stack->scheduler->resumeAll();
        $this->stack->scheduler->awaitIdle();
        self::assertSame(RunStatus::WaitingApproval, $this->stack->runs->find(1)?->status);
        self::assertSame([], $this->stack->runs->unfinished());

        $this->stack->press('ap:1:a');
        $this->stack->scheduler->awaitIdle();
        self::assertSame(RunStatus::Done, $this->stack->runs->find(1)?->status);
        self::assertSame(1, $this->push->runs);
    }

    public function testSecretsDoNotReachTheCardTheStoreOrTheStatus(): void {
        $stack = new AgentStack(new ScriptedLlm([
            ScriptedLlm::calls(new ToolCall('c0', 'read', '{"token":"tok-zzzz-9999"}')),
            ScriptedLlm::calls(new ToolCall('c1', 'push', '{"remote":"https://bob:hunter2@github.com/x.git","headers":{"X-Api-Key":"abcd1234"}}')),
        ]));
        $stack->registry->register(new FakeKeyedTool('push', 'git-push:origin'));
        $stack->registry->register(new FakeTool('read'));
        $stack->say('отправь');
        $stack->scheduler->awaitIdle();

        $shown = implode("\n", array_merge($stack->messenger->texts('send'), $stack->messenger->texts('edit')))
            . ($stack->approvals->find(1)->summary ?? '');
        self::assertStringContainsString('Выполняю read', $shown);
        self::assertStringNotContainsString('tok-zzzz-9999', $shown);
        self::assertStringNotContainsString('hunter2', $shown);
        self::assertStringNotContainsString('abcd1234', $shown);
        self::assertStringContainsString('github.com/x.git', $shown);
    }

    /** spec: brief/models.md#модель-вне-списка — two ways to allow; after outside data the list is not offered */
    public function testACardOfWhatIsOffTheListOffersToAddIt(): void {
        foreach ([false, true] as $outside) {
            $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::calls(new ToolCall('c1', 'make', '{}')), ScriptedLlm::text('Готово.')]));
            $tool = new class () implements \OpenCCK\App\Agent\Tool\Tool, \OpenCCK\App\Agent\Tool\GrantKeyed, \OpenCCK\App\Agent\Tool\OffersListing {
                public ?string $choice = 'not run';
                public function definition(): \Mercurius\Llm\ToolDefinition {
                    return new \Mercurius\Llm\ToolDefinition('make', 'Make', ['type' => 'object']);
                }
                public function danger(array $args): \OpenCCK\Domain\Agent\DangerClass {
                    return \OpenCCK\Domain\Agent\DangerClass::Irreversible;
                }
                public function untrusted(): bool {
                    return false;
                }
                public function timeout(): int {
                    return 30;
                }
                public function execute(array $args, \OpenCCK\App\Agent\Tool\ToolContext $context): \OpenCCK\App\Agent\Tool\ToolResult {
                    $this->choice = $context->choice;
                    return \OpenCCK\App\Agent\Tool\ToolResult::ok('done');
                }
                public function grantKey(array $args): string {
                    return 'model-offlist:voice:x';
                }
                public function describe(array $args): string {
                    return 'Модель x';
                }
                public function listing(array $args): string {
                    return 'voice';
                }
            };
            $stack->registry->register($tool);
            if ($outside) {
                $stack->conversations->taint($stack->conversations->openConversation($stack->members->ensureAgentOwner('telegram', '42', 'Owner')->id, 'telegram', '42'), 'browser');
            }
            $stack->say('озвучь');
            $stack->scheduler->awaitIdle();
            $data = [];
            foreach ($stack->messenger->buttons as $rows) {
                foreach ($rows as $row) {
                    foreach ($row as $button) {
                        $data[] = $button->data;
                    }
                }
            }
            self::assertSame($outside ? ['ap:1:a', 'ap:1:d', 'ap:1:n'] : ['ap:1:a', 'ap:1:l', 'ap:1:d', 'ap:1:n'], $data);

            $stack->press('ap:1:l');
            $stack->scheduler->awaitIdle();
            self::assertSame($outside ? 'not run' : 'list', $tool->choice, 'a button the card did not offer changes nothing');
        }
    }

    private function inProject(AgentStack $stack): void {
        $scopes = new class implements \OpenCCK\App\Agent\RunScopes {
            public function of(\OpenCCK\Domain\Agent\Run $run): array {
                return ['project:5'];
            }

            public function unattended(\OpenCCK\Domain\Agent\Run $run): ?string {
                return null;
            }
        };
        $stack->loop->useScopes($scopes);
        $stack->approvalService->useScopes($scopes, static fn(int $id): string => 'Игра');
    }

    /** spec: brief/agent-loop.md#все-в-проекте */
    public function testTheCardOffersAllTheWorkOfTheProject(): void {
        $this->inProject($this->stack);
        $this->waitingRun();
        $buttons = array_values(array_filter($this->stack->messenger->buttons, static fn(array $rows) => $rows !== []));
        $labels = [];
        foreach (array_merge(...$buttons[0]) as $button) {
            $labels[$button->data] = $button->text;
        }
        self::assertSame('Навсегда: всё в проекте «Игра»', $labels['ap:1:p'] ?? null);
        self::assertStringContainsString('не покрывает', $this->card());

        $this->stack->press('ap:1:p');
        $this->stack->scheduler->awaitIdle();

        self::assertTrue($this->stack->approvals->hasGrant(1, 'scope:project:5'));
        $this->stack->say('и ещё раз');
        $this->stack->scheduler->awaitIdle();
        self::assertSame(2, $this->push->runs, 'the next work of the project does not ask');
    }

    /** spec: brief/agent-loop.md#все-в-проекте — a forged press of a button the card did not carry changes nothing */
    public function testAPressOfAButtonTheCardDidNotOfferChangesNothing(): void {
        $this->waitingRun();
        $this->stack->press('ap:1:p');
        $this->stack->scheduler->awaitIdle();
        self::assertSame(RunStatus::WaitingApproval, $this->stack->runs->find(1)?->status);
        self::assertSame(0, $this->push->runs);
    }

    /** spec: brief/agent-loop.md#все-в-проекте — what is not the work of a project is not offered */
    public function testTheButtonIsNotOfferedForWhatStaysOutsideOrAfterOutsideData(): void {
        foreach (['member-role:3' => null, 'git-push:origin' => 'web'] as $key => $reads) {
            $calls = [ScriptedLlm::calls(new ToolCall('c1', 'push', '{}'))];
            if ($reads !== null) {
                array_unshift($calls, ScriptedLlm::calls(new ToolCall('c0', $reads, '{}')));
            }
            $stack = new AgentStack(new ScriptedLlm($calls));
            $stack->registry->register(new FakeKeyedTool('push', $key));
            $stack->registry->register(new \OpenCCK\Test\Support\FakeOutsideTool('web'));
            $this->inProject($stack);
            $stack->say('сделай');
            $stack->scheduler->awaitIdle();
            self::assertSame(RunStatus::WaitingApproval, $stack->runs->find(1)?->status, $key);
            self::assertNull($stack->approvals->find(1)?->scopeKey, $key);
            $stack->press('ap:1:p');
            self::assertFalse($stack->approvals->hasGrant(1, 'scope:project:5'), $key);
        }
    }
}
