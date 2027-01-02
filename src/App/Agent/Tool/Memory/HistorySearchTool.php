<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Memory;

use Closure;
use DateTimeZone;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\ConversationAudience;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\HistoryMessage;
use OpenCCK\Domain\Agent\SearchWords;
use OpenCCK\Domain\Repository\EpisodeRepository;

use function Mercurius\I18n\t;

/**
 * Searches past conversations and reads around a found message, within what this conversation's audience may see.
 * The messages come back as they were, without a model in between. In its own conversation it finds what left the
 * context: compacted messages and cut results.
 *
 * spec: brief/memory.md#как-сделано-история-бесед-и-поиск — layer 6, only by a search tool, never automatically
 * ref: references/hermes-agent/tools/session_search_tool.py@e96221fa:L816-L832 (SESSION_SEARCH_SCHEMA) — search and
 *      scroll shapes, "search before asking the user to repeat"; no browse and no whole-session read: the window is enough
 */
final class HistorySearchTool implements Tool, \OpenCCK\App\Agent\Tool\Unspillable {
    public const NAME = 'history_search';
    public const LIMIT = 8;
    public const PER_CONVERSATION = 2;
    public const WINDOW = 4;
    public const EXCERPT = 400;
    /** of the message that is read, and of those around it */
    public const READ_CHARS = 4000;
    public const NEIGHBOUR_CHARS = 1000;
    private const MEMORY_BLOCK = "\n\n<untrusted-data source=\"memory\">";

