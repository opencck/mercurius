<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Mercurius\Messenger\Button;
use Mercurius\Messenger\CallbackHandler;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\IncomingMembership;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\MembershipHandler;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\RightsMessenger;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Group\Group;
use OpenCCK\Domain\Repository\GroupRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use Psr\Log\LoggerInterface;

use function Mercurius\I18n\t;

/**
 * Work in group chats. A new group waits for the owner's card (by mention, freely, or leave); until then the bot is
 * silent, after a refusal it leaves. In an approved group the agent answers a mention, a reply to its message or
 * /command@bot — or, in the free mode, decides itself and may stay silent ([SILENT]). Other messages are kept as the
 * recent talk of the group and given to the next run as data. Visitors are not answered; other bots are not seen.
 *
 * spec: brief/channels.md#одобрение-группы-и-права-бота — approved by the owner
 * ref: references/hermes-agent/plugins/platforms/telegram/adapter.py@e96221fa:L5760-L5800 (_should_process_message) —
 *      mention, reply to the bot and a command addressed to it; L5183-L5187, L5550-L5570 — unmentioned talk observed
 *      without running the agent; gateway/response_filters.py@e96221fa:L242-L256 — silence allowed in a free chat.
 *      Here a group must be approved by the owner first, and the observed talk is kept in memory for the next run.
 */
final class GroupGate implements CallbackHandler, MembershipHandler {
    public const SILENT = '[SILENT]';

    /** lines older than this do not go into a run; who spoke within this counts as a member of the chat for the rights of a run there */
    public const ACTIVE_SECONDS = 86400;
    private readonly \OpenCCK\Domain\Repository\GroupTalkRepository $talk;
    /** @var array<string, true> groups left in this process */
    private array $left = [];
    /** @var array<string, string> chat id => the day its owner was warned about the daily limit */
    private array $limitWarned = [];

    private ?BotLoopGuard $bots = null;
    private ?\OpenCCK\Domain\Repository\GroupIgnoreRepository $ignores = null;

    /** spec: brief/channels.md#боты-в-группе-и-кого-не-слушать — messages of other bots come, and the guard keeps two bots from talking without end */
    public function useBots(BotLoopGuard $bots): void {
        $this->bots = $bots;
    }

    /** The bot's name learned later: Telegram was out of reach at start, mentions in groups are seen from now on. */
    public function knowBotName(string $username): void {
        if ($username !== '') {
            $this->botUsername = $username;
        }
    }

    /** @var array<string, string> channel => how a mention of the bot looks in its text (`<@U…>` in Slack) */
    private array $mentions = [];

    /**
     * spec: brief/channels.md#slack-каналы-и-треды — a channel of Slack is a group: the bot is addressed by its mention
     */
    /** @var array<string, string> channel => the bot's own id there (the bot of Telegram is botId) */
    private array $botIds = [];

    /** spec: brief/channels.md#slack-каналы-и-треды — a thread the bot started or answered in is addressed to it */
    public function knowBot(string $messenger, string $id): void {
        $this->botIds[$messenger] = $id;
    }

    public function knowMention(string $messenger, string $mention): void {
        if ($mention !== '') {
            $this->mentions[$messenger] = $mention;
        }
    }

    /** @var (\Closure(IncomingMessage): bool)|null chats where every message is addressed to the agent */
    private ?\Closure $addressedAlways = null;

    /**
     * Chats where every message is addressed to the agent, whatever the mode of the group: a shared app chat is made
     * for work with the agent, unless it answers on mention only.
     *
     * spec: brief/client-app.md#чаты-клиентского-приложения
     *
     * @param \Closure(IncomingMessage): bool $always
     */
    public function addressedAlways(\Closure $always): void {
        $this->addressedAlways = $always;
    }

    private ?\OpenCCK\App\Peer\PlaceFeed $feed = null;

    /** spec: brief/network.md#чтение-мест-агентами — every message of an approved group goes to the feed of its place */
    public function useFeed(\OpenCCK\App\Peer\PlaceFeed $feed): void {
        $this->feed = $feed;
    }

    /** spec: brief/channels.md#боты-в-группе-и-кого-не-слушать — bots and visitors the members of a group asked not to hear */
    public function useIgnores(\OpenCCK\Domain\Repository\GroupIgnoreRepository $ignores): void {
        $this->ignores = $ignores;
    }

