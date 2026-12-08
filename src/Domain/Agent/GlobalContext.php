<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * The global context: the shared context of the owners of the agent. One name for every place that keeps it — a
 * conversation, a connection and an install of MCP, a door of a machine, the inheritance of secrets, the effort of
 * thinking, the policy of a run — so a check of "only an owner of the agent" meets the same word everywhere.
 *
 * spec: brief/participants.md#контекст-беседы-в-личном-чате
 */
final class GlobalContext {
    public const NAME = 'global';

    /** The word the stored contexts had before; read from what a person types only. */
    public const OLD_NAME = 'owners';
}
