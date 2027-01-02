<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use Amp\DeferredCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Messenger\IncomingCallback;
use OpenCCK\App\Agent\ChoiceQuestions;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryMemberRepository;

use function Amp\async;
use function Amp\delay;

/** spec: brief/agent-loop.md#вопрос-с-вариантами */
final class ChoiceQuestionsTest extends AsyncTestCase {
    private FakeMessenger $messenger;
    private InMemoryMemberRepository $members;
    private Member $vera;
    private Member $oleg;

    protected function setUp(): void {
        parent::setUp();
        $this->messenger = new FakeMessenger();
        $this->members = new InMemoryMemberRepository();
        $this->members->ensureAgentOwner('telegram', '1', 'Owner');
        $this->vera = $this->person('77', 'Vera');
        $this->oleg = $this->person('78', 'Oleg');
    }

    private function person(string $id, string $name): Member {
        $m = $this->members->createVisitor('telegram', $id, $name);
        return $this->members->decideVisitor($m->id, Role::user(), MemberStatus::Active) ?? $m;
    }

    private function questions(float $seconds = 5.0): ChoiceQuestions {
        return new ChoiceQuestions($this->messenger, $this->members, $seconds);
    }

    private function press(string $data, string $user = '77', string $message = '100', string $chat = '-5'): IncomingCallback {
        return new IncomingCallback('telegram', 'cb' . $data, $chat, $user, null, $message, $data, 'u' . $data);
    }

    /** @return array<array-key, mixed> */
    private static function decoded(mixed $result): array {
        self::assertIsString($result);
        $json = json_decode($result, true);
        self::assertIsArray($json);
        return $json;
    }

    public function testAPressOfTheAskerAnswersAndTheCardTellsTheAnswer(): void {
        $q = $this->questions();
        $answer = async(fn() => $q->ask(7, '-5', null, $this->vera, 'Какой формат отчёта?', ['PDF', 'Таблица', 'Текстом'], 2, false));
        delay(0.01);
        self::assertStringContainsString("Какой формат отчёта?\n\n1. PDF\n2. Таблица", $this->messenger->log[0][2]);
        self::assertSame(['1', '2', '3'], array_map(static fn($b) => $b->text, $this->messenger->buttons['100'][0]));

        $q->handleCallback($this->press('cq:1:2', '78'));
        $q->handleCallback($this->press('cq:1:2', '77', '999'));
        self::assertFalse($answer->isComplete(), 'another member, another message: not an answer');
        $q->handleCallback($this->press('cq:1:2'));

        self::assertSame(['outcome' => 'answered', 'choice' => 'Таблица', 'number' => 2], self::decoded($answer->await()));
        self::assertSame([], $this->messenger->buttons['100'], 'the buttons go once answered');
        $texts = array_map(static fn(array $entry): string => $entry[2], $this->messenger->log);
        self::assertStringContainsString('Таблица', (string) end($texts));
    }

    public function testATextWhileTheQuestionWaitsIsTheAnswer(): void {
        $q = $this->questions();
        $number = async(fn() => $q->ask(7, '-5', null, $this->vera, 'Формат?', ['PDF', 'Таблица'], null, false));
        delay(0.01);
        self::assertFalse($q->heard(7, $this->oleg, '1'), 'not the sender');
        self::assertFalse($q->heard(8, $this->vera, '1'), 'another conversation');
        self::assertTrue($q->heard(7, $this->vera, ' 1 '));
        self::assertSame('PDF', self::decoded($number->await())['choice'] ?? null);

        $own = async(fn() => $q->ask(7, '-5', null, $this->vera, 'Формат?', ['PDF', 'Таблица'], null, false));
        delay(0.01);
        self::assertTrue($q->heard(7, $this->vera, '7'), 'a number past the options keeps the question waiting');
        self::assertFalse($own->isComplete());
        self::assertTrue($q->heard(7, $this->vera, 'лучше в Markdown'));
        self::assertSame(['outcome' => 'answered', 'own' => 'лучше в Markdown'], self::decoded($own->await()));
        self::assertFalse($q->heard(7, $this->vera, 'дальше'), 'nothing waits: the message goes on as usual');
    }