    public function __construct(
        private readonly GroupRepository $groups,
        private readonly MemberRepository $members,
        private readonly Messenger $messenger,
        private readonly AgentOwnerDirectory|string $agentOwnerChatId,
        private readonly string $botId,
        private ?string $botUsername,
        private readonly LoggerInterface $logger,
        /** forum topics as projects; null — topics are just threads */
        private readonly ?ForumTopics $forum = null,
        private readonly ?\OpenCCK\Domain\Repository\RunMessageRepository $runMessages = null,
        /** records visitors of approved groups as visitors and shows them to the owner */
        private readonly ?VisitorService $visitors = null,
        /** the observed talk by chat and topic; null — in the memory of the process */
        ?\OpenCCK\Domain\Repository\GroupTalkRepository $talk = null,
        /** @var (\Closure(string, string): int)|null tokens the chat's runs spent today; null — not counted */
        private readonly ?\Closure $spentToday = null,
        /** in the free mode the agent joins in by itself until the chat spends this many tokens a day; 0 — no limit */
        private readonly int $freeDailyTokens = 0,
    ) {
        $this->talk = $talk ?? new \OpenCCK\Infrastructure\Repository\InMemoryGroupTalkRepository();
    }

    /**
     * What to do with a group message: null — nothing (silent); otherwise who speaks and the message for the agent.
     *
     * @return array{Member, IncomingMessage, bool, string, string, bool}|null the sender, the message for the agent, whether it may
     *         stay silent, the sender's own words (facts of memory are looked up by them), the text of the message
     *         without its header, whether the agent was addressed by the message itself
     */
    public function route(IncomingMessage $message): ?array {
        // spec: brief/channels.md#форум-темы--проекты — the channel says with every message whether the group has topics
        $forum = $message->isForum;
        // spec: brief/channels.md#как-сделано-группы — a group turned into a supergroup is the same group under a new number
        if ($message->moved !== null) {
            $this->moved($message->messenger, $message->moved->from, $message->moved->to);
            return null;
        }
        $group = $this->groups->find($message->messenger, $message->chatId);
        if ($group === null) {
            $title = self::title($message);
            if ($this->groups->create($message->messenger, $message->chatId, $title)) {
                $this->groups->setForum($message->messenger, $message->chatId, $forum);
                $this->card($message->messenger, $message->chatId, $title);
            }
            return null;
        }
        // the name the chat shows now: a group renamed, or a channel whose name was not known before
        if ($message->chatTitle !== null && $message->chatTitle !== '' && $message->chatTitle !== $group->title) {
            $this->groups->setTitle($message->messenger, $message->chatId, self::title($message));
        }
        if ($group->status === Group::REFUSED) {
            if (!isset($this->left[$group->chatId])) {
                $this->left[$group->chatId] = true;
                $this->messenger->leave($group->chatId);
            }
            return null;
        }
        if ($forum !== $group->forum) {
            $this->groups->setForum($message->messenger, $message->chatId, $forum);
        }
        if ($message->topicOpened !== null) {
            $this->topicOpened($message, $message->topicOpened);
            return null;
        }
        // spec: brief/channels.md#боты-в-группе-и-кого-не-слушать — a bot or a visitor the members named is not heard, not even in the talk
        if ($this->ignores?->ignored($message->messenger, $message->chatId, $message->userId, $message->userName) === true) {
            return null;
        }
        // spec: brief/network.md#чтение-мест-агентами — the feed keeps what the group says, asked or not
        $this->feed?->heard($message);
        $sender = ($message->displayName ?? $message->userName ?? $message->userId);
        // spec: brief/channels.md#разговор-группы — the talk of a topic is its own and survives a restart
        // spec: brief/channels.md#slack-каналы-и-треды — a message that opens its own thread (a top-level message of a Slack
        //      channel) is the main line of the channel for the talk: it hears what was said there and is heard by the next
        //      one; its conversation is still its thread
        // ref: references/hermes-agent/plugins/platforms/slack/adapter.py@e96221fa:L4392-L4455 (_hydrate_thread_context) —
        //      hermes brings in the history of a thread only; the main line of the channel is ours
        $thread = $message->threadId === $message->messageId ? '' : MessageMeta::topicKey($message);
        $this->remember($message->messenger, $message->chatId, $thread, $message->userId, sprintf('#%s %s%s: %s', $message->messageId, $sender, $message->threadId === null ? '' : t('service.group_gate.tema') . $message->threadId . ')', ($message->forwarded ? '[' . t('service.group_gate.forwarded') . ($message->forwardedFrom === null ? '' : sprintf(t('service.message_meta.forwarded_from'), MessageMeta::inline($message->forwardedFrom, 64))) . '] ' : '') . mb_substr(MessageMeta::content($message), 0, 500)), $message->forwarded || $message->fromBot);
        if ($group->status !== Group::APPROVED) {
            return null;
        }
        if ($this->visitors !== null && $this->members->findByMessengerAccount($message->messenger, $message->userId) === null) {
            // spec: brief/channels.md#посетители-и-авторы — the owner can give a group member rights before they write to the bot
            $this->visitors->admit($message, $group->title, $message->chatId);
            return null;
        }
        if ($this->commandToAnother(ltrim($message->text))) {
            return null;
        }
        $exchange = $message->chatId . "\0" . MessageMeta::topicKey($message);
        $addressed = $this->addressed($message) || $this->follows($message, $exchange);
        if ($addressed && !$message->forwarded && !$message->fromBot) {
            $this->called($exchange, $message->userId);
        }
        if (!$message->fromBot) {
            $this->bots?->human($exchange);
        } elseif (!$addressed) {
            // ref: references/hermes-agent/website/docs/user-guide/messaging/telegram.md@e96221fa:L753 — a bot must
            //      address the agent even in a free group (bots_require_mention)
            return null;
        } elseif ($this->bots === null || !$this->bots->admit($exchange, $message->userId, $message->text)) {
            $this->logger->notice('A bot message is not answered: the exchange of bots is long enough', ['chat' => $message->chatId, 'bot' => $message->userId]);
            return null;
        }
        $member = $this->members->findByMessengerAccount($message->messenger, $message->userId);
        $heard = $addressed || $this->byRun($message, $member);
        if (!$heard && $group->mode !== Group::FREE) {
            return null;
        }
        // spec: brief/channels.md#расход-свободного-режима — over its daily tokens a free group gets answers only when it asks; the owner pays for the
        //      agent, so their words are answered past the limit
        if (!$heard && $member?->isAgentOwner() !== true && $this->overDailyTokens($message, $group)) {
            return null;
        }
        if ($member === null || $member->status !== MemberStatus::Active) {
            return null;
        }
        $mention = $this->mentions[$message->messenger] ?? null;
        $text = $mention === null ? $this->strip(trim($message->text)) : trim(str_replace($mention, '', $message->text), " \t\n,:");
        // a file without words still reaches a free group's agent: it takes part in everything there
        // (a message not addressed to the agent is here only in the free mode)
        if ($text === '' && !$heard && $message->attachments === []) {
            return null;
        }
        // spec: brief/memory.md#как-сделано-области-и-факты — the sender's own words: without the name of the group, the
        //       message answered and the talk of the others, which the agent is told below; a forwarded text is not theirs
        // ref: references/hermes-agent/plugins/platforms/telegram/adapter.py@e96221fa:L5183-L5187
        //      (_telegram_observe_unmentioned_group_messages) — hermes keeps as observed context only the messages it
        //      skipped; here every line is kept (the rights of a run count who spoke) and the answered ones are marked
        $this->talk->turn($message->messenger, $message->chatId, $thread, $message->userId, MessageMeta::topicKey($message));
        $own = MessageMeta::forwarded($message) ? '' : $text;
        // a sticker or a voice reply to the agent: it is told what came instead of an empty message
        $text = $text === '' ? MessageMeta::content($message) : $text;
        $meta = array_filter([MessageMeta::topic($message), MessageMeta::reply($message, $this->botId, $this->runOfReply($message)), MessageMeta::forward($message)]);
        // ref: references/hermes-agent/gateway/session.py@e96221fa:L296-L307 (neutralize_untrusted_inline_text) — a name or a
        //      title is one short line: a line break could pose as a new section of the prompt
        $prefix = sprintf(t('service.group_gate.gruppa_pishet_eto_soobschenie'), MessageMeta::inline($group->title), MessageMeta::inline($sender), $message->messageId, $meta === [] ? '' : '; ' . implode('; ', $meta));
        $prefix .= $group->mode === Group::FREE && !$heard
            ? t('service.group_gate.tebya_ne_zvali_otvet_tolko') . self::SILENT . '.]'
            : ']';
        // spec: brief/internet.md#приём — in a group files come when the message is addressed to the agent, and always in
        //      the free mode, where the agent takes part in everything (only such messages reach this point)
        return [$member, MessageCopy::withText($message, $prefix . "\n\n" . $text, false), $group->mode === Group::FREE && !$heard, $own, $text, $addressed];
    }

