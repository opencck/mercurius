<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use RuntimeException;

/**
 * A refusal of the service of app chats, with a reason the client app shows: not_found — no such chat for this member
 * (a foreign chat looks the same), forbidden — the member sees the chat but may not do this, project — a shared chat
 * without a project or a project the member does not see, limit — a bound is reached, title — an empty or too long title, layout — a layout of panes that is not one, path — a path of a project folder that is not one, folder — a folder cannot be read, file — there is no such file, nodes — the open
 * nodes of the list that are not a set of them, busy — the agent works in the chat now, machine — the machine the files lie on is not on the line.
 *
 * spec: brief/client-app.md#чаты-клиентского-приложения
 */
final class AppChatError extends RuntimeException {
    public const NOT_FOUND = 'not_found';
    public const FORBIDDEN = 'forbidden';
    public const PROJECT = 'project';
    public const LIMIT = 'limit';
    public const TITLE = 'title';
    public const LAYOUT = 'layout';
    public const PATH = 'path';
    public const FOLDER = 'folder';
    public const FILE = 'file';
    public const NODES = 'nodes';
    public const BUSY = 'busy';
    public const MACHINE = 'machine';

    /** @param self::NOT_FOUND|self::FORBIDDEN|self::PROJECT|self::LIMIT|self::TITLE|self::LAYOUT|self::PATH|self::FOLDER|self::FILE|self::NODES|self::BUSY|self::MACHINE $reason */
    public function __construct(public readonly string $reason) {
        parent::__construct(sprintf('App chat: %s', $reason));
    }
}
