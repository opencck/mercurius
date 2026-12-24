<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Messaging;

use Amp\Cancellation;
use Mercurius\Llm\ToolDefinition;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\ParseMode;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\PreparesInConversation;
use OpenCCK\App\Agent\Tool\ReadsOutside;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Peer\PlaceFeed;
use OpenCCK\App\Service\MessengerLimits;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Peer\PlaceFeedEntry;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\PlaceFeedRepository;

use function Mercurius\I18n\t;

/**
 * The agent's own messages in a group, a topic or the private chat of an owner of the agent: the latest ones, an edit,
 * a deletion. What is its own is known from the feed of places and not from the messenger: a bot that is an
 * administrator could delete the words of anyone. A card or a question with buttons and the words sent for a member
 * are never touched.
 *
 * spec: brief/channels.md#правка-и-удаление-своих-сообщений
 * ref: references/hermes-agent/gateway/plugin_messages.py@e96221fa:L1-L13 — the place is the conversation the call works
 *      for; hermes gives this to plugins only, its one tool of the model (tools/discord_tool.py@e96221fa:L418-L419) deletes by a
 *      number whoever wrote the message — here the author is checked and the change waits for a card
 */
final class OwnMessagesTool implements Tool, GrantKeyed, PreparesInConversation, ReadsOutside {
    public const NAME = 'own_messages';
    private const TEXT_MAX = 4000;
    private const LISTED = 15;
    /** how many of the latest entries of the place are looked through for the list */
    private const LOOKED = 300;
    private const SHOWN = 300;
    /** the first line of a message sent by a request of another member */
    private const HEADER = '~^✉️ [^\n]+\n\n~u';