    /**
     * The bot was added to a group or removed from it. Added: the owner gets the card at once, not after the first
     * message; a refused group is left again. Removed: the group waits for the owner again if the bot comes back.
     * hermes has no handling of my_chat_member to follow; the card is the same as for the first message.
     */
    public function handleMembership(IncomingMembership $change): void {
        if (!in_array($change->chatType, ['group', 'supergroup'], true)) {
            return;
        }
        $group = $this->groups->find($change->messenger, $change->chatId);
        $title = $change->chatTitle ?? $change->chatId;
        if (!$change->isMember()) {
            unset($this->left[$change->chatId]);
            $this->talk->forget($change->messenger, $change->chatId);
            if ($group !== null && $group->status === Group::APPROVED) {
                $this->groups->decide($change->messenger, $change->chatId, Group::PENDING, $group->mode);
                $this->messenger->send(new OutgoingMessage(AgentOwnerDirectory::chat($this->agentOwnerChatId), sprintf(t('service.group_gate.menya_ubrali_iz_gruppy'), $group->title)));
            }
            $this->logger->notice('Bot removed from a group', ['chat' => $change->chatId, 'status' => $change->status]);
            return;
        }
        $joined = !in_array($change->oldStatus, ['creator', 'administrator', 'member', 'restricted'], true);
        if ($group === null) {
            if ($this->groups->create($change->messenger, $change->chatId, $title)) {
                $this->card($change->messenger, $change->chatId, $title);
            }
        } elseif ($group->status === Group::REFUSED) {
            $this->left[$group->chatId] = true;
            $this->messenger->leave($group->chatId);
        } elseif ($group->status === Group::PENDING && $joined) {
            $this->card($change->messenger, $change->chatId, $group->title);
        }
        $this->logger->notice('Bot added to a group', ['chat' => $change->chatId, 'status' => $change->status, 'by' => $change->userId]);
    }