    public function __construct(
        private readonly EpisodeRepository $episodes,
        private readonly ConversationAudience $audience,
        /** @var Closure(int, int): int the first message of the history the request of a run shows, by conversation and run */
        private readonly Closure $visibleFrom,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.history_search.ischet_v_proshlyh_razgovorah_esli')
            . t('tool.history_search.reshili_chto_ya_govoril_pro')
            . t('tool.history_search.dlya_poiska_naydennoe_prihodit_otryvkami')
            . t('tool.history_search.soobscheniya_vokrug_naydennogo_tekuschay')
            . t('tool.history_search.smotri_ego_v_istorii_ne'), [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 300],
                'conversation_id' => ['type' => 'integer', 'minimum' => 1],
                'message_id' => ['type' => 'integer', 'minimum' => 1],
                'where' => ['type' => 'string', 'enum' => ['here']],
                'offset' => ['type' => 'integer', 'minimum' => 0],
            ],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        return DangerClass::Read;
    }

    public function untrusted(): bool {
        return true;
    }

    public function timeout(): int {
        return 15;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $scope = $this->audience->history($context->member, $context->conversationId);
        if ($scope === null) {
            return ToolResult::error(t('tool.history_search.beseda_ne_naydena'));
        }
        $conversation = Args::int($args, 'conversation_id');
        $message = Args::int($args, 'message_id');
        $here = Args::string($args, 'where') === 'here';
        if ($here && $conversation !== null && $conversation !== $context->conversationId) {
            return ToolResult::error(sprintf(t('tool.history_search.soobschenie_besedy_ne_naydeno_ili'), $message ?? 0, $conversation));
        }
        $conversation = $here ? $context->conversationId : $conversation;
        if ($conversation !== null && $message !== null) {
            $window = $this->episodes->around($conversation, $message, $scope, self::WINDOW, $conversation === $context->conversationId ? $context->runId : null);
            if ($window === []) {
                return ToolResult::error(sprintf(t('tool.history_search.soobschenie_besedy_ne_naydeno_ili'), $message, $conversation));
            }
            return self::read($window, $message, max(0, Args::int($args, 'offset') ?? 0), $scope->isAll());
        }
        $query = Args::string($args, 'query') ?? '';
        if (trim($query) === '') {
            return ToolResult::error(t('tool.history_search.nuzhen_query_ili_conversation_id'));
        }
        if ($here) {
            return $this->here(trim($query), $context);
        }
        $found = $this->episodes->search([$query], $scope, self::LIMIT, self::PER_CONVERSATION, $context->conversationId);
        if ($found === []) {
            return ToolResult::ok(t('tool.history_search.v_istorii_nichego_ne_nashlos'));
        }
        $words = SearchWords::terms([$query]);
        return self::result($found, implode("\n\n", array_map(
            static fn(HistoryMessage $m): string => self::head($m, $scope->isAll()) . "\n" . self::cut(self::clean($m->content), $words, self::EXCERPT),
            $found,
        )));
    }

    /**
     * What this conversation holds and the request no longer shows.
     *
     * spec: brief/memory.md#ушедшее-из-контекста
     */
    private function here(string $needle, ToolContext $context): ToolResult {
        [$found, $live] = $this->episodes->here($context->runId, $needle, ($this->visibleFrom)($context->conversationId, $context->runId), self::LIMIT);
        $more = $live === 0 ? '' : sprintf(t('tool.history_search.live'), $live);
        if ($found === []) {
            return ToolResult::ok(rtrim(t('tool.history_search.here_none') . ' ' . $more));
        }
        $parts = array_map(static function (HistoryMessage $m) use ($needle): string {
            $text = self::clean($m->content);
            $at = mb_stripos($text, $needle);
            return self::head($m, false) . "\n" . self::piece($text, $at === false ? 0 : $at, self::EXCERPT);
        }, $found);
        return self::result($found, implode("\n\n", $more === '' ? $parts : [...$parts, $more]));
    }

    /**
     * A message with those around it; with $offset — only that message, from there on.
     *
     * @param list<HistoryMessage> $window
     */
    private static function read(array $window, int $id, int $offset, bool $withChat): ToolResult {
        $shown = [];
        $parts = [];
        foreach ($window as $m) {
            if ($offset > 0 && $m->id !== $id) {
                continue;
            }
            $text = self::clean($m->content);
            $length = mb_strlen($text);
            $max = $m->id === $id ? self::READ_CHARS : self::NEIGHBOUR_CHARS;
            if ($offset > 0 && $offset >= $length) {
                return ToolResult::error(sprintf(t('tool.history_search.past_the_end'), $length));
            }
            $left = $length - $offset - $max;
            $shown[] = $m;
            $parts[] = self::head($m, $withChat) . "\n" . UntrustedWrapper::slice($text, $offset, $max)
                . ($left <= 0 ? '' : ($m->id === $id ? "\n" . sprintf(t('tool.history_search.more'), $left, $offset + $max) : '…'));
        }
        return self::result($shown, implode("\n\n", $parts));
    }

    /**
     * What was read from outside then is read from outside now: the run is marked by what was found, so a search of
     * clean conversations keeps the saved grants.
     *
     * spec: brief/agent-loop.md#запуск-начатый-внешними-данными
     *
     * @param list<HistoryMessage> $messages
     */
    private static function result(array $messages, string $text): ToolResult {
        foreach ($messages as $m) {
            if ($m->outside || str_contains(self::clean($m->content), '<untrusted-data')) {
                return ToolResult::outside($text, self::NAME);
            }
        }
        return ToolResult::ok($text);
    }

    private static function head(HistoryMessage $m, bool $withChat): string {
        $at = $m->createdAt->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i');
        if ($m->role === 'tool') {
            return sprintf(t('tool.history_search.result_head'), $m->conversationId, $m->id, $at, $m->toolName ?? '?');
        }
        return sprintf(
            t('tool.history_search.beseda_soobschenie'),
            $m->conversationId,
            $m->id,
            $at,
            $m->role === 'assistant' ? t('tool.history_search.agent') : t('tool.history_search.polzovatel'),
            $withChat ? sprintf(t('tool.history_search.chat'), $m->messenger, $m->chatId) : '',
        );
    }

    /** The text without the recalled memory block, secrets masked. */
    private static function clean(string $content): string {
        return SecretMasker::mask(trim(explode(self::MEMORY_BLOCK, $content, 2)[0]));
    }

    /**
     * Up to $max characters around the first word of the query found in the text (by its first five letters, so a
     * different word form is found too).
     *
     * @param list<string> $words
     */
    public static function cut(string $text, array $words, int $max): string {
        $at = null;
        foreach ($words as $word) {
            if (mb_strlen($word) < 2) {
                continue;
            }
            $found = mb_stripos($text, mb_substr($word, 0, 5));
            if ($found !== false && ($at === null || $found < $at)) {
                $at = $found;
            }
        }
        return self::piece($text, $at ?? 0, $max);
    }

    /** Up to $max characters with the place $at in them. */
    private static function piece(string $text, int $at, int $max): string {
        $length = mb_strlen($text);
        $start = max(0, min($at - intdiv($max, 3), $length - $max));
        return ($start > 0 ? '…' : '') . UntrustedWrapper::slice($text, $start, $max) . ($start + $max < $length ? '…' : '');
    }
}
