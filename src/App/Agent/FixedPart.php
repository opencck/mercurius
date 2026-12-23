<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use Mercurius\Llm\ToolDefinition;

/**
 * What every request carries whatever the conversation is about: the system prompt and the definitions of the tools.
 *
 * spec: brief/agent-loop.md#потолок-постоянной-части
 */
final class FixedPart {
    /** a token is about four characters: an estimate, the provider's own count is kept in llm_calls.fixed_tokens */
    public const CHARS_PER_TOKEN = 4;

    public static function toolChars(ToolDefinition $tool): int {
        return mb_strlen($tool->name . $tool->description) + mb_strlen((string) json_encode($tool->parameters, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /** @param list<ToolDefinition> $tools */
    public static function chars(array $tools): int {
        return array_sum(array_map(self::toolChars(...), $tools));
    }

    /**
     * The heaviest tools: name => characters.
     *
     * @param list<ToolDefinition> $tools
     * @return array<string, int>
     */
    public static function heaviest(array $tools, int $limit): array {
        $sizes = [];
        foreach ($tools as $tool) {
            $sizes[$tool->name] = self::toolChars($tool);
        }
        arsort($sizes);
        return array_slice($sizes, 0, $limit, true);
    }
}
