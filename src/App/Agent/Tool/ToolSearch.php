<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool;

use Closure;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\FixedPart;

use function Mercurius\I18n\t;

/**
 * Tools an ordinary request does not need do not go to the model whole: it gets their names with a line of what each
 * does in the description of `tool_search`, and three bridge tools — find, read the schema, call. Behind the bridge go
 * the rare tools of the core (always, whatever the model) and the tools of MCP servers over a threshold.
 *
 * spec: brief/skills-mcp.md#mcp-ресурсы-и-поиск-инструментов — the search of MCP tools
 * spec: brief/agent-loop.md#редкие-инструменты--за-мостом — the rare tools of the core
 * ref: references/hermes-agent/tools/tool_search.py@e96221fa:L197-L224 — hermes never defers its core tools; here the
 *      core has 80 of them and most serve one request in a hundred, so a list of them is deferred with lines written
 *      for the listing, each naming all the tool does
 * ref: references/hermes-agent/tools/tool_search.py@e96221fa:L197-L224 (estimate_tokens_from_schemas,
 *      listing_token_budget) — chars / 4, a listing of at most min(4000, 5% of the window) tokens; hermes turns the
 *      bridge on whenever a deferrable tool exists, here only when the schemas of MCP tools are over 5% of the window,
 *      so a few small servers cost nothing new
 * ref: references/hermes-agent/tools/tool_search.py@e96221fa:L241-L332 (_search_description, bridge_tool_schemas) —
 *      the three bridge tools and the listing in the description of tool_search; tool_call here takes one call, as
 *      hermes does for local tools (L599-L600)
 * ref: references/hermes-agent/tools/tool_search_catalog.py@e96221fa:L213-L229, L265-L330 (_short_desc,
 *      build_catalog_listing_with_form) — a line is the first sentence up to 80 characters; full lines, then names,
 *      then the number only. hermes collapses per server; MCP names here do not say where a server name ends, so the
 *      whole listing goes down a form at once
 * ref: references/hermes-agent/tools/tool_search_catalog.py@e96221fa:L176-L208 (search_catalog) — an exact name first,
 *      then tools that carry every word of the query some tool has; hermes ranks by BM25, here by the rarity of the
 *      words matched, which is enough for tens of tools
 */
final class ToolSearch {
    public const SEARCH = ToolSearchTool::SEARCH;
    public const DESCRIBE = ToolSearchTool::DESCRIBE;
    public const CALL = 'tool_call';
    public const BRIDGE = [self::SEARCH, self::DESCRIBE, self::CALL];
    private const CHARS_PER_TOKEN = 4;
    private const LINE_CHARS = 80;
    /** the bridge costs its own definitions: fewer characters than this are not worth it (a subagent of few tools) */
    private const MIN_SAVED = 4000;
    /** the value of the setting that keeps every tool of the core in sight */
    public const NONE = 'none';

    /**
     * Tools of the core an ordinary request does without. A new tool is decided on here at once: in sight or not.
     *
     * spec: brief/agent-loop.md#редкие-инструменты--за-мостом
     */
    public const DEFERRED = [
        'background_command', 'chat_model', 'checkpoint', 'conversation_context', 'daemon', 'documents', 'experience_search', 'file_write',
        'forum_topic', 'group_ignore', 'groups', 'improvement_propose', 'job_finish', 'job_manage', 'job_question', 'machine_audio',
        'machine_connect', 'machine_edit', 'machine_file', 'machine_net', 'machine_run', 'machine_screen', 'machine_write', 'mail_folders', 'mail_list',
        'mail_read', 'mail_send', 'mcp_install', 'mcp_manage', 'mcp_resources', 'media_prefs', 'memory_feedback', 'model_list',
        'my_preferences', 'openrouter_byok', 'own_messages', 'peer_call', 'peer_cancel', 'peer_control', 'peer_delegate', 'peer_directory', 'peer_keys',
        'peer_links', 'peer_models', 'peer_orchestrate', 'peer_places', 'project_edit', 'public_channel_post', 'send_content',
        'set_member_policy', 'set_model_role', 'settings', 'skill_import', 'spending', 'sql_query', 'ssh_key', 'tcp_probe',
        'trace_review', 'video_edit', 'video_generate', 'voice_generate', 'voices', 'word_alias',
    ];

    /** Tools no setting takes out of sight: without them the agent cannot look for the rest or ask. */
    private const KEPT = ['self_info', 'unavailable_tools', 'ask_choice', 'request_tool', 'read_file', 'run_command', 'subagent_report'];

    /**
     * @param Closure(string): int $windowOf the window of a model, in tokens
     * @param list<string> $deferred tools of the core that go behind the bridge
     */
    public function __construct(
        private readonly Closure $windowOf,
        private readonly float $thresholdPct = 5.0,
        private readonly int $listingMaxTokens = 4000,
        private readonly array $deferred = [],
    ) {}

