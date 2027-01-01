<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use OpenCCK\App\Machine\MachineLine;
use OpenCCK\App\Skill\SkillIndex;
use OpenCCK\Domain\Agent\ChangeNotice;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\ChangeNoticeRepository;

use function Mercurius\I18n\t;

/**
 * The notes on machines and skills after the words of a turn. Both change in the middle of a conversation while its
 * prompt stays: the message tells only what differs from what the conversation was told, and tells it again when a
 * compaction took the message with it.
 *
 * spec: brief/agent-loop.md#объявления-изменений
 * ref: references/hermes-agent/agent/skills_index_delta.py@e96221fa:L102-L138 (stage_skills_index_note) — one note with
 *      the whole difference to the list in the prompt, sent only when the difference changed; what was told is kept in
 *      a table here, since it depends on the member and the history is read from a compaction on
 * ref: references/kimi-code/packages/agent-core-v2/src/features/reminder/reminderService.ts@a6ac07d:L189-L216 — after a
 *      compaction the insertions are asked for again
 */
final class ChangeNotices {
    public function __construct(private readonly ChangeNoticeRepository $store) {}

    /**
     * @param list<MachineLine> $lines the machines the run can work on now
     * @param int $upto the last message a compaction took
     * @param bool $shared others read the conversation: the note says whose machines they are
     * @return array{text: string, told: array<string, string>}|null null — nothing to say
     */
    public function machines(Member $member, int $conversationId, array $lines, int $upto, bool $shared): ?array {
        $before = $this->store->find($conversationId, $member->id, ChangeNotice::MACHINES);
        $known = $before->told ?? [];
        $now = $texts = [];
        foreach ($lines as $line) {
            $now['#' . $line->id] = $line->print() . ' ' . $line->name;
            $texts['#' . $line->id] = $line->text;
        }
        if ($now === []) {
            return $known === [] ? null : ['text' => t('machine.context.gone'), 'told' => []];
        }
        $lost = $before !== null && $known !== [] && $before->messageId <= $upto;
        if ($known === [] || $lost) {
            return ['text' => t($lost ? 'machine.context.again' : 'machine.context.head') . "\n" . self::data($member, $shared, array_values($texts)), 'told' => $now];
        }
        $changes = [];
        foreach ($texts as $key => $text) {
            if (($known[$key] ?? null) !== $now[$key]) {
                $changes[] = sprintf(t(isset($known[$key]) ? 'machine.context.updated' : 'machine.context.added'), $text);
            }
        }
        foreach (array_diff_key($known, $now) as $key => $print) {
            $changes[] = sprintf(t('machine.context.removed'), (explode(' ', $print, 2)[1] ?? '') . ' (' . $key . ')');
        }
        return $changes === [] ? null : ['text' => t('machine.context.changed') . "\n" . self::data($member, $shared, $changes), 'told' => $now];
    }

    /**
     * @param string $prompt the system prompt of the conversation: it holds the index the conversation began with
     * @param string $index the index of the member now
     * @return array{text: string, told: array<string, string>}|null
     */
    public function skills(Member $member, int $conversationId, string $prompt, string $index, int $upto): ?array {
        $began = SkillIndex::parse($prompt);
        $now = SkillIndex::parse($index);
        $before = $this->store->find($conversationId, $member->id, ChangeNotice::SKILLS);
        $told = $lines = [];
        foreach ($now as $name => $skill) {
            if (isset($began[$name]) && SkillIndex::same($began[$name], $skill)) {
                continue;
            }
            $told[$name] = self::printOf($skill);
            $lines[] = sprintf(t(isset($began[$name]) ? 'skill.library.updated' : 'skill.library.added'), $name . ($skill['description'] === null ? '' : ': ' . $skill['description']) . ' [' . $skill['where'] . ']');
        }
        $removed = array_keys(array_diff_key($began, $now));
        foreach ($removed as $name) {
            $told[$name] = '';
        }
        $known = $before->told ?? [];
        if ($told === []) {
            return $known === [] ? null : ['text' => t('skill.library.same'), 'told' => []];
        }
        if ($before !== null && $before->messageId > $upto && self::alike($known, $told)) {
            return null;
        }
        if ($removed !== []) {
            $lines[] = sprintf(t('skill.library.removed'), implode(', ', $removed));
        }
        return ['text' => t('skill.library.delta') . "\n" . implode("\n", $lines), 'told' => $told];
    }

    /** @param array<string, string> $told */
    public function told(Member $member, int $conversationId, string $kind, array $told, int $messageId): void {
        $this->store->save($conversationId, $member->id, new ChangeNotice($kind, $told, $messageId));
    }

    /** @param list<string> $lines */
    private static function data(Member $member, bool $shared, array $lines): string {
        if ($shared) {
            $name = mb_substr(preg_replace('/[\p{C}]/u', '', $member->displayName ?? '') ?? '', 0, 60);
            array_unshift($lines, sprintf(t('machine.context.of_member'), $name === '' ? '#' . $member->id : $name));
        }
        return UntrustedWrapper::wrap('machines', implode("\n", $lines));
    }

    /**
     * The print of a skill: of its place, then of its description, '-' without one.
     *
     * @param array{description: ?string, where: string} $skill
     */
    private static function printOf(array $skill): string {
        $short = static fn(string $s): string => substr(hash('sha256', $s), 0, 16);
        return $short($skill['where']) . ':' . ($skill['description'] === null ? '-' : $short($skill['description']));
    }

    /**
     * The same difference, whichever descriptions a long index left out (SkillIndex::same).
     *
     * @param array<string, string> $a
     * @param array<string, string> $b
     */
    private static function alike(array $a, array $b): bool {
        if (array_diff_key($a, $b) !== [] || array_diff_key($b, $a) !== []) {
            return false;
        }
        foreach ($a as $name => $print) {
            $other = $b[$name] ?? '';
            // the same place, and a description left out on one of the sides
            $bare = strtok($print, ':') === strtok($other, ':') && (str_ends_with($print, ':-') || str_ends_with($other, ':-'));
            if ($print !== $other && !$bare) {
                return false;
            }
        }
        return true;
    }
}
