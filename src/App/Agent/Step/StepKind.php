<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Step;

use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Mcp\McpTool;
use OpenCCK\Domain\Agent\DangerClass;

/**
 * What a step of a run did, by the tool it called: the client words the line and the summary by it. A tool without a
 * line here is told by its danger class: a read reads, what cannot be taken back acts outside, the rest is `other`.
 *
 * spec: brief/client-app.md#подробности-шага
 */
enum StepKind: string {
    case Read = 'read';
    case Search = 'search';
    case Edit = 'edit';
    case Command = 'command';
    case Send = 'send';
    case Delegate = 'delegate';
    case Other = 'other';

    private const OF = [
        'write_file' => self::Edit, 'file_write' => self::Edit, 'skill_save' => self::Edit, 'machine_write' => self::Edit, 'machine_edit' => self::Edit,
        'run_command' => self::Command, 'git' => self::Command, 'ssh_run' => self::Command, 'machine_run' => self::Command, 'sql_query' => self::Command,
        'search_files' => self::Search, 'web_search' => self::Search, 'memory_search' => self::Search, 'history_search' => self::Search, 'experience_search' => self::Search,
        'delegate_task' => self::Delegate, 'peer_delegate' => self::Delegate, 'peer_orchestrate' => self::Delegate,
        'send_message' => self::Send, 'send_file' => self::Send, 'send_content' => self::Send, 'ask_choice' => self::Send, 'public_channel_post' => self::Send, 'own_messages' => self::Send, 'peer_call' => self::Send,
        'job_create' => self::Send, 'job_manage' => self::Send,
        'todo_list' => self::Other,
    ];

    /** @param array<string, mixed> $args */
    public static function of(Tool $tool, string $name, array $args, DangerClass $danger): self {
        if ($name === 'machine_file' || $name === 'memory_file') {
            return $danger === DangerClass::Read ? self::Read : self::Edit;
        }
        return self::OF[$name] ?? match (true) {
            $tool instanceof McpTool => self::Other,
            $danger === DangerClass::Read => self::Read,
            $danger === DangerClass::Irreversible => self::Send,
            default => self::Other,
        };
    }

    /** What similar steps are counted under: the server of an MCP, the tool when there is no better word, else the kind. */
    public function group(Tool $tool, string $name): string {
        return match (true) {
            $tool instanceof McpTool => 'mcp:' . $tool->server(),
            $this === self::Other => 'tool:' . $name,
            default => $this->value,
        };
    }

    /**
     * Whether a finished step may go into one line with its neighbours: it only looked or tried something, nobody had to
     * allow it and nothing outside changed. What changed the world or asks for attention stays a line.
     *
     * spec: brief/client-app.md#шаги-в-консоли
     */
    public function folds(DangerClass $danger, bool $failed, bool $approved): bool {
        return !$failed && !$approved && $danger !== DangerClass::Irreversible && !in_array($this, [self::Edit, self::Send, self::Delegate], true);
    }
}
