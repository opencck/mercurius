<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use Closure;
use DateTimeImmutable;
use Mercurius\Messenger\Button;
use Mercurius\Messenger\CallbackHandler;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\ValidatedCall;
use OpenCCK\App\Agent\Trace\RunEvents;
use OpenCCK\App\Agent\Trace\NullRunEvents;
use OpenCCK\App\Service\AgentOwnerDirectory;
use OpenCCK\Domain\Agent\Approval;
use OpenCCK\Domain\Agent\ApprovalStatus;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\ApprovalRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Revolt\EventLoop;

use function Mercurius\I18n\t;

/**
 * Approvals in the owner's private chat (presses "ap:<id>:a|g|d") and the list of saved grants (/grants,
 * presses "pg:<id>:x" revoke one).
 *
 * Approvals in the owner's private chat: a card with the action shown in full (secrets masked), three buttons,
 * an atomic decision, then the card is edited and the run resumes. Silence past the timeout is a denial; so is a
 * text from the owner while the run waits, with that text as the reason.
 *
 * spec: brief/agent-loop.md#приостановленный-вызов-и-исход
 * ref: references/hermes-agent/plugins/platforms/telegram/adapter.py@e96221fa:L3844-L3861 (_send_exec_approval_prompt),
 *      L4347-L4389 (_handle_exec_approval_callback) — short id in the button, decide first then edit the card,
 *      "already decided" for a second press; the approval lives in the database here, not in process memory
 */
final class ApprovalService implements ApprovalGate, CallbackHandler, TakesOwnPresses {
    /** Refusals in a row after which exactly the same action is refused without asking the owner again. */
    public const REFUSALS = 3;
    /** Longer actions go to the owner as a file next to the card: you cannot approve what you cannot see. */
    private const CARD_LIMIT = 3000;
    /** Seconds of flood the card waits out before the action is refused. */
    private const FLOOD_WAIT = 30;

    /** @var (Closure(int): void)|null resumes a run after its approval is decided */
    private ?Closure $resume = null;

    /** @param positive-int $timeoutSeconds AGENT_APPROVAL_TIMEOUT */
    public function __construct(
        private readonly ApprovalRepository $approvals,
        private readonly MemberRepository $members,
        private readonly Messenger $messenger,
        private readonly AgentOwnerDirectory|string $agentOwnerChatId,
        private readonly int $timeoutSeconds,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly RunEvents $events = new NullRunEvents(),
    ) {}

    /** from this card of one tool in a run on, the card says an exact grant will not help */
    private const REPEATED = 3;
    private ?string $memberMessenger = null;
    private ?CardPlace $place = null;
    /** @var (Closure(Run): ?array{0: string, 1: string, 2: string})|null the messenger, the chat and the thread of a run */
    private ?Closure $runChat = null;

    /**
     * spec: brief/agent-loop.md#место-карточки — a card the person of the run decides stays next to the turn
     *
     * @param Closure(Run): ?array{0: string, 1: string, 2: string} $runChat the messenger, the chat and the thread of a run
     */
    public function usePlace(CardPlace $place, Closure $runChat): void {
        $this->place = $place;
        $this->runChat = $runChat;
    }

    /** Where the card of a run is or was, in words; null — no card, or the places are not told. */
    public function where(int $runId, ?string $callId = null): ?string {
        $approval = $callId === null ? $this->approvals->pendingForRun($runId) : $this->approvals->forCall($runId, $callId);
        $run = $this->runs?->find($runId);
        if ($this->place === null || $this->runChat === null || $approval === null || $approval->cardChatId === null || $run === null) {
            return null;
        }
        return $this->place->words($approval->cardChatId, (($this->runChat)($run) ?? [1 => ''])[1]);
    }
    /** a card in the app without an answer this long is repeated in a messenger, seconds */
    private const REMIND_AFTER = 180;
    /** @var (Closure(Approval): list<string>)|null */
    private ?Closure $remindIn = null;
    /** @var (Closure(string): string)|null */
    private ?Closure $placeOfCard = null;

    /**
     * spec: brief/agent-loop.md#напоминание-о-карточке
     *
     * @param Closure(Approval): list<string> $chats the private chats to repeat a card in; none — it is not repeated
     * @param Closure(string): string $place the chat of the card in words, for the person
     */
    public function useReminders(Closure $chats, Closure $place): void {
        $this->remindIn = $chats;
        $this->placeOfCard = $place;
    }

    private ?\OpenCCK\Domain\Repository\RunRepository $runs = null;

    /** The runs, to know the conversation a grant "for this conversation" lasts for and whether the run read outside data. */
    public function useRuns(\OpenCCK\Domain\Repository\RunRepository $runs): void {
        $this->runs = $runs;
    }

