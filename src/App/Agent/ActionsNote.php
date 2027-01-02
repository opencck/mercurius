<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolSearch;
use OpenCCK\App\Service\MessageMeta;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\StoredToolCall;
use OpenCCK\Domain\Agent\ToolCallStatus;

use function Mercurius\I18n\t;

/**
 * What the run did, in words of the application. Only a call that began counts as done: a refused one stands apart.
 * The last actions that reach someone outside or cannot be undone are named with whom they were for and how they
 * ended; the rest goes by number. No text of a result is here: it may come from outside, and the note is the word of the
 * application.
 *
 * spec: brief/agent-loop.md#заметка-о-действиях
 * ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L938-L948 (_SYNTHETIC_USER_ROW_PREFIXES) — a line of
 *      the application is known by its beginning; there is no list of done actions in hermes, the contents are our own
 */
final class ActionsNote {
    /** actions named one by one, the last of them */
    private const NAMED = 10;
    /** files named by their paths */
    private const FILES = 10;
    private const ADDRESSEE = 120;

    /**
     * @param list<StoredToolCall> $calls in the order they began
     * @param \Closure(string): ?Tool $toolOf
     * @return string '' — nothing but reads
     */
    public static function of(array $calls, \Closure $toolOf): string {
        $named = [];
        $files = [];
        $commands = 0;
        $others = [];
        $refused = [];
        foreach ($calls as $call) {
            if ($call->danger === DangerClass::Read || $call->args === null) {
                continue;
            }
            $name = self::name($call);
            $tool = $toolOf($name);
            if (!$call->started) {
                $refused[$name] = ($refused[$name] ?? 0) + 1;
                continue;
            }
            /** @var mixed $path */
            $path = $call->args['path'] ?? null;
            if ($call->danger === DangerClass::Irreversible) {
                $named[] = self::line($name, $call, $tool);
            } elseif (isset($call->args['command'])) {
                $commands++;
            } elseif (is_string($path) && $path !== '') {
                $files[self::inert($path)] = true;
            } elseif ($tool instanceof GrantKeyed) {
                $named[] = self::line($name, $call, $tool);
            } else {
                $others[$name] = ($others[$name] ?? 0) + 1;
            }
        }
        $did = array_slice($named, -self::NAMED);
        if (count($named) > self::NAMED) {
            array_unshift($did, sprintf(t('agent.actions_note.earlier'), count($named) - self::NAMED));
        }
        if ($files !== []) {
            $paths = array_map(strval(...), array_keys($files));
            $more = count($paths) > self::FILES ? ', ' . sprintf(t('agent.actions_note.more'), count($paths) - self::FILES) : '';
            $did[] = sprintf(t('agent.actions_note.files'), implode(', ', array_slice($paths, -self::FILES)) . $more);
        }
        if ($commands > 0) {
            $did[] = sprintf(t('agent.actions_note.commands'), $commands);
        }
        array_push($did, ...self::counted($others));
        $parts = [];
        if ($did !== []) {
            $parts[] = sprintf(t('agent.actions_note.started'), implode('; ', $did));
        }
        if ($refused !== []) {
            $parts[] = sprintf(t('agent.actions_note.not_done'), implode('; ', self::counted($refused)));
        }
        return $parts === [] ? '' : sprintf(t('agent.agent_loop.actions_note'), implode('. ', $parts));
    }

    /**
     * What a run did outside or for good, for the log of a job: the run may say nothing about it, the log does.
     *
     * spec: brief/scheduler.md#молчание-задания
     *
     * @param list<StoredToolCall> $calls
     * @param \Closure(string): ?Tool $toolOf
     * @return string '' — nothing of the kind
     */
    public static function outward(array $calls, \Closure $toolOf): string {
        $named = [];
        $refused = [];
        foreach ($calls as $call) {
            $name = self::name($call);
            $tool = $call->args === null ? null : $toolOf($name);
            if ($call->danger === DangerClass::Read || $call->args === null || ($call->danger !== DangerClass::Irreversible && (!$tool instanceof GrantKeyed || isset($call->args['command'])))) {
                continue;
            }
            if ($call->started) {
                $named[] = self::line($name, $call, $tool);
            } else {
                $refused[$name] = ($refused[$name] ?? 0) + 1;
            }
        }
        $did = array_slice($named, -self::NAMED);
        if (count($named) > self::NAMED) {
            array_unshift($did, sprintf(t('agent.actions_note.earlier'), count($named) - self::NAMED));
        }
        return implode('. ', array_filter([implode('; ', $did), $refused === [] ? '' : sprintf(t('agent.actions_note.not_done'), implode('; ', self::counted($refused)))], static fn(string $p): bool => $p !== ''));
    }

    /**
     * Whether the run did anything of this danger or a greater one: a refused call is no action.
     *
     * @param list<StoredToolCall> $calls
     */
    public static function acted(array $calls, DangerClass $least = DangerClass::Write): bool {
        foreach ($calls as $call) {
            if ($call->started && $call->danger !== DangerClass::Read && ($least !== DangerClass::Irreversible || $call->danger === DangerClass::Irreversible)) {
                return true;
            }
        }
        return false;
    }

    private static function line(string $name, StoredToolCall $call, ?Tool $tool): string {
        $args = $call->args ?? [];
        $whom = $tool instanceof GrantKeyed ? $tool->describe($args) : (string) json_encode(SecretMasker::maskArgs($args), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $outcome = match ($call->status) {
            ToolCallStatus::Done => 'done',
            ToolCallStatus::Failed, ToolCallStatus::Denied => 'failed',
            ToolCallStatus::Interrupted => 'interrupted',
            default => 'running',
        };
        return sprintf(t('agent.actions_note.line'), $name, self::inert($whom), t('agent.actions_note.' . $outcome));
    }

    /** Words of a call as one line that cannot close the note or its quotes. */
    private static function inert(string $text): string {
        return strtr(MessageMeta::inline(SecretMasker::mask($text), self::ADDRESSEE), ['[' => '(', ']' => ')', '«' => '"', '»' => '"', '“' => '"', '”' => '"', '<' => '‹', '>' => '›']);
    }

    /** The tool a call was for: one made through the bridge is kept under the name of the bridge. */
    private static function name(StoredToolCall $call): string {
        if ($call->name !== ToolSearch::CALL) {
            return $call->name;
        }
        /** @var mixed $wire */
        $wire = json_decode($call->argumentsJson, true);
        /** @var array<string, mixed> $wire */
        $wire = is_array($wire) ? $wire : [];
        $target = ToolSearch::unwrap($wire);
        return is_array($target) ? $target['name'] : $call->name;
    }

    /**
     * @param array<string, int> $numbers
     * @return list<string>
     */
    private static function counted(array $numbers): array {
        return array_map(static fn(string $name, int $n): string => $name . ' ×' . $n, array_keys($numbers), array_values($numbers));
    }
}
