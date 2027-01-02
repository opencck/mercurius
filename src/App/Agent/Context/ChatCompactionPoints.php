<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Context;

use Closure;
use DomainException;
use OpenCCK\App\Service\ChatChoices;
use OpenCCK\Domain\Agent\ConversationMeta;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\ChatCompactionPointRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function Mercurius\I18n\t;

/**
 * The compaction point of a chat: /autocompact of any messenger, the chat_model tool and the client app go through here.
 * Who chooses the model of a chat chooses its point. While "auto" holds, the agent moves it itself for the task, within
 * bounds.
 *
 * spec: brief/agent-loop.md#точка-сжатия-чата
 * No counterpart in the references: hermes has /compress (compact now) and no point of a session.
 */
final class ChatCompactionPoints {
    /** chats no person reads as a chat: a job, a subagent, a peer */
    private const NO_CHAT = ['job', 'subagent', 'a2a'];

    /** @param (Closure(string, string, string): void)|null $changed the devices of the chat read its header again */
    public function __construct(
        private readonly ChatCompactionPointRepository $chats,
        private readonly PointReport $report,
        private readonly ?Closure $changed = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * @param string|null $value `40%`, `400k`, `auto`; null or "reset" — the level above holds again
     * @throws DomainException no right, or not a value
     */
    public function choose(Member $by, string $messenger, string $chatId, string $threadId, ?string $value): void {
        if (!ChatChoices::may($by)) {
            throw new DomainException(t('chat_choice.no_right'));
        }
        $point = LevelPoints::read((string) $value);
        if ($point === null) {
            $this->chats->reset($messenger, $chatId, $threadId);
        } else {
            $this->chats->set($messenger, $chatId, $threadId, (string) $point, $by->id);
        }
        $this->logger->notice('The compaction point of a chat is set', ['messenger' => $messenger, 'member' => $by->id, 'point' => $point === null ? null : (string) $point]);
        $this->told($messenger, $chatId, $threadId);
    }

    /** /autocompact: without an argument — what holds and how to set it. */
    public function command(Member $sender, ConversationMeta $chat, string $argument): string {
        if (!ChatChoices::may($sender)) {
            return t('chat_choice.no_right');
        }
        $argument = trim($argument);
        if ($argument === '') {
            return $this->report->line($chat->id) . "\n\n" . t('chat_choice.compaction.hint');
        }
        try {
            $this->choose($sender, $chat->messenger, $chat->chatId, $chat->threadId, $argument);
        } catch (DomainException $e) {
            return $e->getMessage();
        }
        $now = $this->report->of($chat->id);
        return t('chat_choice.compaction.saved') . ' ' . $this->report->line($chat->id) . ($now->used !== null && $now->used > $now->point ? t('chat_choice.compaction.below') : '');
    }

    /** What holds in the conversation, in words. */
    public function line(int $conversationId): string {
        return $this->report->line($conversationId);
    }

    public function now(int $conversationId): PointNow {
        return $this->report->of($conversationId);
    }

    /**
     * The agent moves "auto" for its task: a long work with big files needs more room, a talk needs less. Once a run; over
     * the beginning only for a member who may choose models, since the move raises what each step costs.
     *
     * spec: brief/agent-loop.md#сдвиг-точки-агентом
     *
     * @throws DomainException the move is not allowed
     */
    public function adjust(Member $talker, int $runId, bool $subagent, ConversationMeta $chat, int $percent, string $reason): void {
        if ($subagent || in_array($chat->messenger, self::NO_CHAT, true)) {
            throw new DomainException(t('tool.chat_model.adjust.not_here'));
        }
        $now = $this->report->of($chat->id);
        $refusal = match (true) {
            !$now->in->isAuto() => sprintf(t('tool.chat_model.adjust.fixed'), $now->in->value === null ? t('agent.context_point.unset') : (string) $now->in->value),
            $now->window < CompactionPoint::BIG_WINDOW => t('tool.chat_model.adjust.small'),
            $percent < CompactionPoint::AUTO_MIN || $percent > CompactionPoint::AUTO_MAX => sprintf(t('tool.chat_model.adjust.bounds'), CompactionPoint::AUTO_MIN, CompactionPoint::AUTO_MAX),
            $percent > CompactionPoint::AUTO_START && !ChatChoices::may($talker) => sprintf(t('tool.chat_model.adjust.needs_right'), CompactionPoint::AUTO_START),
            ($this->chats->find($chat->messenger, $chat->chatId, $chat->threadId)['run'] ?? null) === $runId => t('tool.chat_model.adjust.once'),
            default => null,
        };
        if ($refusal !== null) {
            throw new DomainException($refusal);
        }
        $this->chats->move($chat->messenger, $chat->chatId, $chat->threadId, $percent, mb_substr(trim($reason), 0, 200), $runId);
        $this->logger->notice('The compaction point of a chat is moved by the agent', ['messenger' => $chat->messenger, 'member' => $talker->id, 'run' => $runId, 'conversation' => $chat->id, 'from' => $now->in->moved ?? CompactionPoint::AUTO_START, 'to' => $percent]);
        $this->told($chat->messenger, $chat->chatId, $chat->threadId);
    }

    /** A new conversation begins with "auto" where it begins: the move was made for the task before. */
    public function renewed(string $messenger, string $chatId, string $threadId): void {
        $this->chats->forgetMove($messenger, $chatId, $threadId);
    }

    private function told(string $messenger, string $chatId, string $threadId): void {
        if ($this->changed !== null) {
            ($this->changed)($messenger, $chatId, $threadId);
        }
    }
}
