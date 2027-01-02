<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use Mercurius\I18n\Catalogs;

/**
 * What a person said themselves in a message kept in the conversation. The application writes more into it for the
 * model — the header of a group or of an answered message, recalled facts, changed skills, the plan, open questions of
 * jobs, machines — and keeps its own notes as messages of the same role. Whoever takes a person's words from the
 * history reads them here: a plan of the agent taken for words of the person confirmed facts nobody had said.
 *
 * The blocks are known by the texts they begin with, in every language of the catalogs: a conversation outlives a
 * change of the language. A block the queue adds has its key in BLOCKS; RunSchedulerMemoryTest holds that.
 *
 * spec: brief/agent-loop.md#контекст-модели
 * ref: references/hermes-plugin-holographic/__init__.py@9b49943:L378-L381, L3156-L3193 (_auto_extract_facts) — the
 *      blocks the runtime puts into a turn are skipped
 */
final class MemberWords {
    /** the texts that open a block after the words of a person */
    public const BLOCKS = ['skill.library.changed', 'skill.library.delta', 'skill.library.same', 'agent.todo.header', 'agent.todo.closed', 'job.question.block', 'machine.context.head', 'machine.context.gone', 'machine.context.changed', 'machine.context.again'];
    /** the texts a message of the application's own begins with */
    public const NOTES = [
        'agent.agent_loop.actions_note', 'agent.agent_loop.pages_note', 'agent.agent_loop.stopped_note',
        'agent.model_change.note', 'agent.model_change.run_note',
        'context.in_progress.header', 'context.summary_prompt.header',
    ];
    /** how notes kept before their texts were changed begin */
    private const FORMER_NOTES = [
        '[Служебная заметка системы, не реплика пользователя: в ответе', '[System note, not the user\'s words: in the answer', '[系统备注，并非用户的话：在上面',
    ];
    private const GROUP = 'service.group_gate.gruppa_pishet_eto_soobschenie';

    /** @var array<string, list<string>> */
    private static array $beginnings = [];

    /** The words of the person; '' — there are none. */
    public static function of(string $content): string {
        if (self::isNote($content)) {
            return '';
        }
        $content = self::unheaded($content);
        // a block of outside data may stand before the person's words as well as after them; one left open hides the rest
        $content = preg_replace('~<untrusted-data\b.*?(?:</untrusted-data>|\z)~su', ' ', $content) ?? '';
        // ref: references/hermes-dreaming/skills/dreaming/scripts/dream.py@46d2f9e:L1168-L1176 (REPLY_QUOTE_RE),
        //      L1832-L1834 (_own_words) — the message a person answers is left out. The header names the message by its
        //      number and quotes the answered one in «…»; the quote ends at its mark before "]", not at a "]" inside it
        $content = preg_replace('~^\s*\[(?=[^\]\n«]*#\d)(?:[^\]\n«]|«.*?»)*\]\s*~su', '', $content, 1) ?? $content;
        return trim(self::withoutBlocks($content));
    }

    /**
     * The same for a reader that needs to know who speaks and what of: the headers and the data of files stay, the
     * application's own blocks and the facts of memory go.
     */
    public static function inContext(string $content): string {
        if (self::isNote($content)) {
            return '';
        }
        $content = preg_replace('~<untrusted-data source="memory">.*?</untrusted-data>~su', '', $content) ?? $content;
        return trim(self::withoutBlocks($content));
    }

    private static function isNote(string $content): bool {
        foreach ([...self::beginnings(self::NOTES), ...self::FORMER_NOTES] as $beginning) {
            if (str_starts_with($content, $beginning)) {
                return true;
            }
        }
        return false;
    }

    private static function withoutBlocks(string $content): string {
        $content = "\n\n" . ltrim($content);
        $end = strlen($content);
        foreach (self::beginnings(self::BLOCKS) as $beginning) {
            $at = strpos($content, "\n\n" . $beginning);
            $end = $at === false ? $end : min($end, $at);
        }
        return substr($content, 0, $end);
    }

    /** A message of a group without the header put before it: who writes, and the last messages of the group. */
    private static function unheaded(string $content): string {
        foreach (self::beginnings([self::GROUP]) as $mark) {
            if (!str_starts_with($content, $mark)) {
                continue;
            }
            $end = preg_match('/^[^\n]*\]\n<untrusted-data\b/u', $content) === 1 ? strpos($content, '</untrusted-data>') : false;
            $words = strpos($content, "\n\n", $end === false ? 0 : $end);
            return $words === false ? '' : ltrim(substr($content, $words));
        }
        return $content;
    }

    /**
     * @param list<string> $keys
     * @return list<string> what the texts begin with, up to the first thing filled in, in every language
     */
    private static function beginnings(array $keys): array {
        return self::$beginnings[implode(' ', $keys)] ??= array_values(array_unique(array_filter(array_merge(...array_map(
            static fn(array $catalog): array => array_map(
                static fn(string $key): string => rtrim(preg_split('~%|\n~', $catalog[$key] ?? '', 2)[0] ?? ''),
                $keys,
            ),
            array_values(Catalogs::bundled()),
        )), static fn(string $text): bool => $text !== '')));
    }
}