    /**
     * The list of the setting AGENT_DEFERRED_TOOLS: empty — the usual one, "none" — nothing, else the names given.
     *
     * @return list<string>
     */
    public static function deferredBy(string $setting): array {
        $names = array_values(array_filter(array_map('trim', explode(',', $setting)), static fn(string $n): bool => $n !== ''));
        if ($names === []) {
            return self::DEFERRED;
        }
        return $names === [self::NONE] ? [] : array_values(array_diff($names, self::KEPT, self::BRIDGE));
    }

    /** A tool that may go behind the bridge: one of an MCP server (mcp_<server>_<tool>), not the core mcp_resources. */
    public static function deferrable(string $name): bool {
        return str_starts_with($name, 'mcp_') && $name !== Skills\McpResourcesTool::NAME;
    }

    /**
     * The tools for one request to $model: as they are, or with the rare ones and the MCP tools behind the bridge.
     *
     * @param list<ToolDefinition> $defs
     * @param list<string> $inSight rare tools this run needs in sight
     * @param list<ToolDefinition> $off tools of the run's rights that are off now: a rare one stays in the list, so that a
     *        service or a machine that comes and goes does not change the request; the others are not offered
     * @return list<ToolDefinition>
     */
    public function assemble(array $defs, string $model, array $inSight = [], array $off = []): array {
        $defs = array_values(array_filter($defs, static fn(ToolDefinition $d): bool => !in_array($d->name, self::BRIDGE, true)));
        $rare = array_values(array_filter($defs, fn(ToolDefinition $d): bool => in_array($d->name, $this->deferred, true) && !in_array($d->name, $inSight, true)));
        $away = array_values(array_filter($off, fn(ToolDefinition $d): bool => in_array($d->name, $this->deferred, true) && !in_array($d->name, $inSight, true)));
        $rare = $this->inOrder([...$rare, ...$away]);
        if (FixedPart::chars($rare) < self::MIN_SAVED) {
            $rare = [];
        }
        $mcp = array_values(array_filter($defs, static fn(ToolDefinition $d): bool => self::deferrable($d->name)));
        $threshold = (int) ((float) max(1, ($this->windowOf)($model)) * $this->thresholdPct / 100.0);
        if (self::tokens($mcp) <= $threshold) {
            $mcp = [];
        }
        if ($rare === [] && $mcp === []) {
            return $defs;
        }
        $hidden = array_fill_keys(array_map(static fn(ToolDefinition $d): string => $d->name, [...$rare, ...$mcp]), true);
        $visible = array_values(array_filter($defs, static fn(ToolDefinition $d): bool => !isset($hidden[$d->name])));
        $listing = [t('tool.tool_search.listing')];
        foreach ($rare as $def) {
            $listing[] = '- ' . $def->name . ': ' . self::line($def);
        }
        if ($mcp !== []) {
            $listing[] = $this->listing($mcp, min($this->listingMaxTokens, $threshold));
        }
        return [...$visible, ...self::bridge(count($hidden), implode("\n", $listing))];
    }

