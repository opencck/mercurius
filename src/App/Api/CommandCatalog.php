<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use function Mercurius\I18n\t;

/**
 * The commands a member can type, for the hint of the input of the client app: name, arguments, a short description in
 * the member's language. A hint, not a right: every command checks the rights of the one who sends it, so a command
 * shown by mistake is refused as in Telegram. The test keeps the list in step with the chat service.
 *
 * spec: brief/client-app.md#изменение-командой
 */
final class CommandCatalog {
    /** name => [only for the agent owner, arguments] */
    public const COMMANDS = [
        'start' => [false, ''],
        'new' => [false, ''],
        'stop' => [false, ''],
        'context' => [false, '[private|owners|<project>]'],
        'ls' => [false, '[1-3]'],
        'link' => [false, '[code]'],
        'unlink' => [false, '<messenger>'],
        'project' => [false, '[name|new <name>|delete <name>|command]'],
        'mirror' => [false, '[on|off|auto] [place]'],
        'projects' => [false, ''],
        'jobs' => [false, '[command]'],
        'daemons' => [false, '[start|stop|restart|log|delete <number>]'],
        'runs' => [false, ''],
        'diff' => [false, '[number|file]'],
        'usage' => [false, '[period]'],
        'model' => [false, '[model|auto]'],
        'effort' => [false, '[level|auto]'],
        'autocompact' => [false, '[40%|400k|auto|reset]'],
        'models' => [true, '[rollback N | lists | add|remove|set|up|down <category> <models>]'],
        'skills' => [false, '[command]'],
        'skill' => [false, '<name> [command]'],
        'mcp' => [false, '[command]'],
        'machine' => [false, '[command]'],
        'machines' => [false, ''],
        'server' => [false, '<name> [command]'],
        'servers' => [false, ''],
        'sshkey' => [false, '[command]'],
        'secret' => [false, '<name> [value]'],
        'secrets' => [false, ''],
        'grants' => [false, '[command]'],
        'deny' => [false, '<what>'],
        'apikey' => [false, '[command]'],
        'stream' => [false, '<command>'],
        'streams' => [false, ''],
        'set' => [true, '<key> <value>'],
        'settings' => [true, '[group]'],
        'owner' => [true, '[command]'],
        'role' => [true, '<member> <role>'],
        'roles' => [true, '[command]'],
        'overview' => [true, ''],
        'doctor' => [true, ''],
        'restart' => [true, ''],
        'prompt' => [true, '[command]'],
        'proposals' => [true, ''],
        'memory' => [false, '[page|words]'],
        'words' => [true, '[command]'],
        'sleep' => [true, '[command]'],
        'consolidate' => [true, ''],
        'forget' => [false, '<number|all>'],
        'delegation' => [true, '[command]'],
        'peer' => [true, '<name> [command]'],
        'peers' => [true, ''],
        'export' => [true, '[what]'],
        'import' => [true, ''],
        'audit' => [true, ''],
        'hook' => [true, '[command]'],
        'probe' => [true, ''],
        'trace' => [true, '[id]'],
        'claude' => [true, '[command]'],
        'codex' => [true, '[command]'],
        'copilot' => [true, '[command]'],
        'gemini' => [true, '[key]'],
        'grok' => [true, '[command]'],
        'kilo' => [true, '[command]'],
        'kimi' => [true, '[command]'],
        'minimax' => [true, '[command]'],
        'antigravity' => [true, '[command]'],
        'app' => [false, ''],
    ];

    /** @return list<array{name: string, args: string, about: string}> */
    public static function for(bool $agentOwner): array {
        $out = [];
        foreach (self::COMMANDS as $name => [$ownerOnly, $args]) {
            if (!$ownerOnly || $agentOwner) {
                $out[] = ['name' => '/' . $name, 'args' => $args, 'about' => t('command.' . $name)];
            }
        }
        return $out;
    }
}