    public function handleCallback(IncomingCallback $callback): void {
        // the chat of the card: a number of Telegram or an id with the prefix of its messenger (slack:C…)
        if (!AgentOwnerDirectory::isAgentOwner($this->agentOwnerChatId, $callback->chatId) || preg_match('/^gr:(-?\d+|[a-z]+:[\w.-]+):([mfrn]|u[1-9]\d{0,9})$/', $callback->data, $m) !== 1) {
            $this->messenger->answerCallback($callback->callbackId);
            return;
        }
        // spec: brief/channels.md#slack-каналы-и-треды — the owner presses in their own chat, the group is of its messenger
        $messenger = HomeMessenger::messengerOfChat($m[1]);
        if ($m[2] === 'n' || $m[2][0] === 'u') {
            $this->setLimit($callback, $messenger, $m[1], $m[2]);
            return;
        }
        [$status, $mode, $outcome] = match ($m[2]) {
            'm' => [Group::APPROVED, Group::MENTION, t('service.group_gate.rabotayu_v_gruppe_otvechayu_na')],
            'f' => [Group::APPROVED, Group::FREE, t('service.group_gate.rabotayu_v_gruppe_svobodno_sam')],
            default => [Group::REFUSED, Group::MENTION, t('service.group_gate.vyhozhu_iz_gruppy')],
        };
        // a card of the number the group had before it became a supergroup decides for its new number
        $chatId = $this->groups->find($messenger, $m[1]) === null ? ($this->groups->formerly($messenger, $m[1])->chatId ?? $m[1]) : $m[1];
        $group = $this->groups->decide($messenger, $chatId, $status, $mode);
        if ($group === null) {
            $this->messenger->answerCallback($callback->callbackId, t('service.group_gate.group_unknown'));
            return;
        }
        $this->messenger->answerCallback($callback->callbackId, $outcome);
        $this->groups->setCard($messenger, $chatId, null);
        // spec: brief/channels.md#одобрение-группы-и-права-бота — free needs the bot to see the talk: the owner is told at once when it does not
        if ($mode === Group::FREE && $this->messenger instanceof RightsMessenger && $this->messenger->rights($chatId)?->seesAll() === false) {
            $outcome .= ' ' . t('service.group_gate.free_but_hidden');
        }
        if ($callback->messageId !== null) {
            $this->messenger->edit($callback->chatId, $callback->messageId, sprintf(t('service.group_gate.gruppa'), $group->title, $outcome));
        }
        if ($status === Group::REFUSED) {
            $this->left[$group->chatId] = true;
            $this->messenger->leave($group->chatId);
        }
        $this->logger->notice('Group decided', ['chat' => $group->chatId, 'status' => $status, 'mode' => $mode]);
    }