    private ?RunScopes $scopes = null;
    /** @var (Closure(int): string)|null the name of a project */
    private ?Closure $projectName = null;

    /**
     * spec: brief/agent-loop.md#все-в-проекте
     *
     * @param Closure(int): string $projectName
     */
    public function useScopes(RunScopes $scopes, Closure $projectName): void {
        $this->scopes = $scopes;
        $this->projectName = $projectName;
    }

    /**
     * The project whose whole work the card may allow: the owner of the agent works in it, decides for themselves, the run
     * read nothing from outside, and the action is one such a grant covers.
     */
    private function projectOffered(Run $run, Member $member, ?Member $decider, GrantKeys $keys, string $tool): ?int {
        if ($this->scopes === null || $decider !== null || !$member->isAgentOwner() || $run->outside !== null) {
            return null;
        }
        $scopes = $this->scopes->of($run);
        foreach ($scopes as $scope) {
            if (preg_match('~^project:(\d+)$~', $scope, $m) === 1 && in_array(GrantKeys::SCOPE . $scope, $keys->candidates($tool, $scopes), true)) {
                return (int) $m[1];
            }
        }
        return null;
    }

    /** @param Closure(int): void $resume */
    public function onDecision(Closure $resume): void {
        $this->resume = $resume;
    }

