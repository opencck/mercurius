<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use Mercurius\I18n\Catalogs;
use Mercurius\Messenger\IncomingMessage;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use OpenCCK\App\Service\MessageMeta;
use OpenCCK\Domain\Agent\SteeringNote;
use OpenCCK\Domain\Agent\SteeringNoteKind;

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
    public const BLOCKS = ['skill.library.changed', 'skill.library.delta', 'skill.library.same', 'agent.todo.header', 'agent.todo.closed', 'job.question.block', 'machine.context.head', 'machine.context.gone', 'machine.context.changed', 'machine.context.again', 'agent.background_command.now'];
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

    private const CURRENT = 'service.group_gate.current_message';

    /** @var array<string, list<string>> */
    private static array $beginnings = [];

    /**
     * The words of a message as the conversation keeps them, put together from its parts: a short mark of what it
     * answers, its own text or what it was (a sticker, a photo), a forwarded text in its frame, what the member's voice
     * said and the lines of the files with their paths — without what the files say. Where several people write, the
     * words begin with who wrote them: messages of different people are joined into one.
     *
     * spec: brief/agent-loop.md#слова-человека
     * ref: references/hermes-agent/agent/session_persistence.py@e96221fa:L94-L104 (durable_user_row_content) — hermes
     *      keeps the words of the person as the message; here the text the model got stays, the words lie beside it
     *
     * @param string $said the text of the message without any header
     * @param string $files what the application told the model of its files
     */
    public static function said(IncomingMessage $message, string $said, string $files, string $botId, ?int $run = null): string {
        $files = trim(self::unframed($files));
        $said = trim($said);
        if ($said === '' && $files === '') {
            $said = MessageMeta::content($message);
        } elseif ($said !== '' && $message->forwarded) {
            $said = UntrustedWrapper::wrap('forwarded', (MessageMeta::forward($message) ?? '') . ":\n" . $said);
        }
        $reply = MessageMeta::reply($message, $botId, $run, true);
        $words = ($reply === null ? '' : '[' . $reply . "]\n") . trim($said . "\n\n" . $files);
        $author = $message->isPrivateChat ? '' : MessageMeta::inline($message->displayName ?? $message->userName ?? $message->userId, 64) . ': ';
        return SecretMasker::mask($author . $words);
    }

    /** The words of the person; '' — there are none. */
    public static function of(string $content): string {
        if (self::isNote($content)) {
            return '';
        }
        $content = self::unheaded(self::untalked($content));
        // a block of outside data may stand before the person's words as well as after them; one left open hides the rest
        $content = self::unframed($content);
        // ref: references/hermes-dreaming/skills/dreaming/scripts/dream.py@46d2f9e:L1168-L1176 (REPLY_QUOTE_RE),
        //      L1832-L1834 (_own_words) — the message a person answers is left out. The header names the message by its
        //      number and quotes the answered one in «…»; the quote ends at its mark before "]", not at a "]" inside it
        //      several messages may have been joined into one: each of them begins after an empty line
        $content = preg_replace('~(^|\n\n)\s*\[(?=[^\]\n«]*#\d)(?:[^\]\n«]|«.*?»)*\]\s*~su', '$1', $content) ?? $content;
        return trim(self::withoutBlocks($content));
    }

    /** What people said in a note: a note kept before its words were is read by its text, data from outside is nobody's. */
    public static function ofNote(SteeringNote $note): string {
        return $note->words ?? ($note->kind === SteeringNoteKind::Member ? self::of($note->content) : '');
    }

    /** A text without the data from outside in it; a frame left open hides the rest. */
    private static function unframed(string $text): string {
        return preg_replace('~<untrusted-data\b.*?(?:</untrusted-data>|\z)~su', ' ', $text) ?? '';
    }

    /**
     * The same for a reader that needs to know who speaks and what of: the headers and the data of files stay, the
     * application's own blocks, the facts of memory and the observed talk of a group go.
     */
    public static function inContext(string $content): string {
        if (self::isNote($content)) {
            return '';
        }
        $content = self::untalked($content);
        $content = preg_replace('~<untrusted-data source="(?:memory|group-chat)">.*?</untrusted-data>~su', '', $content) ?? $content;
        return trim(self::withoutBlocks($content));
    }

    /** A message without the observed talk of the group before it. */
    private static function untalked(string $content): string {
        $rest = preg_replace('~^<untrusted-data source="group-chat">.*?</untrusted-data>\s*~su', '', $content) ?? $content;
        foreach ($rest === $content ? [] : self::beginnings([self::CURRENT]) as $mark) {
            if (str_starts_with($rest, $mark)) {
                return ltrim(substr($rest, strlen($mark)));
            }
        }
        return $rest;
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