    /**
     * Someone opened a forum topic: it becomes a draft project of whoever opened it (the owner's projects have no
     * owner id). A visitor's topic is left alone.
     */
    private function topicOpened(IncomingMessage $message, string $name): void {
        $thread = MessageMeta::topicKey($message);
        $member = $this->members->findByMessengerAccount($message->messenger, $message->userId);
        if ($this->forum === null || $thread === '' || $member === null || $member->status !== MemberStatus::Active) {
            return;
        }
        $this->forum->opened($message->messenger, $message->chatId, $thread, $name, \OpenCCK\Domain\Project\Project::scopeOf($member));
    }

    private function runOfReply(IncomingMessage $message): ?int {
        $replied = MessageMeta::repliedToAgent($message, $this->botId);
        return $replied === null ? null : $this->runMessages?->runOf($message->messenger, $message->chatId, $replied);
    }

    private function overDailyTokens(IncomingMessage $message, Group $group): bool {
        $limit = $group->dailyTokens ?? $this->freeDailyTokens;
        if ($limit <= 0 || $this->spentToday === null) {
            return false;
        }
        try {
            $spent = ($this->spentToday)($message->messenger, $message->chatId);
        } catch (\Throwable $e) {
            $this->logger->warning('Group spend was not read', ['chat' => $message->chatId, 'error' => $e::class]);
            return false;
        }
        if ($spent < $limit) {
            return false;
        }
        $this->warnLimit($group, $spent, $limit);
        return true;
    }

    /**
     * Tells the owner once a day that the group reached its limit, with buttons to raise it or lift it for good.
     *
     * spec: brief/channels.md#расход-свободного-режима — the owner decides the limit of a group
     */
    private function warnLimit(Group $group, int $spent, int $limit): void {
        $today = (new \DateTimeImmutable())->format('Y-m-d');
        if (($this->limitWarned[$group->chatId] ?? null) === $today) {
            return;
        }
        $this->limitWarned[$group->chatId] = $today;
        $raised = max($limit * 2, $spent + $limit);
        $sent = $this->messenger->send(new OutgoingMessage(AgentOwnerDirectory::chat($this->agentOwnerChatId), sprintf(t('service.group_gate.limit_reached'), MessageMeta::inline($group->title), $spent, $limit), buttons: [[
            new Button(sprintf(t('service.group_gate.limit_raise'), $raised), sprintf('gr:%s:u%d', $group->chatId, $raised)),
            new Button(t('service.group_gate.limit_lift'), sprintf('gr:%s:n', $group->chatId)),
        ]]));
        if (!$sent->success) {
            $this->logger->warning('Group limit card was not delivered', ['chat' => $group->chatId]);
        }
    }

    private function setLimit(IncomingCallback $callback, string $messenger, string $chatId, string $action): void {
        $tokens = $action === 'n' ? 0 : (int) substr($action, 1);
        $group = $this->groups->setDailyTokens($messenger, $chatId, $tokens);
        $outcome = $tokens === 0 ? t('service.group_gate.limit_lifted') : sprintf(t('service.group_gate.limit_raised'), $tokens);
        $this->messenger->answerCallback($callback->callbackId, $outcome);
        if ($group !== null && $callback->messageId !== null) {
            $this->messenger->edit($callback->chatId, $callback->messageId, sprintf(t('service.group_gate.gruppa'), $group->title, $outcome));
        }
        $this->logger->notice('Group daily limit set', ['chat' => $chatId, 'tokens' => $tokens]);
    }