    public function request(Run $run, ValidatedCall $call, Member $member, ?Member $decider = null): void {
        // spec: brief/skills-mcp.md#ящики-участников-и-проектов — the card of a member's own thing goes to that member
        $chat = $decider === null ? AgentOwnerDirectory::chat($this->agentOwnerChatId) : $this->privateChat($decider);
        // spec: brief/agent-loop.md#место-карточки — the one who decides is the one who talks: the card is shown where they look
        $at = ($decider === null ? $member->isAgentOwner() : $decider->id === $member->id) && $this->runChat !== null ? ($this->runChat)($run) : null;
        $chat = ($at === null ? null : $this->place?->here($at[0], $at[1], $at[2], $member->id)) ?? $chat;
        $args = $call->args ?? [];
        // spec: brief/agent-loop.md#разрешения-навсегда — every action has a key: its own, else "any call of this tool"
        $keys = GrantKeys::of($call->tool, $args, $call->call->name);
        $key = $keys->exact;
        $label = SecretMasker::mask($call->tool instanceof GrantKeyed ? $call->tool->describe($args) : $call->call->name);
        $shown = SecretMasker::mask(json_encode(SecretMasker::maskArgs($args), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        $summary = $label . "\n" . $call->call->name . ' ' . $shown;
        // ref: references/hermes-agent/tools/approval.py@e96221fa:L64-L111 (denial circuit breaker) — after three refusals in
        //      a row the answer is a hard stop; here the owner is not asked a fourth time about exactly the same action
        $refusedBefore = $this->approvals->deniedInARow($member->id, $summary, new DateTimeImmutable('-1 day'));
        $approval = $this->approvals->create(
            $run->id,
            $call->call->id,
            $member->id,
            $call->call->name,
            $summary,
            $key,
            new DateTimeImmutable(sprintf('+%d seconds', $this->timeoutSeconds)),
        );
        if ($keys->wide !== null) {
            $this->approvals->setWideKey($approval->id, $keys->wide[0]);
        }
        if ($chat === null) {
            $decided = $this->approvals->decide($approval->id, ApprovalStatus::Denied, t('agent.approval_service.decider_unreachable'), null);
            if ($decided !== null) {
                // The run is still pausing in this fiber: it continues once the pause is saved.
                EventLoop::defer(fn() => $this->continue($decided));
            }
            return;
        }
        if ($refusedBefore >= self::REFUSALS) {
            $this->logger->notice('Action refused without a card: refused in a row before', ['approval' => $approval->id, 'run' => $run->id, 'tool' => $call->call->name]);
            $decided = $this->approvals->decide($approval->id, ApprovalStatus::Denied, sprintf(t('agent.approval_service.refused_in_a_row'), $refusedBefore), null);
            if ($decided !== null) {
                // The run is still pausing in this fiber: it continues once the pause is saved.
                EventLoop::defer(fn() => $this->continue($decided));
            }
            return;
        }

        $inFile = mb_strlen($shown) > self::CARD_LIMIT;
        // ref: references/hermes-agent/gateway/platforms/base.py@e96221fa:L2744-L2763 (send_exec_approval) — an action
        //      the owner could not read in full can only be refused
        $unreadable = $inFile && !$this->messenger->sendFile($chat, sprintf('approval-%d.json', $approval->id), $shown, t('agent.approval_service.deystvie_tselikom'))->success;
        $text = sprintf(
            t('agent.approval_service.podtverdite_deystvie_instrument_argument'),
            $label,
            $call->call->name,
            $unreadable ? t('agent.approval_service.pokazat_tselikom_ne_udalos_podtverdit') : ($inFile ? t('agent.approval_service.tselikom_v_fayle_vyshe') : $shown),
            $member->displayName ?? (t('agent.approval_service.uchastnik') . $member->id),
            (new DateTimeImmutable(sprintf('+%d seconds', $this->timeoutSeconds)))->setTimezone(new \DateTimeZone('UTC'))->format('H:i'),
        );
        if ($run->outside !== null) {
            // spec: brief/agent-loop.md#внешние-данные-не-тратят-разрешений — the owner sees why a grant was not used and what may have steered the agent
            $text .= sprintf(t('agent.approval_service.outside_note'), \OpenCCK\App\Service\MessageMeta::inline($run->outside));
        }
        // spec: brief/agent-loop.md#разрешения-навсегда — three terms: this once, this conversation, for good; the button
        //       "for good" names what it allows, and a wider grant of the tool stands next to it
        $rows = [];
        // spec: brief/internet.md#известные-голоса — this once or for good of this exact action, nothing wider
        $listing = $call->tool instanceof \OpenCCK\App\Agent\Tool\OffersListing ? $call->tool->listing($args) : null;
        if (!$unreadable && $listing !== null) {
            // spec: brief/models.md#модель-вне-списка — this once, or onto the list; after outside data the list is not touched
            $rows[] = [new Button(t('agent.grants.once'), sprintf('ap:%d:a', $approval->id))];
            if ($run->outside === null) {
                $rows[] = [new Button(mb_substr(sprintf(t('agent.approval_service.add_to_list'), $listing), 0, 60), sprintf('ap:%d:l', $approval->id))];
            }
        } elseif (!$unreadable && $call->tool instanceof \OpenCCK\App\Agent\Tool\ExactGrantOnly) {
            $text .= sprintf(t('agent.grants.card_key'), GrantKeys::label($key));
            $rows[] = [new Button(t('agent.grants.once'), sprintf('ap:%d:a', $approval->id))];
            $rows[] = [new Button(t('agent.grants.forever'), sprintf('ap:%d:g', $approval->id))];
        } elseif (!$unreadable) {
            $text .= sprintf(t('agent.grants.card_key'), GrantKeys::label($key));
            if ($run->outside !== null) {
                $text .= t('agent.grants.card_outside_risk');
            }
            $rows[] = [
                new Button(t('agent.grants.once'), sprintf('ap:%d:a', $approval->id)),
                new Button(t('agent.grants.session'), sprintf('ap:%d:s', $approval->id)),
            ];
            $rows[] = [new Button(t('agent.grants.forever'), sprintf('ap:%d:g', $approval->id))];
            if ($keys->wide !== null) {
                $rows[] = [new Button(mb_substr(sprintf(t('agent.grants.forever_wide'), $keys->wide[1]), 0, 60), sprintf('ap:%d:w', $approval->id))];
            }
            $project = $this->projectOffered($run, $member, $decider, $keys, $call->call->name);
            if ($project !== null) {
                $this->approvals->setScopeKey($approval->id, GrantKeys::SCOPE . 'project:' . $project);
                $name = $this->projectName === null ? '#' . $project : ($this->projectName)($project);
                $rows[] = [new Button(mb_substr(sprintf(t('agent.grants.forever_project'), $name), 0, 60), sprintf('ap:%d:p', $approval->id))];
                $text .= "\n" . t('agent.grants.card_project');
            }
            // the third exact card in a row says that an exact grant spares none of the next
            $asked = $this->approvals->askedInRun($run->id, $call->call->name);
            if ($asked >= self::REPEATED) {
                $text .= "\n" . sprintf(t('agent.grants.card_repeat'), $asked);
            }
        }
        $rows[] = [new Button(t('agent.approval_service.otkazat'), sprintf('ap:%d:d', $approval->id))];
        // spec: brief/agent-loop.md#запреты — "never" refuses and bans the action, the exact one or the wide one
        $never = [new Button(t('agent.bans.never'), sprintf('ap:%d:n', $approval->id))];
        if ($keys->wide !== null) {
            $never[] = new Button(mb_substr(sprintf(t('agent.bans.never_wide'), $keys->wide[1]), 0, 60), sprintf('ap:%d:m', $approval->id));
        }
        $rows[] = $never;
        // arguments may carry an address from outside data: no preview of it in the card
        $card = new OutgoingMessage($chat, $text, disableLinkPreview: true, buttons: $rows);
        $sent = $this->messenger->send($card);
        // The run streams into the same chat: a short flood is waited out before the action is refused.
        if (!$sent->success && $sent->errorKind === \Mercurius\Messenger\SendErrorKind::RateLimited && $sent->retryAfter !== null && $sent->retryAfter <= self::FLOOD_WAIT) {
            \Amp\delay((float) $sent->retryAfter);
            $sent = $this->messenger->send($card);
        }
        if ($sent->success && $sent->messageId !== null) {
            $this->approvals->setCard($approval->id, $chat, $sent->messageId);
            // spec: brief/agent-loop.md#напоминание-о-карточке — an action that did not fit the card is decided where it can be
            //       read in full: its reminder has no buttons
            if ($this->remindIn !== null && $this->timeoutSeconds > 2 * self::REMIND_AFTER) {
                $this->approvals->remindAt(
                    $approval->id,
                    new DateTimeImmutable(sprintf('+%d seconds', self::REMIND_AFTER)),
                    $inFile ? $label . "\n\n" . t('agent.approval_service.reminder_long') : $text,
                    $inFile ? [] : array_map(static fn(array $row): array => array_map(static fn(Button $b): array => [$b->text, $b->data], $row), $rows),
                );
            }
        } elseif (!$sent->success) {
            // ref: references/hermes-agent/tools/approval.py@e96221fa:L950 — a card nobody can see is a refusal now,
            //      not a wait for the timeout
            $this->logger->warning('Approval card was not delivered; refused', ['approval' => $approval->id, 'run' => $run->id]);
            $decided = $this->approvals->decide($approval->id, ApprovalStatus::Denied, t('agent.approval_service.kartochka_podtverzhdeniya_ne_doshla_do'), null);
            if ($decided !== null) {
                $this->closeCard($decided, t('agent.approval_service.kartochka_ne_doshla_otkaz'));
                // The run is still pausing in this fiber: it continues once the pause is saved.
                EventLoop::defer(fn() => $this->continue($decided));
            }
            return;
        }
        $this->logger->info('Approval requested', ['approval' => $approval->id, 'run' => $run->id, 'tool' => $call->call->name]);
    }

    /** Sends the active grants with a revoke button each; false when there are none. */
    /**
     * The channel where people have private chats: a card for a member goes there.
     *
     * spec: brief/skills-mcp.md#ящики-участников-и-проектов
     */
    public function useMemberCards(string $messengerName): void {
        $this->memberMessenger = $messengerName;
    }

    /** The private chat of a person; of a peer — its chat of the app, once it calls the methods of the app (it has no other). */
    private function privateChat(Member $decider): ?string {
        // spec: brief/network.md#управление-по-a2a — a peer decides its cards as a person does: the card comes to it as an event
        if ($decider->isAgent()) {
            $ws = \Mercurius\Messenger\Websocket\WebsocketMessenger::NAME;
            return \OpenCCK\App\Service\HomeMessenger::chatOf($ws, $this->members->externalId($decider->id, $ws));
        }
        if ($this->memberMessenger === null) {
            return null;
        }
        return \OpenCCK\App\Service\HomeMessenger::chatOf($this->memberMessenger, $this->members->externalId($decider->id, $this->memberMessenger));
    }

    /**
     * A press on a card that was sent to a member, in the private chat it was sent to: theirs to make.
     *
     * spec: brief/skills-mcp.md#ящики-участников-и-проектов — the owner of a mailbox confirms what is sent from it
     */
    public function ownPress(IncomingCallback $callback): bool {
        if (preg_match('/^ap:(\d+):[asgwdnmlp]$/', $callback->data, $match) !== 1) {
            return false;
        }
        if (!\OpenCCK\App\Service\HomeMessenger::isPrivateChatOf($callback->messenger, $callback->chatId, $callback->userId)) {
            // spec: brief/agent-loop.md#место-карточки — a chat of the app its person reads alone is theirs as well
            $presser = $this->members->findByMessengerAccount($callback->messenger, $callback->userId);
            if ($presser === null || $this->place?->alone($callback->messenger, $callback->chatId, $presser->id) !== true) {
                return false;
            }
        }
        $approval = $this->approvals->find((int) $match[1]);
        if ($approval === null || $approval->cardChatId === null) {
            return false;
        }
        // spec: brief/agent-loop.md#напоминание-о-карточке — the reminder went to the private chat of the same person
        return $approval->cardChatId === $callback->chatId || in_array($callback->chatId, array_column($this->approvals->reminders($approval->id), 0), true);
    }

    /**
     * The list of saved grants: the summary, or the part the argument names; false when there are no grants.
     *
     * spec: brief/agent-loop.md#список-разрешений
     */
    public function showGrants(string $chatId, ?string $replyTo, string $argument = '', ?string $threadId = null): bool {
        $bans = count($this->approvals->bans());
        if ($this->approvals->grants() === []) {
            if ($bans === 0) {
                return false;
            }
            $this->messenger->send(new OutgoingMessage($chatId, sprintf(t('agent.bans.in_list'), $bans), $replyTo, threadId: $threadId));
            return true;
        }
        $selector = GrantList::selectorOf($argument);
        [$text, $rows] = $selector === null ? [t('agent.grants.list_usage'), []] : $this->list()->view($selector);
        // spec: brief/agent-loop.md#запреты — the list of grants names the bans; they are seen and lifted by /deny
        if ($selector === '' && $bans > 0) {
            $text .= "\n\n" . sprintf(t('agent.bans.in_list'), $bans);
        }
        $this->messenger->send(new OutgoingMessage($chatId, $text, $replyTo, threadId: $threadId, disableLinkPreview: true, buttons: $rows));
        return true;
    }

    private function list(): GrantList {
        return new GrantList($this->approvals, $this->members);
    }

    public function handleCallback(IncomingCallback $callback): void {
        if (str_starts_with($callback->data, 'pg:')) {
            // spec: brief/agent-loop.md#список-разрешений — every press redraws the same message
            $pressed = $this->list()->press($callback->data);
            if ($pressed === null) {
                $this->messenger->answerCallback($callback->callbackId);
                return;
            }
            [$answer, [$text, $rows]] = $pressed;
            $this->messenger->answerCallback($callback->callbackId, $answer === '' ? null : $answer);
            if ($answer !== '') {
                $this->logger->info('Grants changed from the list', ['press' => preg_replace('~^(pg:\w+):.*$~', '$1', $callback->data)]);
            }
            if ($callback->messageId !== null) {
                $this->messenger->edit($callback->chatId, $callback->messageId, $text, buttons: $rows);
            }
            return;
        }
        if (preg_match('/^gn:(\d+):([jad])$/', $callback->data, $needs) === 1) {
            $this->decideNeeds($callback, (int) $needs[1], $needs[2]);
            return;
        }
        if (preg_match('/^ap:(\d+):([asgwdnmlp])$/', $callback->data, $match) !== 1) {
            $this->messenger->answerCallback($callback->callbackId);
            return;
        }
        $id = (int) $match[1];
        $approval = $this->approvals->find($id);
        $refused = in_array($match[2], ['d', 'n', 'm'], true);
        $person = $this->members->findByMessengerAccount($callback->messenger, $callback->userId);
        $presser = $person?->id;
        // spec: brief/agent-loop.md#все-в-проекте — for the one who works there and saw it on the card, as the run is now
        if ($match[2] === 'p' && ($approval === null || $approval->scopeKey === null || $person?->isAgentOwner() !== true || $presser !== $approval->memberId || $this->runs?->find($approval->runId)?->outside !== null)) {
            $this->messenger->answerCallback($callback->callbackId);
            return;
        }
        // the list is the owner's: a press on a button the card did not offer changes nothing
        if ($match[2] === 'l' && ($approval === null || $person?->isAgentOwner() !== true || !str_starts_with($approval->grantKey ?? '', GrantKeys::OFF_LIST) || $this->runs?->find($approval->runId)?->outside !== null)) {
            $this->messenger->answerCallback($callback->callbackId);
            return;
        }
        $decided = $approval === null ? null : $this->approvals->decide(
            $id,
            $refused ? ApprovalStatus::Denied : ApprovalStatus::Approved,
            $match[2] === 'd' ? t('agent.approval_service.otkazano_vladeltsem') : ($refused ? t('agent.bans.refused_by_owner') : null),
            $presser,
        );
        if ($decided === null) {
            $this->messenger->answerCallback($callback->callbackId, t('agent.approval_service.uzhe_resheno'));
            return;
        }
        if ($match[2] === 'n' || $match[2] === 'm') {
            // spec: brief/agent-loop.md#запреты — a ban of the member who asked, as a grant from a card would be;
            //       it is lifted from the list, not from a card
            $key = $match[2] === 'm' ? ($decided->wideKey ?? $decided->grantKey) : $decided->grantKey;
            if ($key !== null) {
                $words = $key === $decided->grantKey ? mb_substr(explode("\n", $decided->summary, 2)[0], 0, 200) : null;
                $this->approvals->addBan($decided->memberId, '', $key, $words === '' ? null : $words, $presser);
                $this->logger->info('Ban saved from a card', ['key' => $key]);
            }
            $this->messenger->answerCallback($callback->callbackId, t('agent.bans.saved_short'));
            $this->closeCard($decided, sprintf(t('agent.bans.saved'), GrantKeys::label($key ?? '')));
            $this->continue($decided);
            return;
        }
        // spec: brief/agent-loop.md#разрешения-навсегда — a grant given on a card of a run that read outside data applies
        //       after outside data too: the owner saw the warning on that card
        $run = $this->runs?->find($decided->runId);
        $outside = $run?->outside !== null;
        if ($match[2] === 'l') {
            $this->approvals->setChoice($decided->id, \OpenCCK\App\Agent\Tool\OffersListing::LISTED);
        }
        $saved = match ($match[2]) {
            'g' => $decided->grantKey,
            'w' => $decided->wideKey ?? $decided->grantKey,
            'p' => $decided->scopeKey,
            's' => $run === null ? null : $decided->grantKey,
            default => null,
        };
        if ($saved !== null) {
            // spec: brief/agent-loop.md#список-разрешений — the exact grant keeps what it allows in words, for the list
            $words = $saved === $decided->grantKey ? mb_substr(explode("\n", $decided->summary, 2)[0], 0, 200) : null;
            $this->approvals->addGrant($decided->memberId, $saved, $match[2] === 's' ? $run?->conversationId : null, $outside, $words === '' ? null : $words);
            $this->logger->info('Grant saved', ['key' => $saved, 'term' => $match[2], 'outside' => $outside]);
        }
        $this->messenger->answerCallback($callback->callbackId, match ($match[2]) {
            'a', 'l' => t('agent.approval_service.razresheno'),
            's' => t('agent.grants.saved_session_short'),
            'g', 'w', 'p' => t('agent.approval_service.razresheno_i_zapomneno'),
            default => t('agent.approval_service.otkazano'),
        });
        $this->closeCard($decided, match (true) {
            $match[2] === 'd' => t('agent.approval_service.otkazano_vladeltsem'),
            $match[2] === 'l' => t('agent.approval_service.allowed_and_listed'),
            $saved === null => t('agent.approval_service.razresheno_vladeltsem'),
            $match[2] === 's' => sprintf(t('agent.grants.saved_session'), GrantKeys::label($saved)),
            default => sprintf(t('agent.approval_service.razresheno_vladeltsem_i_zapomneno'), GrantKeys::label($saved)) . ($outside ? t('agent.grants.saved_outside') : ''),
        });
        $this->continue($decided);
    }

    /**
     * Denies what the run waits for without resuming it: the owner wrote instead of pressing (their words are the
     * reason), stopped the run, or the run failed. The card gets the outcome.
     */
    /** @param int|null $decidedBy the person who refused (the owner wrote instead of pressing); null — not a person's refusal */
    public function denyPending(int $runId, string $reason, string $outcome, ?int $decidedBy = null): bool {
        $pending = $this->approvals->pendingForRun($runId);
        $decided = $pending === null ? null : $this->approvals->decide($pending->id, ApprovalStatus::Denied, $reason, $decidedBy);
        if ($decided === null) {
            return false;
        }
        $this->closeCard($decided, $outcome);
        return true;
    }

    /**
     * The status message a run waits in, kept with its request: after a restart the run goes on in it too.
     *
     * spec: brief/agent-loop.md#приостановленный-вызов-и-исход
     */
    public function keepStatus(int $runId, string $messageId): void {
        $last = $this->approvals->lastOfRun($runId);
        if ($last !== null) {
            $this->approvals->setStatusMessage($last->id, $messageId);
        }
    }

    /** @return array{status: ?string, card: ?string} the status message the run waited in, and the chat of its card */
    public function waitedIn(int $runId): array {
        $last = $this->approvals->lastOfRun($runId);
        return ['status' => $last?->statusMessageId, 'card' => $last?->cardChatId];
    }

    /** Whether the run still waits for a decision; false once it was decided, or when it was never asked. */
    public function isPending(int $runId): bool {
        return $this->approvals->pendingForRun($runId) !== null;
    }

    /** Closes approvals nobody answered in time. */
    public function expireDue(): void {
        foreach ($this->approvals->due(new DateTimeImmutable()) as $approval) {
            $decided = $this->approvals->decide($approval->id, ApprovalStatus::Expired, null, null);
            if ($decided !== null) {
                $this->closeCard($decided, t('agent.approval_service.vremya_vyshlo_molchanie_ne_soglasie'));
                $this->continue($decided);
            }
        }
    }

    /**
     * Repeats, once, the cards nobody answered in the client app.
     *
     * spec: brief/agent-loop.md#напоминание-о-карточке
     */
    public function remindDue(?DateTimeImmutable $now = null): void {
        [$chats, $place] = [$this->remindIn, $this->placeOfCard];
        if ($chats === null || $place === null) {
            return;
        }
        foreach ($this->approvals->takeReminders($now ?? new DateTimeImmutable()) as [$approval, $said, $buttons]) {
            $rows = array_map(static fn(array $row): array => array_map(static fn(array $b): Button => new Button($b[0], $b[1]), $row), $buttons);
            foreach ($chats($approval) as $chat) {
                $text = sprintf(t('agent.approval_service.reminder'), $place($approval->cardChatId ?? ''), $said);
                $sent = $this->messenger->send(new OutgoingMessage($chat, $text, disableLinkPreview: true, buttons: $rows));
                if (!$sent->success || $sent->messageId === null) {
                    $this->logger->notice('The reminder of a card was not delivered', ['approval' => $approval->id, 'kind' => $sent->errorKind?->value]);
                    continue;
                }
                $this->approvals->addReminder($approval->id, $chat, $sent->messageId);
                $this->logger->info('A card was repeated in a messenger', ['approval' => $approval->id, 'run' => $approval->runId]);
            }
            // decided while the reminder was on its way: it must not keep its buttons
            $current = $this->approvals->find($approval->id);
            if ($current !== null && $current->status !== ApprovalStatus::Pending) {
                $this->closeReminders($current, t('agent.approval_service.uzhe_resheno'));
            }
        }
    }

    private function closeReminders(Approval $approval, string $outcome): void {
        foreach ($this->approvals->reminders($approval->id) as [$chat, $message]) {
            $this->messenger->edit($chat, $message, sprintf(t('agent.approval_service.deystvie'), $approval->summary, $outcome));
        }
    }

    private function closeCard(Approval $approval, string $outcome): void {
        // spec: brief/operations.md#шаги-и-хранение — the approval step lasts from the card to the decision
        $waited = $approval->createdAt === null ? 0.0 : max(0.0, microtime(true) - (float) $approval->createdAt->format('U.u'));
        $this->events->approvalDecided($approval->runId, $approval->tool, $approval->status->value, $waited);
        if ($approval->cardChatId === null || $approval->cardMessageId === null) {
            return;
        }
        $chat = $approval->cardChatId;
        $message = $approval->cardMessageId;
        $text = sprintf(t('agent.approval_service.deystvie'), $approval->summary, $outcome);
        $shown = $this->messenger->edit($chat, $message, $text);
        if (!$shown->success && $shown->errorKind === \Mercurius\Messenger\SendErrorKind::RateLimited && $shown->retryAfter !== null) {
            if ($shown->retryAfter > self::FLOOD_WAIT) {
                $this->logger->warning('The outcome did not reach its card: a long flood', ['approval' => $approval->id, 'seconds' => $shown->retryAfter]);
            } else {
                // once more, and the press does not wait for it
                EventLoop::unreference(EventLoop::delay((float) $shown->retryAfter, function () use ($chat, $message, $text): void {
                    $this->messenger->edit($chat, $message, $text);
                }));
            }
        }
        $this->closeReminders($approval, $outcome);
    }

    /**
     * The grants a run with nobody to ask lacked, as one card: allow these to the scope, allow the scope everything, or
     * refuse. The card is sent once per list; a list that grew after its card gets a new card, and the old one loses its
     * buttons. The card keeps how many items it showed, so its button gives no more than the owner read.
     *
     * spec: brief/scheduler.md#разрешения-задания
     */
    public function askNeeds(string $scope, string $title): void {
        $needs = $this->approvals->needs($scope);
        $chat = AgentOwnerDirectory::chat($this->agentOwnerChatId);
        if ($needs === null || $needs->items === [] || ($needs->cardMessageId !== null && count($needs->items) <= $needs->shown)) {
            return;
        }
        // only whole lines: a line cut by the limit would be granted unread
        $lines = [];
        $length = 0;
        foreach ($needs->items as $item) {
            $line = sprintf('• %s — %s', GrantKeys::label($item['key']), $item['label']);
            if ($lines !== [] && $length + mb_strlen($line) + 1 > self::CARD_LIMIT) {
                break;
            }
            $lines[] = mb_substr($line, 0, self::CARD_LIMIT);
            $length += mb_strlen($line) + 1;
        }
        $more = count($needs->items) - count($lines);
        $sent = $this->messenger->send(new OutgoingMessage(
            $chat,
            sprintf(t('agent.grants.needs_card'), $title, implode("\n", $lines)) . ($more > 0 ? "\n\n" . sprintf(t('agent.grants.needs_more'), $more) : ''),
            disableLinkPreview: true,
            buttons: [
                [new Button(t('agent.grants.needs_these'), sprintf('gn:%d:j', $needs->id))],
                [new Button(t('agent.grants.needs_all'), sprintf('gn:%d:a', $needs->id))],
                [new Button(t('agent.approval_service.otkazat'), sprintf('gn:%d:d', $needs->id))],
            ],
        ));
        if (!$sent->success || $sent->messageId === null) {
            return;
        }
        if ($needs->cardChatId !== null && $needs->cardMessageId !== null) {
            $this->messenger->edit($needs->cardChatId, $needs->cardMessageId, t('agent.grants.needs_replaced'), buttons: []);
        }
        $this->approvals->setNeedsCard($needs->id, $chat, $sent->messageId, count($lines));
    }

    private function decideNeeds(IncomingCallback $callback, int $id, string $choice): void {
        $decided = $this->approvals->closeNeeds($id, $choice === 'd' ? 'denied' : 'granted');
        if ($decided === null) {
            $this->messenger->answerCallback($callback->callbackId, t('agent.approval_service.uzhe_resheno'));
            return;
        }
        // what joined the list after the card went was not read by the owner: it is not given by this press
        $shown = array_slice($decided->items, 0, $decided->shown);
        $unread = array_slice($decided->items, $decided->shown);
        // the grants of a scope are given for that scope and apply after outside data too: a job reads outside data by its nature
        if ($choice === 'a') {
            $this->approvals->addGrant($decided->memberId, GrantKeys::SCOPE . $decided->scope, null, true);
        } elseif ($choice === 'j') {
            foreach ($shown as $item) {
                $this->approvals->addGrant($decided->memberId, $decided->scope . '|' . $item['key'], null, true, sprintf('%s: %s', $decided->scope, $item['label']));
            }
            // the rest waits for a card of its own, sent after the next run of the scope
            foreach ($unread as $item) {
                $this->approvals->noteNeed($decided->scope, $decided->memberId, $item['key'], $item['label']);
            }
        }
        $outcome = match ($choice) {
            'a' => sprintf(t('agent.grants.needs_all_done'), $decided->scope),
            'j' => sprintf(t('agent.grants.needs_these_done'), count($shown), $decided->scope) . ($unread === [] ? '' : ' ' . sprintf(t('agent.grants.needs_unread'), count($unread))),
            default => t('agent.approval_service.otkazano_vladeltsem'),
        };
        $this->messenger->answerCallback($callback->callbackId, $choice === 'd' ? t('agent.approval_service.otkazano') : t('agent.approval_service.razresheno_i_zapomneno'));
        if ($decided->cardChatId !== null && $decided->cardMessageId !== null) {
            $this->messenger->edit($decided->cardChatId, $decided->cardMessageId, $outcome, buttons: []);
        }
        $this->logger->info('Lacking grants decided', ['scope' => $decided->scope, 'choice' => $choice, 'items' => count($shown), 'unread' => count($unread)]);
    }

    /**
     * "/grants allow <job N | project N | server имя | tool имя> [outside]" — a grant for a scope as a whole, by the
     * owner's own command; "outside" — it applies after outside data too.
     *
     * spec: brief/agent-loop.md#разрешения-навсегда
     */
    public function allow(Member $agentOwner, string $argument): string {
        $parts = preg_split('~\s+~', trim($argument)) ?: [];
        $outside = strtolower((string) end($parts)) === 'outside';
        if ($outside) {
            array_pop($parts);
        }
        $kind = strtolower($parts[0] ?? '');
        $name = trim(implode(' ', array_slice($parts, 1)));
        $key = match (true) {
            $name === '' => null,
            in_array($kind, ['job', 'project'], true) && ctype_digit($name) => GrantKeys::SCOPE . sprintf('%s:%d', $kind, (int) $name),
            $kind === 'server' => 'ssh-any:' . mb_strtolower($name),
            $kind === 'tool' && preg_match('~^[a-z0-9_]+$~', $name) === 1 => GrantKeys::any($name),
            default => null,
        };
        if ($key === null) {
            return t('agent.grants.allow_usage');
        }
        $this->approvals->addGrant($agentOwner->id, $key, null, $outside);
        $this->logger->info('Grant saved by command', ['key' => $key, 'outside' => $outside]);
        return sprintf(t('agent.grants.allowed'), GrantKeys::label($key)) . ($outside ? t('agent.grants.saved_outside') : '');
    }

    /**
     * After a run of a scope with nobody to ask: a scope that goes on gets the card of what it lacked; a scope that
     * ended (a one-off job that ran) loses its grants and its list — there is nothing left to allow it.
     *
     * spec: brief/scheduler.md#разрешения-задания
     */
    public function afterRun(bool $ended, string $scope, string $title): void {
        if (!$ended) {
            $this->askNeeds($scope, $title);
            return;
        }
        $this->forgetArea($scope);
    }

    /**
     * The grants of a job end with the job, and so does the list of what it lacked: its card loses the buttons.
     *
     * spec: brief/scheduler.md#разрешения-задания
     */
    public function forgetArea(string $scope): int {
        $needs = $this->approvals->needs($scope);
        if ($needs !== null && $this->approvals->closeNeeds($needs->id, 'denied') !== null && $needs->cardChatId !== null && $needs->cardMessageId !== null) {
            $this->messenger->edit($needs->cardChatId, $needs->cardMessageId, t('agent.grants.needs_gone'), buttons: []);
        }
        return $this->approvals->revokeGrants($scope . '|') + $this->approvals->revokeGrants(GrantKeys::SCOPE . $scope);
    }

    private function continue(Approval $approval): void {
        if ($this->resume !== null) {
            ($this->resume)($approval->runId);
        }
    }
}
