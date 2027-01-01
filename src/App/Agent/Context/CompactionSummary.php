<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Context;

/**
 * Texts of compaction: the header of the summary the main model gets, and the instructions for the cheap model.
 *
 * spec: brief/agent-loop.md#сжатие-контекста — summary template
 * ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L262-L275 (SUMMARY_PREFIX) — the summary is
 *      reference only: requests in it were handled, answer the latest message, tools stay available (without the
 *      last part hermes saw the model stop calling tools after a compaction)
 * ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L3525-L3575 — sections of the summary and of the
 *      deterministic fallback
 */
final class CompactionSummary {
    public const HEADER = 'context.summary_prompt.header';

    public const STUB = 'context.summary_prompt.stub';

    public const SYSTEM = 'context.summary_prompt.system';

    public const USERS = 'context.summary_prompt.users';

    /** The built-in skill whose text is the template of the summary. */
    public const SKILL = 'context-compact';

    /**
     * The template of the summary from the built-in skill `context-compact` in $skillsDirectory: the body of its
     * SKILL.md; null when the skill is not there (the submodule is not checked out) or is not a skill — then the
     * built-in text is used.
     *
     * spec: brief/agent-loop.md#шаблон-резюме-сжатия-скилл-context-compact
     */
    public static function fromSkills(string $skillsDirectory): ?string {
        $root = $skillsDirectory . '/' . self::SKILL;
        if (!is_file($root . '/SKILL.md')) {
            return null;
        }
        try {
            $body = trim(\OpenCCK\App\Skill\ImportedSkill::fromFiles(\OpenCCK\App\Skill\BuiltinSkills::read($root), 'builtin:' . self::SKILL, '')->body);
        } catch (\InvalidArgumentException) {
            return null;
        }
        return $body === '' ? null : $body;
    }
}
