<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

/**
 * The panes of the client app that are no chat: a panel of a context, `<kind>:<context>`, and a file of a source,
 * `file:<view>:<source>:/<path>`. A layout and a window keep them where a chat stands, so both ask here which context
 * the member must see.
 *
 * spec: brief/client-app.md#вкладка-файла-и-редактор
 */
final class AppPanes {
    /** bytes of the pane of a file: the longest path and what stands before it */
    public const FILE_MAX = 1200;
    private const CONTEXT = '(?:member|project):\d{1,10}|global';

    /** The context of a pane; null — it is no panel and no file, or a wrong one. */
    public static function contextOf(string $pane): ?string {
        if (preg_match('/^(?:jobs|daemons|skills|mcp|subagents|browser|machines|files|commits):(' . self::CONTEXT . ')$/D', $pane, $p) === 1) {
            return $p[1];
        }
        if (strlen($pane) > self::FILE_MAX || preg_match('/^file:([a-z][a-z0-9.-]{0,139}):(?:sandbox|machine:\d{1,10}):(' . self::CONTEXT . '):\/(.*)$/sD', $pane, $p) !== 1) {
            return null;
        }
        // a commit or a comparison of the root repository has no path; else the path as the explorer takes it, written one way: the same file is the same pane
        return AppProjects::path($p[3]) === $p[3] && ($p[3] !== '' || str_starts_with($p[1], 'commit.') || str_starts_with($p[1], 'compare.')) ? $p[2] : null;
    }

    /** The longest text a pane may have: a file is named by its path, the rest is short. */
    public static function bound(string $pane, int $short): int {
        return str_starts_with($pane, 'file:') ? self::FILE_MAX : $short;
    }
}
