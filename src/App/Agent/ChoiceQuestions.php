<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredFuture;
use Mercurius\Messenger\Button;
use Mercurius\Messenger\CallbackHandler;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\MemberRepository;

use function Mercurius\I18n\t;

/**
 * A question with options the agent asks the member of its run at a fork: the options in the text of the message,
 * buttons with their numbers (a phone cuts long labels; a button carries 64 bytes), several chosen by toggles and
 * "Done". The answer is a press of the sender on that very message, or a text of the sender while the question waits —
 * a number of an option, several numbers, or their own words. The run waits inside the call, briefly: silence past the
 * time takes the recommended option for them and says so, or leaves the question unanswered; a stopped run takes it
 * away. Nothing outlives the process: a restart ends the run's call as interrupted, as any call.
 *
 * spec: brief/agent-loop.md#вопрос-с-вариантами
 * ref: references/hermes-agent/tools/clarify_gateway.py@e96221fa:L49-L62, L186-L273, L299-L319 (clarify gateway) — who may
 *      answer, a text while waiting is parsed as a number or several, waiting is short; отступление: любой другой текст —
 *      свой ответ, а не снятие вопроса: вариант «другое» всегда открыт
 * ref: references/hermes-agent/plugins/platforms/telegram/adapter.py@e96221fa:L3881-L3901 (clarify buttons) — the full
 *      text of the options in the message, numbers on the buttons
 * ref: references/hermes-agent/plugins/platforms/telegram/telegram_clarify_binding.py@e96221fa:L42-L60 — a press counts
 *      only from the message the question is drawn on
 */
final class ChoiceQuestions implements CallbackHandler {
    public const PREFIX = 'cq';
    public const OPTIONS_MAX = 4;
    public const QUESTION_MAX = 500;
    public const OPTION_MAX = 100;
    public const OWN_MAX = 2000;

    private int $next = 0;
    /**
     * @var array<int, array{answer: DeferredFuture<string>, conversation: int, chat: string, member: int, options: list<string>, multiple: bool, chosen: list<int>, message: ?string, text: string}>
     */
    private array $waiting = [];

    /** @param float $seconds how long a question waits (AGENT_QUESTION_TIMEOUT) */
    public function __construct(
        private readonly Messenger $messenger,
        private readonly MemberRepository $members,
        private readonly float $seconds = 90.0,
    ) {}

    /**
     * Asks and waits; the outcome for the model as JSON: answered (choice and number, choices, or own words), timed_out
     * (with the recommended choice made for them, when there is one), cancelled, undelivered.
     *
     * @param list<string> $options up to OPTIONS_MAX; none — an open question
     * @param ?int $recommended the number of the option taken when nobody answers (one choice only)
     */
    public function ask(int $conversation, string $chat, ?string $thread, Member $member, string $question, array $options, ?int $recommended, bool $multiple, ?Cancellation $cancellation = null): string {
        $options = array_map(static fn(string $o): string => SecretMasker::mask(mb_substr(trim($o), 0, self::OPTION_MAX)), array_slice($options, 0, self::OPTIONS_MAX));
        $multiple = $multiple && $options !== [];
        $recommended = !$multiple && $recommended !== null && $recommended >= 1 && $recommended <= count($options) ? $recommended : null;
        $id = ++$this->next;
        $text = $this->text(SecretMasker::mask(mb_substr(trim($question), 0, self::QUESTION_MAX)), $options, $recommended, $multiple);
        try {
            $sent = $this->messenger->send(new OutgoingMessage($chat, $text, threadId: $thread, buttons: $this->buttons($id, $options, $multiple, [])));
        } catch (\Throwable) {
            return self::outcome(['outcome' => 'undelivered']);
        }
        if (!$sent->success) {
            return self::outcome(['outcome' => 'undelivered']);
        }
        /** @var DeferredFuture<string> $answer */
        $answer = new DeferredFuture();
        $this->waiting[$id] = ['answer' => $answer, 'conversation' => $conversation, 'chat' => $chat, 'member' => $member->id, 'options' => $options, 'multiple' => $multiple, 'chosen' => [], 'message' => $sent->messageId, 'text' => $text];
        $timer = \Revolt\EventLoop::delay($this->seconds, function () use ($id, $recommended): void {
            $w = $this->waiting[$id] ?? null;
            if ($w === null) {
                return;
            }
            if ($recommended !== null) {
                $choice = $w['options'][$recommended - 1];
                $this->close($id, sprintf(t('agent.question.timed_out_chosen'), $choice), ['outcome' => 'timed_out', 'choice' => $choice, 'number' => $recommended, 'chosen_for_them' => true]);
            } else {
                $this->close($id, t('agent.question.timed_out'), ['outcome' => 'timed_out']);
            }
        });
        try {
            return $answer->getFuture()->await($cancellation);
        } catch (CancelledException) {
            $this->close($id, t('agent.question.cancelled'), ['outcome' => 'cancelled']);
            return self::outcome(['outcome' => 'cancelled']);
        } finally {
            \Revolt\EventLoop::cancel($timer);
            unset($this->waiting[$id]);
        }
    }

