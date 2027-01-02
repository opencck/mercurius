<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use Mercurius\Messenger\Button;
use Mercurius\Messenger\CallbackHandler;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Service\AgentOwnerDirectory;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\MemberRepository;
use Mercurius\Memory\App\Audience;
use Mercurius\Memory\App\MemoryProposals;
use Mercurius\Memory\Domain\Fact;
use Mercurius\Memory\Domain\MemoryStore;
use Mercurius\Memory\Domain\MemoryProposal;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function Mercurius\I18n\t;

/**
 * A memory proposal is a card in the owner's chat: accept or reject, decided once. The run that proposed does not
 * wait; the change applies when the owner presses.
 *
 * spec: brief/memory.md#как-сделано-области-и-факты — the owner approves what goes into memory
 */
final class MemoryCards implements CallbackHandler {
    public const PREFIX = 'mp';
    /** the button that forgets a fact the agent wrote itself */
    public const FORGET = 'mf';

    /** @var (\Closure(int, string): int)|null in how many days the person said a text in their own messages */
    private ?\Closure $days = null;
    /** @var (\Closure(Member, string): void)|null lets sleep make a kind of edits by itself from now on */
    private ?\Closure $always = null;

    /**
     * The third button of sleep's cards, «Always do so»: accepts the card and gives sleep the standing permission for
     * its kind of edit.
     *
     * spec: brief/memory.md#постоянное-разрешение
     * @param \Closure(Member, string): void $always the owner and the kind (SleepEdit::COPY, MERGE)
     */
    public function useAlways(\Closure $always): void {
        $this->always = $always;
    }

    /** The kind of standing permission a card of sleep may give; null — the card is not sleep's. */
    private static function always(MemoryProposal $memoryProposal): ?string {
        if ($memoryProposal->provenance !== MemoryProposal::SLEEP) {
            return null;
        }
        return match ($memoryProposal->kind) {
            MemoryProposal::FORGET => \Mercurius\Memory\Domain\SleepEdit::COPY,
            MemoryProposal::MERGE => \Mercurius\Memory\Domain\SleepEdit::MERGE,
            default => null,
        };
    }

