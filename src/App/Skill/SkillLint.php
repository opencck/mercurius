<?php

declare(strict_types=1);

namespace OpenCCK\App\Skill;

use function Mercurius\I18n\t;

/**
 * Advice on how a skill is disclosed, given when it is saved or imported — not a refusal: a description that does not
 * say when to take the skill, a body longer than the model reads well, a file the body never names, a file that
 * names another file (a chain the model may read only in part).
 *
 * spec: brief/skills-mcp.md#постепенное-раскрытие-у-всех-скиллов
 * ref: docs/agentskills-specification.md:L251-L272 (fetched 2026-12-21) — the body under 500 lines, files named from
 *      SKILL.md one level deep
 * ref: docs/claude-platform-agent-skills-best-practices.md:L203-L251 (fetched 2026-12-21) — the description says what
 *      the skill does and when to use it
 */
final class SkillLint {
    /** lines of a body the model still reads whole */
    public const BODY_LINES = 500;
    /** words that tell when a skill is taken, in the languages of the agent */
    private const WHEN = '~\b(когда|если|при|для|перед|после|use when|when|if|for|before|after)\b|用于|当|如果~iu';

    /**
     * @return list<string> what to improve, in words for the model; empty — nothing
     */
    public static function warnings(ImportedSkill $bundle): array {
        $out = [];
        if (preg_match(self::WHEN, $bundle->description) !== 1) {
            $out[] = t('skill.lint.no_when');
        }
        $lines = substr_count($bundle->body, "\n") + 1;
        if ($lines > self::BODY_LINES) {
            $out[] = sprintf(t('skill.lint.long_body'), $lines, self::BODY_LINES);
        }
        foreach (array_keys($bundle->files) as $path) {
            if (!str_contains($bundle->body, $path) && !str_contains($bundle->body, basename($path))) {
                $out[] = sprintf(t('skill.lint.unnamed_file'), $path);
            }
            foreach (array_keys($bundle->files) as $other) {
                if ($other !== $path && str_contains($bundle->files[$path], $other) && !str_contains($bundle->body, $other)) {
                    $out[] = sprintf(t('skill.lint.nested_file'), $path, $other);
                }
            }
        }
        return $out;
    }

    /** The advice as a tail of an answer; empty — none. */
    public static function tail(ImportedSkill $bundle): string {
        $warnings = self::warnings($bundle);
        return $warnings === [] ? '' : "\n\n" . t('skill.lint.head') . "\n- " . implode("\n- ", array_slice($warnings, 0, 8));
    }
}