    /**
     * A command to another bot ("/cmd@otherbot"): Telegram gives it to every bot of the group, it is not ours.
     * A bare "/cmd" is a command to the bots of the group and counts as addressed.
     */
    private function commandToAnother(string $text): bool {
        return preg_match('~^/\w+@(\w+)~u', $text, $match) === 1
            && ($this->botUsername === null || strcasecmp($match[1], $this->botUsername) !== 0);
    }

    /** @var (\Closure(IncomingMessage): ?int)|null */
    private ?\Closure $turns = null;

    /**
     * Who began the turn that goes in the place of a message: a person of this chat; null — no such turn goes.
     *
     * spec: brief/channels.md#сообщение-во-время-своего-запуска
     *
     * @param \Closure(IncomingMessage): ?int $turns
     */
    public function useTurns(\Closure $turns): void {
        $this->turns = $turns;
    }

    /**
     * While a turn goes, its beginner and an owner of the agent speak to it without a mention: «go on, and add…» is for the
     * agent at work. An answer to a person, a mention of somebody else and a forwarded text are not. The references have no
     * such rule: hermes hears a reply, a mention, a word of address or a whole topic.
     *
     * spec: brief/channels.md#сообщение-во-время-своего-запуска
     */
    private function byRun(IncomingMessage $message, ?Member $member): bool {
        if ($this->turns === null || $member === null || $member->isAgent() || $member->status !== MemberStatus::Active
            || $message->forwarded || $message->fromBot || $message->isEdited || $message->replied !== null) {
            return false;
        }
        $bot = [$this->botIds[$message->messenger] ?? $this->botId, mb_strtolower($this->botUsername ?? '')];
        if (array_diff($message->mentioned, $bot) !== []) {
            return false;
        }
        $beginner = ($this->turns)($message);
        return $beginner !== null && ($beginner === $member->id || $member->isAgentOwner());
    }

    /** seconds a forwarded message follows the words that called the agent: Telegram sends them one after another */
    private const FOLLOW_SECONDS = 10;
    /** @var array<string, int> place and person => when they last called the agent there */
    private array $calls = [];

    private function called(string $exchange, string $userId): void {
        if (count($this->calls) > 2000) {
            $this->calls = [];
        }
        $this->calls[$exchange . "\0" . $userId] = time();
    }

    /**
     * A forwarded message right after the sender's own words to the agent in the same place is sent with them: a comment
     * and what is forwarded with it come as two messages, and only the comment can name the agent.
     *
     * spec: brief/channels.md#пересланные-сообщения
     */
    private function follows(IncomingMessage $message, string $exchange): bool {
        $at = $message->forwarded && !$message->fromBot ? ($this->calls[$exchange . "\0" . $message->userId] ?? null) : null;
        return $at !== null && time() - $at <= self::FOLLOW_SECONDS;
    }

    /**
     * A chat the hook names, a message written through the client app, a mention of the bot, a reply to its message, or a
     * command addressed to it (bare or /cmd@bot).
     */
    public function addressed(IncomingMessage $message): bool {
        // spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении — the app is where a member talks with the
        //       agent: the mention rule is for what people write to each other in the messenger
        if (\OpenCCK\Domain\Messenger\RelayedSender::wsAccount($message->messenger, $message->userId) !== null) {
            return true;
        }
        if ($this->addressedAlways !== null && ($this->addressedAlways)($message)) {
            return true;
        }
        if (preg_match('~^/\w+(@\w+)?(\s|$)~u', ltrim($message->text)) === 1 && !$this->commandToAnother(ltrim($message->text))) {
            return true;
        }
        // a reply to the bot, or a message in a branch the bot started (a forum topic it opened)
        $bot = $this->botIds[$message->messenger] ?? $this->botId;
        if ($message->replied?->authorId === $bot || $message->threadStarterId === $bot) {
            return true;
        }
        $mention = $this->mentions[$message->messenger] ?? null;
        if ($mention !== null) {
            return str_contains($message->text, $mention);
        }
        return $this->botUsername !== null && preg_match('~(^|[^\w])@' . preg_quote($this->botUsername, '~') . '\b~iu', $message->text) === 1;
    }