    /**
     * A text of a member while a question of their run waits in this conversation: the answer. A number past the options
     * keeps the question waiting (true — the text is taken); any other text is the member's own answer.
     *
     * @return bool whether the text was taken by a question (false — it goes on as a usual message)
     */
    public function heard(int $conversation, Member $member, string $text): bool {
        foreach ($this->waiting as $id => $w) {
            if ($w['conversation'] !== $conversation || $w['member'] !== $member->id) {
                continue;
            }
            $text = trim($text);
            $count = count($w['options']);
            if ($count > 0 && preg_match('/^\d+(\s*[,;\s]\s*\d+)*$/u', $text) === 1) {
                $numbers = array_values(array_unique(array_map('intval', preg_split('/[^\d]+/', $text) ?: [])));
                $valid = array_values(array_filter($numbers, static fn(int $n): bool => $n >= 1 && $n <= $count));
                if ($valid === [] || count($valid) !== count($numbers) || (!$w['multiple'] && count($valid) > 1)) {
                    return true;
                }
                $this->answer($id, $valid);
                return true;
            }
            $own = mb_substr($text, 0, self::OWN_MAX);
            $this->close($id, sprintf(t('agent.question.own'), $own), ['outcome' => 'answered', 'own' => $own]);
            return true;
        }
        return false;
    }

    public function handleCallback(IncomingCallback $callback): void {
        if (preg_match('~^cq:(\d+):(\d+|done)$~D', $callback->data, $m) !== 1 || !isset($this->waiting[(int) $m[1]])) {
            $this->messenger->answerCallback($callback->callbackId, t('agent.question.closed'));
            return;
        }
        $id = (int) $m[1];
        $w = $this->waiting[$id];
        // the client app presses as `p<member>`: the server sets it by the session, the client cannot choose it
        $bySender = $callback->messenger === \Mercurius\Messenger\Websocket\WebsocketMessenger::NAME
            ? $callback->userId === 'p' . $w['member']
            : $this->members->findByMessengerAccount($callback->messenger, $callback->userId)?->id === $w['member'];
        if (!$bySender || $callback->chatId !== $w['chat'] || $callback->messageId !== $w['message']) {
            $this->messenger->answerCallback($callback->callbackId, t('agent.question.not_yours'));
            return;
        }
        if ($m[2] === 'done') {
            $w['chosen'] === [] ? $this->messenger->answerCallback($callback->callbackId, t('agent.question.choose_first')) : $this->answer($id, $w['chosen'], $callback->callbackId);
            return;
        }
        $n = (int) $m[2];
        if ($n < 1 || $n > count($w['options'])) {
            $this->messenger->answerCallback($callback->callbackId, t('agent.question.closed'));
            return;
        }
        if (!$w['multiple']) {
            $this->answer($id, [$n], $callback->callbackId);
            return;
        }
        $chosen = in_array($n, $w['chosen'], true) ? array_values(array_diff($w['chosen'], [$n])) : [...$w['chosen'], $n];
        sort($chosen);
        $this->waiting[$id]['chosen'] = $chosen;
        $this->messenger->answerCallback($callback->callbackId);
        if ($w['message'] !== null) {
            $this->messenger->edit($w['chat'], $w['message'], $w['text'], buttons: $this->buttons($id, $w['options'], true, $chosen));
        }
    }

    /** @param list<int> $numbers chosen, 1-based, valid */
    private function answer(int $id, array $numbers, ?string $callbackId = null): void {
        $w = $this->waiting[$id];
        $choices = array_map(static fn(int $n): string => $w['options'][$n - 1], $numbers);
        if ($callbackId !== null) {
            $this->messenger->answerCallback($callbackId, t('agent.question.taken'));
        }
        $this->close($id, sprintf(t('agent.question.answered'), implode(', ', $choices)), $w['multiple']
            ? ['outcome' => 'answered', 'choices' => $choices]
            : ['outcome' => 'answered', 'choice' => $choices[0], 'number' => $numbers[0]]);
    }

    /** @param array<string, mixed> $outcome */
    private function close(int $id, string $line, array $outcome): void {
        $w = $this->waiting[$id] ?? null;
        if ($w === null) {
            return;
        }
        unset($this->waiting[$id]);
        if ($w['message'] !== null) {
            // the buttons go: a later press is told the question is closed
            $this->messenger->edit($w['chat'], $w['message'], $w['text'] . "\n\n" . $line);
        }
        if (!$w['answer']->isComplete()) {
            $w['answer']->complete(self::outcome($outcome));
        }
    }

    /** @param list<string> $options */
    private function text(string $question, array $options, ?int $recommended, bool $multiple): string {
        $lines = [];
        foreach ($options as $i => $option) {
            $lines[] = sprintf('%d. %s', $i + 1, $option) . ($recommended === $i + 1 ? ' — ' . t('agent.question.recommended') : '');
        }
        $hint = $options === [] ? t('agent.question.hint_open') : t($multiple ? 'agent.question.hint_several' : 'agent.question.hint_one');
        return $question . ($lines === [] ? '' : "\n\n" . implode("\n", $lines)) . "\n\n" . $hint;
    }

    /**
     * @param list<string> $options
     * @param list<int> $chosen
     * @return list<list<Button>>
     */
    private function buttons(int $id, array $options, bool $multiple, array $chosen): array {
        if ($options === []) {
            return [];
        }
        $row = [];
        foreach (array_keys($options) as $i) {
            $label = (string) ($i + 1);
            $row[] = new Button($multiple ? (in_array($i + 1, $chosen, true) ? '☑ ' : '☐ ') . $label : $label, sprintf('%s:%d:%d', self::PREFIX, $id, $i + 1));
        }
        return $multiple ? [$row, [new Button(t('agent.question.done'), sprintf('%s:%d:done', self::PREFIX, $id))]] : [$row];
    }

    /** @param array<string, mixed> $outcome */
    private static function outcome(array $outcome): string {
        return json_encode($outcome, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