    public function testSeveralAreChosenByButtonsOrByText(): void {
        $q = $this->questions();
        $buttons = async(fn() => $q->ask(7, '-5', null, $this->vera, 'Что включить?', ['Графики', 'Итоги', 'Ссылки'], null, true));
        delay(0.01);
        $q->handleCallback($this->press('cq:1:1'));
        $q->handleCallback($this->press('cq:1:3'));
        $q->handleCallback($this->press('cq:1:1'));
        $q->handleCallback($this->press('cq:1:3'));
        $q->handleCallback($this->press('cq:1:3'));
        self::assertFalse($buttons->isComplete());
        self::assertContains('☑ 3', array_map(static fn(\Mercurius\Messenger\Button $b): string => $b->text, $this->messenger->buttons['100'][0]));
        $q->handleCallback($this->press('cq:1:done'));
        self::assertSame(['outcome' => 'answered', 'choices' => ['Ссылки']], self::decoded($buttons->await()));

        $text = async(fn() => $q->ask(7, '-5', null, $this->vera, 'Что включить?', ['Графики', 'Итоги', 'Ссылки'], null, true));
        delay(0.01);
        self::assertTrue($q->heard(7, $this->vera, '1, 3'));
        self::assertSame(['outcome' => 'answered', 'choices' => ['Графики', 'Ссылки']], self::decoded($text->await()));
    }

    public function testSilenceTakesTheRecommendedOptionAndSaysSo(): void {
        $q = $this->questions(0.05);
        $result = self::decoded($q->ask(7, '-5', null, $this->vera, 'Формат?', ['PDF', 'Таблица'], 2, false));
        self::assertSame('timed_out', $result['outcome'] ?? null);
        self::assertSame('Таблица', $result['choice'] ?? null);
        self::assertTrue($result['chosen_for_them'] ?? null);
        self::assertSame([], $this->messenger->buttons['100']);

        $open = self::decoded($q->ask(7, '-5', null, $this->vera, 'Что ещё?', [], null, false));
        self::assertSame(['outcome' => 'timed_out'], $open, 'nothing to choose for them');
        $q->handleCallback($this->press('cq:1:1'));
        self::assertSame(t_closed(), $this->messenger->answers[0][1] ?? null);
    }

    public function testAStoppedRunTakesTheQuestionAway(): void {
        $q = $this->questions();
        $stop = new DeferredCancellation();
        $answer = async(fn() => $q->ask(7, '-5', null, $this->vera, 'Формат?', ['PDF'], null, false, $stop->getCancellation()));
        delay(0.01);
        $stop->cancel();
        self::assertSame(['outcome' => 'cancelled'], self::decoded($answer->await()));
        self::assertFalse($q->heard(7, $this->vera, '1'));
    }

    public function testTheClientAppPressesAsTheMemberItsSessionIs(): void {
        $q = $this->questions();
        $answer = async(fn() => $q->ask(7, 'ws:p' . $this->vera->id, null, $this->vera, 'Формат?', ['PDF', 'Таблица'], null, false));
        delay(0.01);
        $q->handleCallback(new IncomingCallback('ws', 'c1', 'ws:p' . $this->vera->id, 'p' . $this->oleg->id, null, '100', 'cq:1:1', 'u1'));
        self::assertFalse($answer->isComplete());
        $q->handleCallback(new IncomingCallback('ws', 'c2', 'ws:p' . $this->vera->id, 'p' . $this->vera->id, null, '100', 'cq:1:1', 'u2'));
        self::assertSame('PDF', self::decoded($answer->await())['choice'] ?? null);
    }

    public function testAQuestionNobodySeesIsUndelivered(): void {
        $this->messenger->sendResults[] = \Mercurius\Messenger\SendResult::failed(\Mercurius\Messenger\SendErrorKind::Forbidden, 'blocked');
        self::assertSame(['outcome' => 'undelivered'], self::decoded($this->questions()->ask(7, '-5', null, $this->vera, 'Формат?', ['PDF'], null, false)));
    }

    public function testSecretsAreMaskedInTheQuestionShown(): void {
        $q = $this->questions(0.01);
        $q->ask(7, '-5', null, $this->vera, 'Взять ключ sk-or-v1-0123456789abcdef0123456789abcdef?', ['Да'], null, false);
        self::assertStringNotContainsString('0123456789abcdef0123', $this->messenger->log[0][2]);
    }
}

function t_closed(): string {
    return \Mercurius\I18n\t('agent.question.closed');
}