    private function strip(string $text): string {
        if ($this->botUsername === null) {
            return $text;
        }
        // "/cmd@bot args" becomes "/cmd args", a mention in the text is dropped
        $text = preg_replace('~^(/\w+)@' . preg_quote($this->botUsername, '~') . '\b~iu', '$1', $text) ?? $text;
        return trim(preg_replace('~(^|\s)@' . preg_quote($this->botUsername, '~') . '\b[,:]?~iu', '$1', $text) ?? $text);
    }

    private function remember(string $messenger, string $chatId, string $thread, string $userId, string $line, bool $outsider): void {
        $this->talk->add($messenger, $chatId, $thread, SecretMasker::mask($line), $userId, $outsider);
    }

    /**
     * Whether a text not of its sender — forwarded, or of a bot — came to a place in the last day.
     *
     * spec: brief/agent-loop.md#чужое-сообщение-в-группе
     */
    public function outsiders(string $messenger, string $chatId, string $threadId): bool {
        return $this->talk->outsiderSince($messenger, $chatId, $threadId, self::ACTIVE_SECONDS);
    }

    /**
     * Who wrote in the chat or forum topic in the last day, as the channel names them: their words are in the context
     * of a run there, so the run gets no more rights than the weakest of them.
     *
     * spec: brief/channels.md#права-запуска-в-группе — in a group the rights of the weakest active member
     * @return list<string>
     */
    public function senders(string $messenger, string $chatId, string $threadId): array {
        return $this->talk->senders($messenger, $chatId, $threadId, self::ACTIVE_SECONDS);
    }

    /**
     * What the place of a conversation said that the conversation has not been shown yet.
     *
     * spec: brief/channels.md#разговор-группы
     *
     * @param int $seen the last line shown to it; 0 — none
     * @param list<string> $messages the messages of the messenger being written into it: the one that opens its own
     *        thread hears the main line of the channel
     */
    public function unseen(\OpenCCK\Domain\Agent\ConversationMeta $meta, int $seen, array $messages): ?GroupTalkBlock {
        $thread = in_array($meta->threadId, $messages, true) ? '' : $meta->threadId;
        [$lines, $all] = $this->talk->unseen($meta->messenger, $meta->chatId, $thread, $meta->threadId, $seen, self::ACTIVE_SECONDS, $seen === 0 ? GroupTalkBlock::FIRST : GroupTalkBlock::LINES);
        return GroupTalkBlock::of($lines, $seen === 0 ? count($lines) : $all, fn(string $userId): int => $this->members->findByMessengerAccount($meta->messenger, $userId)->id ?? 0);
    }

    /**
     * The group got a new number: one group, one card. The card of the old number is no longer true and goes; a group
     * that still waits keeps (or gets) the card of its new number, a decided one loses it.
     *
     * spec: brief/channels.md#как-сделано-группы
     */
    private function moved(string $messenger, string $old, string $new): void {
        $before = $this->groups->find($messenger, $old);
        $group = $this->groups->move($messenger, $old, $new);
        if ($group === null) {
            return;
        }
        $this->talk->forget($messenger, $old);
        $agentOwnerChat = AgentOwnerDirectory::chat($this->agentOwnerChatId);
        $stale = $before?->card;
        if ($stale !== null) {
            $this->messenger->delete($agentOwnerChat, $stale);
        }
        if ($group->status === Group::PENDING) {
            if ($group->card === null) {
                $this->card($messenger, $new, $group->title);
            }
        } elseif ($group->card !== null) {
            $this->messenger->delete($agentOwnerChat, $group->card);
            $this->groups->setCard($messenger, $new, null);
        }
        $this->logger->notice('Group moved to a new number', ['from' => $old, 'to' => $new]);
    }

    /** What the bot may do in a group now; null — not known (the channel cannot say, or Telegram did not answer). */
    public function rights(string $chatId): ?\Mercurius\Messenger\BotRights {
        return $this->messenger instanceof RightsMessenger ? $this->messenger->rights($chatId) : null;
    }

