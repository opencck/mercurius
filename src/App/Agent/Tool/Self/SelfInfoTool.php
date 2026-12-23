<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Self;

use Closure;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\Domain\Agent\DangerClass;

use function Mercurius\I18n\t;

/**
 * What the agent knows about itself, on demand: the prompt keeps one line pointing here, the details come by topic —
 * how another agent connects, the channels, the commands, the tools and modules that work now, the limits of the
 * member, self-improvement, the version. Constant texts live in the catalog of texts (`self.*`), what changes
 * comes from code at the moment of the call. A detail is found by words (query), a long topic goes out in parts (part).
 *
 * spec: brief/agent-loop.md#знания-агента-о-себе
 * ref: references/hermes-agent/agent/prompt_builder.py@e96221fa:L171-L182 (HERMES_AGENT_HELP_GUIDANCE) — one line in
 *      the stable prompt points to the details; hermes keeps them in the `hermes-agent` skill and its docs, here a
 *      tool, because a part of them (address, modules, limits) is known only at run time
 * ref: references/hermes-agent/agent/system_prompt.py@e96221fa:L765-L775 — the pointer is put only when its target
 *      exists
 */
final class SelfInfoTool implements Tool {
    public const NAME = 'self_info';
    /** a topic up to this many characters goes out whole */
    private const WHOLE = 3000;
    private const PART = 2500;
    private const FOUND = 800;
    private const FOUND_MAX = 5;

    /** @param array<string, Closure(ToolContext): string> $topics topic => what it says now */
    public function __construct(private readonly array $topics) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.self_info.about'), [
            'type' => 'object',
            'properties' => [
                'topic' => ['type' => 'string', 'enum' => ['index', ...array_keys($this->topics)]],
                'query' => ['type' => 'string', 'maxLength' => 300, 'description' => t('tool.self_info.query')],
                'part' => ['type' => 'integer', 'minimum' => 1, 'description' => t('tool.self_info.part')],
            ],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        return DangerClass::Read;
    }

    public function untrusted(): bool {
        return false;
    }

    public function timeout(): int {
        return 20;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $topic = Args::string($args, 'topic') ?? 'index';
        $query = trim(Args::string($args, 'query') ?? '');
        if ($query !== '') {
            return $this->search($query, isset($this->topics[$topic]) ? [$topic] : array_keys($this->topics), $context);
        }
        $provider = $this->topics[$topic] ?? null;
        if ($provider === null) {
            $lines = [];
            foreach (array_keys($this->topics) as $name) {
                $lines[] = sprintf('- %s — %s', $name, t('self.topic.' . $name));
            }
            return ToolResult::ok(t('tool.self_info.index') . "\n" . implode("\n", $lines));
        }
        $text = $provider($context);
        if (mb_strlen($text) <= self::WHOLE) {
            return ToolResult::ok($text);
        }
        $parts = HelpText::pieces($text, self::PART);
        $part = max(1, min(count($parts), Args::int($args, 'part') ?? 1));
        $others = [];
        foreach ($parts as $i => $other) {
            if ($i + 1 !== $part) {
                $others[] = sprintf('%d — «%s…»', $i + 1, rtrim(mb_substr(explode("\n", $other, 2)[0], 0, 70)));
            }
        }
        return ToolResult::ok($parts[$part - 1] . "\n\n" . sprintf(t('tool.self_info.parts'), $part, count($parts), $topic, implode('; ', $others)));
    }

    /**
     * The pieces of the topics that carry the words of the query. The topics are computed for this caller, as when they
     * are asked by name: what a topic does not tell them is not found either.
     *
     * spec: brief/agent-loop.md#поиск-и-части-справки
     * @param list<string> $topics
     */
    private function search(string $query, array $topics, ToolContext $context): ToolResult {
        $places = [];
        $texts = [];
        foreach ($topics as $topic) {
            try {
                $text = ($this->topics[$topic])($context);
            } catch (\Amp\CancelledException $e) {
                throw $e;
            } catch (\Throwable) {
                // one topic that cannot be computed now does not take the search away
                continue;
            }
            foreach (HelpText::pieces($text, self::FOUND) as $piece) {
                $places[] = [$topic, $piece];
                $texts[] = $topic . ' ' . t('self.topic.' . $topic) . "\n" . $piece;
            }
        }
        $found = HelpText::search($texts, $query, self::FOUND_MAX);
        if ($found === []) {
            return ToolResult::ok(t('tool.self_info.not_found') . ' ' . implode(', ', $topics) . '.');
        }
        return ToolResult::ok(implode("\n\n", array_map(static fn(int $i): string => '[' . $places[$i][0] . '] ' . $places[$i][1], $found)));
    }
}
