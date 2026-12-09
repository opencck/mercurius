<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Closure;
use Mercurius\Messenger\Button;
use Mercurius\Messenger\CallbackHandler;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Repository\MemberRepository;
use Psr\Log\LoggerInterface;

use function Mercurius\I18n\t;

/**
 * An owner adds another owner: /owner <number> in the private chat shows a card, an owner's press gives the member the
 * role admin. Nobody stops being an owner by it; a role is taken away with /role, like any.
 *
 * spec: brief/participants.md#свои-роли — /owner adds another administrator
 */
final class AgentOwnershipTransfer implements CallbackHandler {
    public const PREFIX = 'ow';
    private const LIFETIME = 600;

    /** @var array<string, array{from: int, to: int, until: int}> nonce => the transfer the card asks for */
    private array $pending = [];
    /** @var Closure(): int */
    private readonly Closure $clock;

    /** @param (Closure(): int)|null $clock */
    public function __construct(
        private readonly MemberRepository $members,
        private readonly Messenger $messenger,
        private readonly AgentOwnerDirectory $agentOwner,
        private readonly LoggerInterface $logger,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn(): int => time();
    }

    /** Shows the card for /owner <number>; the text to answer with when there is no card. */
    public function ask(Member $agentOwner, string $chatId, string $argument): ?string {
        if (!ctype_digit(trim($argument))) {
            return t('agent_ownership.usage');
        }
        $target = $this->members->find((int) trim($argument));
        if ($target === null || !$this->eligible($agentOwner, $target)) {
            return t('agent_ownership.not_eligible');
        }
        $nonce = bin2hex(random_bytes(4));
        $this->pending[$nonce] = ['from' => $agentOwner->id, 'to' => $target->id, 'until' => ($this->clock)() + self::LIFETIME];
        $this->messenger->send(new OutgoingMessage($chatId, sprintf(t('agent_ownership.card'), $target->id, $target->displayName ?? '—'), buttons: [[
            new Button(t('agent_ownership.confirm'), self::PREFIX . ':' . $nonce . ':y'),
            new Button(t('agent_ownership.cancel'), self::PREFIX . ':' . $nonce . ':n'),
        ]]));
        return null;
    }

    public function handleCallback(IncomingCallback $callback): void {
        if (preg_match('/^' . self::PREFIX . ':([0-9a-f]{8}):([yn])$/', $callback->data, $m) !== 1) {
            $this->messenger->answerCallback($callback->callbackId);
            return;
        }
        $request = $this->pending[$m[1]] ?? null;
        unset($this->pending[$m[1]]);
        $text = match (true) {
            $request === null || $request['until'] < ($this->clock)() => t('agent_ownership.expired'),
            $m[2] === 'n' => t('agent_ownership.cancelled'),
            default => $this->pass($request['from'], $request['to']),
        };
        $this->messenger->answerCallback($callback->callbackId, $text);
        if ($callback->messageId !== null) {
            $this->messenger->edit($callback->chatId, $callback->messageId, $text);
        }
    }

    private function pass(int $from, int $to): string {
        $sender = $this->members->find($from);
        $target = $this->members->find($to);
        // the press comes from an owner (CallbackRouter); the one who asked must still be an owner
        if ($sender === null || !$sender->isAgentOwner() || $target === null || !$this->eligible($sender, $target) || !$this->members->addAgentOwner($to)) {
            return t('agent_ownership.failed');
        }
        $this->agentOwner->forget();
        $this->logger->notice('Owner added', ['by' => $from, 'member' => $to]);
        // the new owner's own private chat: the messenger they wrote from, not only Telegram
        $chat = HomeMessenger::personChat($this->members, $to, $this->messenger->name())[1] ?? null;
        if ($chat !== null) {
            $this->messenger->send(new OutgoingMessage($chat, t('agent_ownership.welcome')));
        }
        return sprintf(t('agent_ownership.done'), $target->id, $target->displayName ?? '—');
    }

    private function eligible(Member $agentOwner, Member $target): bool {
        return $target->id !== $agentOwner->id && !$target->isAgentOwner() && $target->type === MemberType::Human && $target->status === MemberStatus::Active;
    }
}