    /**
     * The agent owner switches the mode of an approved group without a new card (the client app). The mode is of the
     * whole group, whatever topic it was switched from; the people there are told, once per change, in that topic.
     * Null — no such group, or its card is not decided yet.
     *
     * spec: brief/channels.md#режим-агента-в-месте
     */
    public function setMode(string $messenger, string $chatId, string $threadId, bool $free): ?Group {
        $before = $this->groups->find($messenger, $chatId);
        $mode = $free ? Group::FREE : Group::MENTION;
        $group = $before === null ? null : $this->groups->setMode($messenger, $chatId, $mode);
        if ($before === null || $group === null || $before->mode === $mode) {
            return $group;
        }
        $told = t($free ? 'service.group_gate.rabotayu_v_gruppe_svobodno_sam' : 'service.group_gate.rabotayu_v_gruppe_otvechayu_na');
        if ($free && $this->rights($chatId)?->seesAll() === false) {
            $told .= ' ' . t('service.group_gate.free_but_hidden');
        }
        if (!$this->messenger->send(new OutgoingMessage($chatId, $told, threadId: $threadId === '' ? null : $threadId))->success) {
            $this->logger->warning('Group was not told of its mode', ['chat' => $chatId]);
        }
        $this->logger->notice('Group mode set', ['chat' => $chatId, 'mode' => $mode]);
        return $group;
    }

    /**
     * The owner asks about a group again: the decision is forgotten, the bot keeps silent there until the new card is
     * pressed. A card still waiting goes: one group, one card.
     *
     * spec: brief/channels.md#одобрение-группы-и-права-бота
     */
    public function ask(string $messenger, string $chatId): ?Group {
        $before = $this->groups->find($messenger, $chatId);
        if ($before === null) {
            return null;
        }
        $group = $this->groups->reset($messenger, $chatId);
        if ($group === null) {
            return null;
        }
        if ($before->card !== null) {
            $this->messenger->delete(AgentOwnerDirectory::chat($this->agentOwnerChatId), $before->card);
        }
        unset($this->left[$chatId]);
        $this->card($messenger, $chatId, $group->title);
        $this->logger->notice('Group asked again', ['chat' => $chatId]);
        return $group;
    }

    /**
     * What the bot needs in the group and lacks: to see every message (an administrator, or the privacy mode off) and to
     * manage topics; when the rights are not known — what is needed.
     *
     * spec: brief/channels.md#одобрение-группы-и-права-бота
     */
    private function rightsNote(string $messenger, string $chatId): string {
        // the note speaks of the rights of an administrator of Telegram and of its topics: other messengers have neither
        if ($messenger !== \Mercurius\Messenger\Telegram\TelegramMessenger::NAME) {
            return '';
        }
        $rights = $this->rights($chatId);
        if ($rights === null) {
            return "\n\n" . t('service.group_gate.rights_unknown');
        }
        $lines = array_filter([
            $rights->seesAll() ? '' : t('service.group_gate.rights_hidden'),
            $rights->canManageTopics ? '' : t('service.group_gate.rights_topics'),
        ]);
        return $lines === [] ? '' : "\n\n" . implode("\n\n", $lines);
    }

    private function card(string $messenger, string $chatId, string $title): void {
        // a group of another messenger is named with it: the owner reads the card in their own chat
        $named = $messenger === \Mercurius\Messenger\Telegram\TelegramMessenger::NAME ? $title : AccountLinks::messengerTitle($messenger) . ': ' . $title;
        $result = $this->messenger->send(new OutgoingMessage(AgentOwnerDirectory::chat($this->agentOwnerChatId), sprintf(t('service.group_gate.menya_dobavili_v_gruppu_rabotat'), $named) . $this->rightsNote($messenger, $chatId), buttons: [[
            new Button(t('service.group_gate.po_upominaniyu'), sprintf('gr:%s:m', $chatId)),
            new Button(t('service.group_gate.svobodno'), sprintf('gr:%s:f', $chatId)),
            new Button(t('service.group_gate.vyyti'), sprintf('gr:%s:r', $chatId)),
        ]]));
        if (!$result->success) {
            $this->logger->warning('Group card was not delivered', ['chat' => $chatId]);
            return;
        }
        $this->groups->setCard($messenger, $chatId, $result->messageId);
    }

    private static function title(IncomingMessage $message): string {
        $title = $message->chatTitle;
        return $title !== null && $title !== '' ? mb_substr($title, 0, 200) : t('service.group_gate.bez_nazvaniya');
    }
}