    public function __construct(
        private readonly MemoryProposals $memoryProposals,
        private readonly MemoryStore $store,
        private readonly Messenger $messenger,
        private readonly AgentOwnerDirectory|string $agentOwnerChatId,
        private readonly MemberRepository $members,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * spec: brief/memory.md#консолидация-dreaming — the card says on how many days the person said it: code tells what holds
     *       from what was said once
     *
     * @param \Closure(int, string): int $days the person and the text => the number of days
     */
    public function useCorroboration(\Closure $days): void {
        $this->days = $days;
    }

    /**
     * spec: brief/members.md#несколько-пользователей — a fact of a member's own memory is theirs to approve: the card goes
     * to their private chat; everything else goes to the owner
     */
    public function show(MemoryProposal $memoryProposal): bool {
        if ($memoryProposal->personal()) {
            return $this->ask($memoryProposal);
        }
        $chatId = AgentOwnerDirectory::chat($this->agentOwnerChatId);
        // spec: brief/memory.md#постоянное-разрешение — what sleep found, in a member's memory too, goes to the owner
        $sender = $memoryProposal->provenance === MemoryProposal::SLEEP ? null : $this->memberOf($memoryProposal);
        if ($sender !== null) {
            // the member's own private chat, in the messenger they wrote from (not only Telegram)
            $chatId = \OpenCCK\App\Service\HomeMessenger::personChat($this->members, $sender, $this->messenger->name())[1] ?? AgentOwnerDirectory::chat($this->agentOwnerChatId);
        }
        // spec: brief/memory.md#запись-сведения-о-людях-и-забывание — a fact the agent wrote itself comes as a notice the owner
        //       may undo with one press; anything else waits for the owner's decision
        $written = $memoryProposal->kind === MemoryProposal::ADD && $memoryProposal->status === MemoryProposal::APPROVED && $memoryProposal->factId !== null;
        $result = $this->messenger->send(new OutgoingMessage($chatId, $written ? t('agent.memory_cards.written') . "\n" . $this->card($memoryProposal) : $this->card($memoryProposal, true), buttons: [$written ? [
            new Button(t('agent.memory_cards.forget'), sprintf('%s:%d:f', self::FORGET, $memoryProposal->factId)),
        ] : [
            new Button(t('agent.memory_cards.prinyat'), sprintf('%s:%d:a', self::PREFIX, $memoryProposal->id)),
            new Button(t('agent.memory_cards.otklonit'), sprintf('%s:%d:r', self::PREFIX, $memoryProposal->id)),
            ...($this->always !== null && self::always($memoryProposal) !== null ? [new Button(t('agent.memory_cards.always'), sprintf('%s:%d:w', self::PREFIX, $memoryProposal->id))] : []),
        ]]));
        if (!$result->success || $result->messageId === null) {
            $this->logger->warning('Memory card was not delivered', ['proposal' => $memoryProposal->id]);
            return false;
        }
        $this->store->setCard($memoryProposal->id, $chatId, $result->messageId);
        return true;
    }

    /** @var (\Closure(int): bool)|null whether a run read no outside data */
    private ?\Closure $clean = null;

    /** @param \Closure(int): bool $clean whether a run read no outside data: the card of a run that did says so */
    public function useClean(\Closure $clean): void {
        $this->clean = $clean;
    }

    /**
     * A card only the person it is about decides: in their private chat and nowhere else. Nobody to ask — nothing is kept.
     *
     * spec: brief/memory.md#чувствительные-сведения
     */
    private function ask(MemoryProposal $memoryProposal): bool {
        $holder = $this->holder($memoryProposal);
        $chatId = match (true) {
            $holder === null => null,
            $holder->isAgentOwner() => AgentOwnerDirectory::chat($this->agentOwnerChatId),
            default => \OpenCCK\App\Service\HomeMessenger::personChat($this->members, $holder->id, $this->messenger->name())[1] ?? null,
        };
        $result = $chatId === null || $chatId === '' ? null : $this->messenger->send(new OutgoingMessage($chatId, $this->question($memoryProposal), buttons: [[
            new Button($memoryProposal->kind === MemoryProposal::FORGET_ALL
                ? sprintf(t('agent.memory_cards.forget_all_yes'), (int) $memoryProposal->text)
                : t($memoryProposal->again ? 'agent.memory_cards.again_yes' : 'agent.memory_cards.keep'), sprintf('%s:%d:a', self::PREFIX, $memoryProposal->id)),
            new Button(t('agent.memory_cards.not_keep'), sprintf('%s:%d:r', self::PREFIX, $memoryProposal->id)),
        ]]));
        if ($chatId === null || $result === null || !$result->success || $result->messageId === null) {
            $this->memoryProposals->drop($memoryProposal, false);
            $this->logger->notice('Nobody to ask about a personal memory proposal: dropped', ['proposal' => $memoryProposal->id]);
            return false;
        }
        $this->store->setCard($memoryProposal->id, $chatId, $result->messageId);
        return true;
    }

    private function question(MemoryProposal $memoryProposal): string {
        $text = SecretMasker::mask($memoryProposal->text);
        if ($memoryProposal->kind === MemoryProposal::FORGET_ALL) {
            $card = sprintf(t('agent.memory_cards.forget_all'), (int) $memoryProposal->text);
        } else {
            $at = $memoryProposal->again ? $this->memoryProposals->forgottenAt($memoryProposal->text) : null;
            $card = ($memoryProposal->again
                ? sprintf(t('agent.memory_cards.again'), $at === null ? '—' : date('Y-m-d', $at))
                : t('agent.memory_cards.sensitive')) . "\n\n" . $text;
            if ($memoryProposal->kind === MemoryProposal::CHANGE && $memoryProposal->factId !== null) {
                $card .= "\n\n" . sprintf(t('agent.memory_cards.izmenit_fakt'), $memoryProposal->factId);
            }
            $card .= "\n\n" . sprintf(t('agent.memory_cards.seen_where'), $this->place($memoryProposal->scope));
        }
        $outside = $memoryProposal->runId !== null && $this->clean !== null && !($this->clean)($memoryProposal->runId);
        return $card . ($outside ? "\n" . t('agent.memory_cards.outside') : '');
    }

    /**
     * Whom a personal proposal is about: the holder of the memory it goes to; for the memory of a chat or a project the one
     * whose words they were.
     */
    private function holder(MemoryProposal $memoryProposal): ?Member {
        if ($memoryProposal->scope === \Mercurius\Memory\App\Audience::AGENT_OWNER) {
            return $this->members->agentOwner();
        }
        $id = preg_match('~^member:(\d+)$~', $memoryProposal->scope, $m) === 1 ? (int) $m[1] : $memoryProposal->memberId;
        return $id === null ? null : $this->members->find($id);
    }

    /** What the person's press did, without the text when it is not kept. */
    private function answered(MemoryProposal $memoryProposal, \Mercurius\Memory\App\Decision $decision, bool $approve): string {
        if (!$approve || !$decision->applied) {
            return $decision->outcome;
        }
        if ($memoryProposal->kind === MemoryProposal::FORGET_ALL) {
            // the copies are cleaned apart from the press: hundreds of facts are minutes of work
            \Amp\async(fn() => $this->memoryProposals->resume())->ignore();
            return sprintf(t('agent.memory_cards.forgot_all'), (int) $memoryProposal->text);
        }
        return t('agent.memory_cards.kept') . "\n\n" . SecretMasker::mask($memoryProposal->text);
    }

    /**
     * Cards nobody pressed: their texts are gone from the store, here they leave the chat.
     *
     * @param list<array{string, string}> $cards
     */
    public function expired(array $cards): void {
        foreach ($cards as [$chatId, $messageId]) {
            $this->messenger->edit($chatId, $messageId, t('agent.memory_cards.expired'));
        }
    }

    public function handleCallback(IncomingCallback $callback): void {
        if (preg_match('/^mf:(\d+):f$/', $callback->data, $forget) === 1) {
            $this->forgetWritten($callback, (int) $forget[1]);
            return;
        }
        if (preg_match('/^mp:(\d+):([arw])$/', $callback->data, $match) !== 1) {
            $this->messenger->answerCallback($callback->callbackId);
            return;
        }
        $approve = $match[2] !== 'r';
        $presser = $this->members->findByMessengerAccount($callback->messenger, $callback->userId);
        $card = $this->store->proposal((int) $match[1]);
        $kind = $card === null ? null : self::always($card);
        // a standing permission is the owner's to give, and only on a card of sleep
        if ($match[2] === 'w' && ($presser === null || !$presser->isAgentOwner() || $kind === null || $this->always === null)) {
            $this->messenger->answerCallback($callback->callbackId, t('agent.callback_router.eto_mozhet_tolko_vladelets'), true);
            return;
        }
        if (!$this->mayDecide($callback, (int) $match[1])) {
            $this->messenger->answerCallback($callback->callbackId, t($card !== null && $card->personal() ? 'agent.memory_cards.only_person' : 'agent.callback_router.eto_mozhet_tolko_vladelets'), true);
            return;
        }
        try {
            $decision = $this->memoryProposals->decide((int) $match[1], $approve);
        } catch (Throwable $e) {
            $this->logger->error('Memory proposal could not be applied', ['proposal' => (int) $match[1], 'error' => $e::class]);
            $this->messenger->answerCallback($callback->callbackId, t('agent.memory_cards.ne_poluchilos_izmenit_pamyat_nazhmite'), true);
            return;
        }
        if ($decision === null) {
            $this->messenger->answerCallback($callback->callbackId, t('agent.memory_cards.uzhe_resheno'));
            return;
        }
        $outcome = $decision->outcome;
        if ($match[2] === 'w') {
            ($this->always)($presser, $kind);
            $outcome .= "\n" . sprintf(t('agent.memory_cards.always_set'), $kind);
        }
        $this->messenger->answerCallback($callback->callbackId, $decision->outcome);
        if ($callback->messageId !== null) {
            // a card that shows what it has just had forgotten would keep the text
            $forgotten = $decision->memoryProposal->kind === MemoryProposal::FORGET && $approve && $decision->applied;
            $this->messenger->edit($callback->chatId, $callback->messageId, match (true) {
                $decision->memoryProposal->personal() => $this->answered($decision->memoryProposal, $decision, $approve),
                $forgotten => sprintf(t('agent.memory_cards.pamyat_fakt_zabyt_vladeltsem'), (int) $decision->memoryProposal->factId) . "\n\n" . $outcome,
                default => $this->card($decision->memoryProposal) . "\n\n" . $outcome,
            });
        }
        $this->logger->info('Memory proposal decided', ['proposal' => $decision->memoryProposal->id, 'kind' => $decision->memoryProposal->kind, 'approved' => $approve, 'applied' => $decision->applied]);
    }

    /** The member whose own memory a proposal is about; null — the owner's or a chat's memory. */
    private function memberOf(MemoryProposal $memoryProposal): ?int {
        if (preg_match('~^member:(\d+)$~', $memoryProposal->scope, $m) !== 1) {
            return null;
        }
        $member = $this->members->find((int) $m[1]);
        return $member === null || $member->isAgentOwner() ? null : $member->id;
    }

    /** The owner undoes a fact the agent wrote: it is forgotten, as by /forget. */
    private function forgetWritten(IncomingCallback $callback, int $factId): void {
        $presser = $this->members->findByMessengerAccount($callback->messenger, $callback->userId);
        $scope = $this->store->fact($factId)?->scope;
        // the owner forgets any fact; a member — one of their own memory
        $mine = $presser !== null && $scope === \Mercurius\Memory\App\Audience::member($presser->id);
        if ($presser === null || (!$presser->isAgentOwner() && !$mine)) {
            $this->messenger->answerCallback($callback->callbackId, t('agent.callback_router.eto_mozhet_tolko_vladelets'), true);
            return;
        }
        $forgotten = $this->memoryProposals->forget($factId);
        $this->messenger->answerCallback($callback->callbackId, $forgotten !== null ? t('agent.memory_cards.forgotten') : t('agent.memory_cards.uzhe_resheno'));
        if ($forgotten !== null && $callback->messageId !== null) {
            // spec: brief/memory.md#забывание — what stays is said where there is room for it, not in the pop-up
            $this->messenger->edit($callback->chatId, $callback->messageId, sprintf(t('service.memory_commands.forgotten_report'), $factId, $forgotten->wordings, $forgotten->copies));
        }
    }

    /** The owner decides any proposal but what is another person's own to decide; a member only one of their own memory. */
    private function mayDecide(IncomingCallback $callback, int $id): bool {
        $presser = $this->members->findByMessengerAccount($callback->messenger, $callback->userId);
        $memoryProposal = $this->store->proposal($id);
        if ($memoryProposal !== null && $memoryProposal->personal()) {
            $holder = $this->holder($memoryProposal);
            return $presser !== null && $holder !== null && ($presser->id === $holder->id || ($presser->isAgentOwner() && $holder->isAgentOwner()));
        }
        if ($presser !== null && $presser->isAgentOwner()) {
            return true;
        }
        return $presser !== null && $memoryProposal !== null && $this->memberOf($memoryProposal) === $presser->id;
    }

    /**
     * Drops the text of a forgotten fact from the cards that still show it.
     * @param list<array{string, string}> $cards
     */
    public function forgotten(Fact $fact, array $cards): void {
        // apart from the forgetting: everything about a person may be a hundred cards, and a messenger takes them one by one
        \Amp\async(function () use ($fact, $cards): void {
            foreach ($cards as [$chatId, $messageId]) {
                $this->messenger->edit($chatId, $messageId, sprintf(t('agent.memory_cards.pamyat_fakt_zabyt_vladeltsem'), $fact->id));
            }
        })->ignore();
    }

    /**
     * What the owner needs to decide: who asks, where the fact will be read, the text (old and new for a change), and
     * the reason marked as the agent's words — it may echo a page or a group member.
     */
    private function card(MemoryProposal $memoryProposal, bool $withOld = false): string {
        $what = match ($memoryProposal->kind) {
            MemoryProposal::ADD => t('agent.memory_cards.zapomnit_novyy_fakt'),
            MemoryProposal::CHANGE => sprintf(t('agent.memory_cards.izmenit_fakt'), (int) $memoryProposal->factId),
            MemoryProposal::END => sprintf(t('agent.memory_cards.otmetit_chto_fakt_bolshe_ne'), (int) $memoryProposal->factId),
            MemoryProposal::FORGET => sprintf(t('agent.memory_cards.zabyt_fakt_nasovsem'), (int) $memoryProposal->factId),
            MemoryProposal::MERGE => sprintf(t('agent.memory_cards.merge'), (int) $memoryProposal->factId, (int) $memoryProposal->mergeWith),
            MemoryProposal::PROFILE => t('agent.memory_cards.zamenit_profil_vladeltsa'),
            MemoryProposal::SUMMARY => t('agent.memory_cards.zamenit_svodku_tekuschih_del'),
            default => $memoryProposal->kind,
        };
        $text = SecretMasker::mask($memoryProposal->text);
        if ($withOld && $memoryProposal->kind === MemoryProposal::CHANGE && $memoryProposal->factId !== null) {
            $old = $this->store->fact($memoryProposal->factId)->text ?? '';
            $text = sprintf(t('agent.memory_cards.bylo_stanet'), SecretMasker::mask($old), $text);
        }
        // spec: brief/memory.md#слияние — both facts as they are now, and the one text that replaces them
        if ($memoryProposal->kind === MemoryProposal::MERGE) {
            $keep = (int) $memoryProposal->factId;
            $drop = (int) $memoryProposal->mergeWith;
            $text = sprintf(
                t('agent.memory_cards.merge_was'),
                $keep,
                SecretMasker::mask($this->store->fact($keep)->text ?? '—'),
                $drop,
                SecretMasker::mask($this->store->fact($drop)->text ?? '—'),
                $text,
            );
        }
        return sprintf(
            t('agent.memory_cards.pamyat_predlozhenie_predlozhil_gde_budet'),
            $memoryProposal->id,
            $what,
            $this->who($memoryProposal->memberId),
            $this->place($memoryProposal->scope),
            $text,
            SecretMasker::mask($memoryProposal->reason),
        ) . ($memoryProposal->aboutPerson ? "
" . t('agent.memory_cards.about_person') : '') . $this->origin($memoryProposal);
    }

    /** Where the fact came from and on how many days the person said it — for a new or a changed fact. */
    private function origin(MemoryProposal $memoryProposal): string {
        $lines = '';
        // spec: brief/memory.md#запись-сведения-о-людях-и-забывание — how an existing fact served in answers, before it is changed or forgotten
        if ($memoryProposal->factId !== null && in_array($memoryProposal->kind, [MemoryProposal::CHANGE, MemoryProposal::END, MemoryProposal::FORGET], true)) {
            $usage = $this->store->usage($memoryProposal->factId);
            $lines .= "\n" . sprintf(t('agent.memory_cards.usage'), $usage['recalled'], $usage['helpful'], $usage['unhelpful']);
        }
        if (!in_array($memoryProposal->kind, [MemoryProposal::ADD, MemoryProposal::CHANGE], true)) {
            return $lines;
        }
        if ($memoryProposal->provenance !== null && $memoryProposal->provenance !== '') {
            $lines .= "\n" . sprintf(t('agent.memory_cards.provenance'), t('memory.provenance.' . $memoryProposal->provenance));
        }
        $person = $this->memberOf($memoryProposal) ?? $this->members->agentOwner()?->id;
        if ($this->days === null || $person === null) {
            return $lines;
        }
        try {
            $days = ($this->days)($person, $memoryProposal->text);
        } catch (Throwable $e) {
            $this->logger->warning('Repeats of a memory proposal were not counted', ['proposal' => $memoryProposal->id, 'error' => $e::class]);
            return $lines;
        }
        $key = $days >= 2 ? 'agent.memory_cards.days_many' : ($days === 1 ? 'agent.memory_cards.days_one' : 'agent.memory_cards.days_none');
        return $lines . "\n" . sprintf(t($key), $days, \Mercurius\Memory\App\Corroboration::WINDOW_DAYS);
    }

    private function who(?int $memberId): string {
        if ($memberId === null) {
            return t('agent.memory_cards.agent');
        }
        $member = $this->members->find($memberId);
        if ($member === null) {
            return sprintf(t('agent.memory_cards.uchastnik'), $memberId);
        }
        return $member->isAgentOwner() ? t('agent.memory_cards.agent_v_razgovore_s_vami') : sprintf(t('agent.memory_cards.agent_v_razgovore_s'), $member->displayName ?? ('#' . $memberId));
    }

    private function place(string $scope): string {
        if ($scope === Audience::AGENT_OWNER) {
            return t('agent.memory_cards.vasha_pamyat_tolko_vam_v');
        }
        if (str_starts_with($scope, 'member:')) {
            $id = (int) substr($scope, strlen('member:'));
            $name = $this->members->find($id)->displayName ?? ('#' . $id);
            return sprintf(t('agent.memory_cards.lichnaya_pamyat_uchastnika'), $name);
        }
        $chat = explode(':', $scope, 3);
        return sprintf(t('agent.memory_cards.chat_vsem_ego_uchastnikam'), $chat[2] ?? $scope, $chat[1] ?? '');
    }
}