    /**
     * Tools whose name is the query, else those that carry each of its words some tool has, rarer words first.
     *
     * @param list<ToolDefinition> $defs
     * @return list<ToolDefinition>
     */
    public static function search(array $defs, string $query, int $limit): array {
        $words = self::words($query);
        if ($words === [] || $limit < 1) {
            return [];
        }
        $exact = mb_strtolower(trim($query));
        $docs = [];
        $frequency = [];
        foreach ($defs as $i => $def) {
            $docs[$i] = array_fill_keys(self::words($def->name . ' ' . $def->description), true);
            foreach (array_keys($docs[$i]) as $word) {
                $frequency[$word] = ($frequency[$word] ?? 0) + 1;
            }
        }
        $answerable = array_values(array_filter($words, static fn(string $w): bool => isset($frequency[$w])));
        $scored = [];
        foreach ($defs as $i => $def) {
            if (mb_strtolower($def->name) === $exact) {
                $scored[] = [INF, $i];
                continue;
            }
            if ($answerable === []) {
                continue;
            }
            $score = 0.0;
            foreach ($answerable as $word) {
                if (!isset($docs[$i][$word])) {
                    continue 2;
                }
                $score += log(1.0 + (float) count($defs) / (float) $frequency[$word]);
            }
            $scored[] = [$score, $i];
        }
        usort($scored, static fn(array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);
        return array_map(static fn(array $s): ToolDefinition => $defs[$s[1]], array_slice($scored, 0, $limit));
    }

    /**
     * The tool and the arguments a `tool_call` names, or why it names none.
     *
     * A call wrapped once more is the same call: told to call the tool itself, a model took that for the tool inside, which
     * it cannot call so, and went in circles.
     *
     * @param array<array-key, mixed> $args
     * @return array{name: string, arguments: array<string, mixed>}|string
     */
    public static function unwrap(array $args, int $depth = 0): array|string {
        $name = $args['name'] ?? null;
        /** @var mixed $arguments */
        $arguments = $args['arguments'] ?? [];
        if (is_string($arguments)) {
            /** @var mixed $arguments */
            $arguments = json_decode($arguments, true);
        }
        if (!is_string($name) || $name === '' || !is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
            return t('tool.tool_call.bad');
        }
        if ($name === self::CALL && $depth < 2) {
            return self::unwrap($arguments, $depth + 1);
        }
        if (in_array($name, self::BRIDGE, true)) {
            return sprintf(t('tool.tool_call.nested'), $name);
        }
        /** @var array<string, mixed> $arguments */
        return ['name' => $name, 'arguments' => $arguments];
    }

    /**
     * The bridge as the model sees it; the listing goes into the description of `tool_search`.
     *
     * @return list<ToolDefinition>
     */
    public static function bridge(int $count, string $listing = ''): array {
        return [
            new ToolDefinition(self::SEARCH, sprintf(t('tool.tool_search.about'), $count) . ($listing === '' ? '' : "\n\n" . $listing), [
                'type' => 'object',
                'properties' => [
                    'queries' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => ToolSearchTool::MAX_QUERIES, 'description' => t('tool.tool_search.queries')],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'description' => t('tool.tool_search.limit')],
                ],
                'required' => ['queries'],
            ]),
            new ToolDefinition(self::DESCRIBE, t('tool.tool_describe.about'), [
                'type' => 'object',
                'properties' => [
                    'names' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => ToolSearchTool::MAX_NAMES, 'description' => t('tool.tool_describe.names')],
                ],
                'required' => ['names'],
            ]),
            new ToolDefinition(self::CALL, t('tool.tool_call.about'), [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'description' => t('tool.tool_call.name')],
                    'arguments' => ['type' => 'object', 'description' => t('tool.tool_call.arguments')],
                ],
                'required' => ['name', 'arguments'],
            ]),
        ];
    }

    /** @param list<ToolDefinition> $defs */
    private static function tokens(array $defs): int {
        return (int) ceil(FixedPart::chars($defs) / self::CHARS_PER_TOKEN);
    }

    /**
     * By the place in the list of rare tools: a tool that went off and came back stands where it stood.
     *
     * @param list<ToolDefinition> $rare
     * @return list<ToolDefinition>
     */
    private function inOrder(array $rare): array {
        $place = array_flip($this->deferred);
        usort($rare, static fn(ToolDefinition $a, ToolDefinition $b): int => ($place[$a->name] ?? 0) <=> ($place[$b->name] ?? 0));
        return $rare;
    }

    /** What a rare tool does, all of it, in a line of its own; a tool without one — by its description. */
    private static function line(ToolDefinition $def): string {
        $key = 'tool.line.' . $def->name;
        $line = t($key);
        return $line === $key ? self::firstSentence($def->description) : $line;
    }

    /** @param list<ToolDefinition> $deferred */
    private function listing(array $deferred, int $maxTokens): string {
        usort($deferred, static fn(ToolDefinition $a, ToolDefinition $b): int => strcmp($a->name, $b->name));
        $full = [];
        $names = [];
        foreach ($deferred as $def) {
            $line = self::firstSentence($def->description);
            $full[] = '- ' . $def->name . ($line === '' ? '' : ': ' . $line);
            $names[] = $def->name;
        }
        foreach ([implode("\n", $full), implode(', ', $names)] as $text) {
            if (mb_strlen($text) / self::CHARS_PER_TOKEN <= $maxTokens) {
                return $text;
            }
        }
        return sprintf(t('tool.tool_search.unlisted'), count($deferred));
    }

    /** The first sentence of a description, at most 80 characters, cut on a word. */
    private static function firstSentence(string $description): string {
        $text = trim(preg_replace('~\s+~u', ' ', $description) ?? '');
        if (preg_match('~^.*?(?<!\be\.g)(?<!\bi\.e)(?<!\betc)[.!?](?=\s|$)~u', $text, $m) === 1) {
            $text = $m[0];
        }
        if (mb_strlen($text) <= self::LINE_CHARS) {
            return $text;
        }
        $cut = mb_substr($text, 0, self::LINE_CHARS);
        $space = mb_strrpos($cut, ' ');
        return rtrim($space === false ? $cut : mb_substr($cut, 0, $space), ',;: ') . '…';
    }

    /** @return list<string> lower-case words of a text; a name splits on _ and - too */
    private static function words(string $text): array {
        preg_match_all('~[\p{L}\p{N}]+~u', mb_strtolower($text), $m);
        return array_values(array_unique(array_filter($m[0], static fn(string $w): bool => mb_strlen($w) > 1 || ctype_digit($w))));
    }
}