    public function __construct(
        private readonly Messenger $messenger,
        private readonly ConversationRepository $conversations,
        private readonly Recipients $recipients,
        private readonly PlaceFeedRepository $feed,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.own_messages.about'), [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => ['list', 'edit', 'delete']],
                'message_id' => ['type' => 'string', 'maxLength' => 64, 'description' => t('tool.own_messages.message_id')],
                'text' => ['type' => 'string', 'maxLength' => self::TEXT_MAX, 'description' => t('tool.own_messages.text')],
                'place' => ['type' => 'string', 'maxLength' => 100, 'description' => t('tool.own_messages.place')],
            ],
            'required' => ['action'],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        return Args::string($args, 'action') === 'list' ? DangerClass::Read : DangerClass::Irreversible;
    }

    public function grantKey(array $args): ?string {
        $action = Args::string($args, 'action');
        $chat = Args::string($args, 'chat') ?? '';
        if ($chat === '' || !in_array($action, ['edit', 'delete'], true)) {
            return null;
        }
        $thread = Args::string($args, 'thread') ?? '';
        return 'message:' . $action . ':' . $chat . ($thread === '' ? '' : ':' . $thread);
    }

    public function describe(array $args): string {
        $id = Args::string($args, 'message_id') ?? '';
        $where = Args::string($args, 'where') ?? '';
        $was = self::shown(Args::string($args, 'was') ?? '');
        return match (Args::string($args, 'action')) {
            'edit' => sprintf(t('tool.own_messages.card_edit'), $id, $where, $was, Args::string($args, 'text') ?? ''),
            'delete' => sprintf(t('tool.own_messages.card_delete'), $id, $where, $was),
            default => t('tool.own_messages.card_list'),
        };
    }

    /** A message of the agent may quote what others wrote. */
    public function untrusted(): bool {
        return true;
    }

    public function readsOutside(array $args): bool {
        return Args::string($args, 'action') === 'list';
    }

    public function timeout(): int {
        return 60;
    }

    /**
     * The place and the present text are fixed before the card: the card, the grant and the change speak of one message.
     * What the model put into these fields itself is dropped.
     */
    public function prepareIn(array $args, Member $member, int $conversationId, Cancellation $cancellation): array|string {
        unset($args['chat'], $args['thread'], $args['where'], $args['was']);
        $place = $this->place($args, $member, $conversationId);
        if (is_string($place)) {
            return $place;
        }
        $args = ['chat' => $place[0], 'thread' => $place[1], 'where' => $place[2]] + $args;
        $action = Args::string($args, 'action');
        if ($action === 'list') {
            return $args;
        }
        $entry = $this->own($args);
        if (is_string($entry)) {
            return $entry;
        }
        if ($action === 'edit') {
            $text = trim(Args::string($args, 'text') ?? '');
            // the words of a member's request stay marked as theirs, whoever but the owner of the agent asks to change them
            if ($text !== '' && !$member->isAgentOwner() && preg_match(self::HEADER, $entry->text, $header) === 1 && !str_starts_with($text, $header[0])) {
                $text = $header[0] . $text;
            }
            $refusal = $this->unfit($place[0], $entry, $text);
            if ($refusal !== null) {
                return $refusal;
            }
            $args['text'] = $text;
        }
        return ['message_id' => $entry->messageId, 'was' => $entry->text] + $args;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        // checked again: the card may have waited for hours
        $place = $this->place($args, $context->member, $context->conversationId);
        if (is_string($place)) {
            return ToolResult::error($place);
        }
        if (Args::string($args, 'chat') !== $place[0] || Args::string($args, 'thread') !== $place[1]) {
            return ToolResult::error(t('tool.own_messages.place_changed'));
        }
        $action = Args::string($args, 'action');
        if ($action === 'list') {
            if (trim(Args::string($args, 'message_id') ?? '') === '') {
                return ToolResult::ok($this->list($place));
            }
            $one = $this->own($args);
            return is_string($one) ? ToolResult::error($one) : ToolResult::ok('#' . $one->messageId . "\n" . $one->text);
        }
        $entry = $this->own($args);
        if (is_string($entry)) {
            return ToolResult::error($entry);
        }
        if ($entry->text !== Args::string($args, 'was')) {
            return ToolResult::error(sprintf(t('tool.own_messages.text_changed'), $entry->messageId));
        }
        if ($action === 'edit') {
            $text = Args::string($args, 'text') ?? '';
            $refusal = $this->unfit($place[0], $entry, $text);
            if ($refusal !== null) {
                return ToolResult::error($refusal);
            }
            $edited = $this->messenger->edit($place[0], $entry->messageId, $text, ParseMode::Markdown);
            if (!$edited->success) {
                return ToolResult::error(sprintf(t('tool.own_messages.not_edited'), $entry->messageId, $edited->error ?? ''));
            }
            $this->note($args, 'tool.own_messages.note_edited', $entry, $text, $context);
            return ToolResult::ok(sprintf(t('tool.own_messages.edited'), $entry->messageId, $place[2]));
        }
        // the further parts first: while the first one stands, the message is in the feed and can be deleted again
        foreach (array_reverse($entry->parts ?? []) as $part) {
            $this->messenger->delete($place[0], $part);
        }
        if (!$this->messenger->delete($place[0], $entry->messageId)) {
            return ToolResult::error(sprintf(t('tool.own_messages.not_deleted'), $entry->messageId));
        }
        $this->note($args, 'tool.own_messages.note_deleted', $entry, self::shown($entry->text), $context);
        return ToolResult::ok(sprintf(t('tool.own_messages.deleted'), $entry->messageId, $place[2]));
    }

    /**
     * @param array<string, mixed> $args
     * @return array{string, string, string}|string the chat, the thread and the name of the place, or why there is none
     */
    private function place(array $args, Member $member, int $conversationId): array|string {
        // a neighbour allowed to ask in a place may have no right to read it
        if ($member->isAgent()) {
            return t('tool.own_messages.not_for_agents');
        }
        $to = trim(Args::string($args, 'place') ?? '');
        if ($to !== '') {
            if (!$member->isAgentOwner()) {
                return t('tool.own_messages.other_place');
            }
            $place = $this->recipients->place($to);
            if (!is_array($place)) {
                return $place ?? sprintf(t('tool.own_messages.no_place'), $to, implode('; ', $this->recipients->places()));
            }
            return [$place['chat'], $place['thread'] ?? '', $place['label']];
        }
        $here = $this->recipients->here($conversationId, $this->conversations);
        if (is_string($here)) {
            return $here;
        }
        return [$here[0], $here[1] ?? '', $this->recipients->labelOf($here[0], $here[1]) ?? t('tool.send_content.this_chat')];
    }

    /**
     * The message of the agent the call names, in its place; the text — why it is not to be changed.
     *
     * @param array<string, mixed> $args
     */
    private function own(array $args): PlaceFeedEntry|string {
        $id = ltrim(trim(Args::string($args, 'message_id') ?? ''), '#');
        if ($id === '') {
            return t('tool.own_messages.no_id');
        }
        $chat = Args::string($args, 'chat') ?? '';
        $entry = $this->feed->byMessage(PlaceFeed::messengerOfChat($chat), $chat, Args::string($args, 'thread') ?? '', $id);
        if ($entry === null || !self::mine($entry)) {
            return sprintf(t('tool.own_messages.not_own'), $id);
        }
        if ($entry->parts === null && mb_strlen($entry->text) >= PlaceFeedEntry::TEXT_MAX) {
            return sprintf(t('tool.own_messages.parts_unknown'), $id);
        }
        return $entry;
    }

    /** Written by the bot in its own name, and not a card. */
    private static function mine(PlaceFeedEntry $entry): bool {
        return $entry->author === PlaceFeedEntry::BOT && $entry->userId === '' && !$entry->fixed;
    }

    /** Why the text cannot take the place of the message; null — it can. The messenger would cut a long one in silence. */
    private function unfit(string $chat, PlaceFeedEntry $entry, string $text): ?string {
        if (trim($text) === '') {
            return t('tool.own_messages.no_text');
        }
        if (SecretMasker::mask($text) !== $text) {
            return t('tool.own_messages.secret');
        }
        if (($entry->parts ?? []) !== []) {
            return sprintf(t('tool.own_messages.in_parts'), $entry->messageId, count($entry->parts ?? []) + 1);
        }
        $max = min(self::TEXT_MAX, MessengerLimits::of($this->messenger, $chat)->maxMessageLength);
        // Telegram counts UTF-16 units
        $length = intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
        return $length > $max ? sprintf(t('tool.own_messages.too_long'), $length, $max) : null;
    }

    /** @param array{string, string, string} $place */
    private function list(array $place): string {
        $own = array_values(array_filter($this->feed->page(PlaceFeed::messengerOfChat($place[0]), $place[0], $place[1], null, null, null, self::LOOKED), self::mine(...)));
        if ($own === []) {
            return sprintf(t('tool.own_messages.none'), $place[2]);
        }
        return sprintf(t('tool.own_messages.listed'), $place[2]) . "\n" . implode("\n", array_map(
            static fn(PlaceFeedEntry $e): string => sprintf('#%s %s UTC%s: %s', $e->messageId, $e->at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i'),
                $e->files === [] ? '' : ' [' . implode(', ', array_column($e->files, 'name')) . ']', self::shown($e->text)),
            array_slice($own, -self::LISTED),
        ));
    }

    /**
     * The conversation of another place learns that its message is changed; here the call itself is in the history.
     *
     * @param array<string, mixed> $args
     */
    private function note(array $args, string $key, PlaceFeedEntry $entry, string $text, ToolContext $context): void {
        if (trim(Args::string($args, 'place') ?? '') !== '') {
            $this->recipients->sent(Args::string($args, 'where'), sprintf(t($key), $entry->messageId, $text), $context->member);
        }
    }

    private static function shown(string $text): string {
        $line = trim((string) preg_replace('~\s+~u', ' ', $text));
        return mb_strlen($line) > self::SHOWN ? mb_substr($line, 0, self::SHOWN) . '…' : $line;
    }
}
