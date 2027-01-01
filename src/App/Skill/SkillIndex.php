<?php

declare(strict_types=1);

namespace OpenCCK\App\Skill;

use Mercurius\I18n\Catalogs;

/**
 * The index of skills read back from the text a prompt or a note holds: what it names and from where.
 *
 * spec: brief/agent-loop.md#объявления-изменений
 */
final class SkillIndex {
    /**
     * @param string $text the index itself or a prompt with it, in any language of the texts
     * @return array<string, array{description: ?string, where: string}> by name; null — named without a description
     */
    public static function parse(string $text): array {
        foreach (Catalogs::bundled() as $catalog) {
            $head = $catalog['skill.library.index'] ?? '';
            $at = $head === '' ? false : strpos($text, $head . "\n");
            if ($at !== false) {
                return self::lines(substr($text, $at + strlen($head) + 1));
            }
        }
        return [];
    }

    /** @return array<string, array{description: ?string, where: string}> */
    private static function lines(string $text): array {
        $skills = [];
        foreach (explode("\n", $text) as $line) {
            if (preg_match('/^- ([^\s:]+)(?:: (.*))? \[(.+?)\]$/u', $line, $m) !== 1) {
                break;
            }
            $skills[$m[1]] = ['description' => $m[2] === '' ? null : $m[2], 'where' => $m[3]];
        }
        return $skills;
    }

    /**
     * Whether it is the same skill to the model. A long index drops the descriptions of the least opened skills, and
     * which ones changes with every opening: a description missing on one side is no difference.
     *
     * @param array{description: ?string, where: string} $a
     * @param array{description: ?string, where: string} $b
     */
    public static function same(array $a, array $b): bool {
        return $a['where'] === $b['where'] && ($a['description'] === null || $b['description'] === null || $a['description'] === $b['description']);
    }
}
