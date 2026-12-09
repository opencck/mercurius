<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * The work context: on whose behalf and within whose bounds a run works — a member, a project or the owners of the
 * agent together. It fixes the folder, the secrets, the MCP and the memory file of the run. One string form for every
 * place that keeps it — a conversation, a connection and an install of MCP, a door of a machine, the inheritance of
 * secrets, the effort of thinking, the policy of a run — so a check of "only an owner of the agent" meets the same
 * word everywhere: `global`, `member:<id>`, `project:<id>`.
 *
 * spec: brief/agent-loop.md#папка-контекста
 */
final class WorkContext {
    /** The shared context of the owners of the agent. */
    public const GLOBAL = 'global';

    /** The word the stored contexts had before; read from what a person types only. */
    public const OLD_GLOBAL = 'owners';

    /** The context of a member's own work. */
    public static function member(int $id): string {
        return 'member:' . $id;
    }

    /** The context of a project; the id may come as typed. */
    public static function project(int|string $id): string {
        return 'project:' . $id;
    }

    private function __construct() {}
}
