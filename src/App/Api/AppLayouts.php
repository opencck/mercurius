<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\AppLayoutRepository;
use Psr\Log\LoggerInterface;

/**
 * The layout of the console panes of a member in a project, kept on the server so it is the same on every device of
 * the member. The server knows only its envelope — the schema of the client, the panes and the chat of each — and keeps
 * the tree of the panes as the client gave it, within a bound. A pane of a chat the member no longer reads is dropped
 * when the layout is given back; the client rebuilds its tree without it.
 *
 * spec: brief/client-app.md#раскладка-панелей
 */
final class AppLayouts {
    /** bytes of a layout as JSON */
    public const MAX_BYTES = 65_536;
    public const MAX_PANES = 64;
    public const MAX_SCHEMA = 1000;
    private const PANE_ID = '/^[A-Za-z0-9_-]{1,64}$/D';
    /** the zoom of a pane, percent */
    public const MIN_ZOOM = 50;
    public const MAX_ZOOM = 200;

    public function __construct(
        private readonly AppLayoutRepository $layouts,
        private readonly AppChats $chats,
        private readonly LoggerInterface $logger,
    ) {}

    /** @var (\Closure(Member, string): bool)|null whether a member sees a context of jobs */
    private ?\Closure $jobs = null;

    /**
     * spec: brief/client-app.md#задания-и-службы-в-приложении — a panel of jobs is kept in the layout as `jobs:<context>`
     *
     * @param \Closure(Member, string): bool $jobs
     */
    public function useJobs(\Closure $jobs): void {
        $this->jobs = $jobs;
    }

    /**
     * A chat the member reads, or a panel of a context they see: jobs, daemons, skills, MCP, subagents, browser tabs, machines or files of it, or one of its files.
     *
     * spec: brief/client-app.md#задания-и-службы-в-приложении
     */
    private function readable(Member $m, string $chat): bool {
        $context = AppPanes::contextOf($chat);
        if ($context !== null) {
            return $this->jobs !== null && ($this->jobs)($m, $context);
        }
        return $this->chats->canRead($m, $chat);
    }

    /**
     * The layout of a project (null — chats without a project) and its version; panes of chats the member does not
     * read are left out and named in `dropped`.
     *
     * @return array{layout: array{schema: int, panes: list<array{id: string, chat: string, zoom?: int}>, tree: array<array-key, mixed>}|null, version: int, dropped: list<string>}
     * @throws AppChatError not_found when the member has no access to the project
     */
    public function get(Member $m, ?int $project, string $window = AppWindows::MAIN): array {
        $this->project($m, $project, 'layout.get');
        // spec: brief/client-app.md#окна-приложения — a layout of each window of the client app
        $row = $this->layouts->get($m->id, $project ?? 0, $window);
        if ($row === null) {
            return ['layout' => null, 'version' => 0, 'dropped' => []];
        }
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($row['layout'], true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['layout' => null, 'version' => $row['version'], 'dropped' => []];
        }
        if (!is_array($decoded) || !is_array($decoded['panes'] ?? null)) {
            return ['layout' => null, 'version' => $row['version'], 'dropped' => []];
        }
        $panes = [];
        $dropped = [];
        /** @var mixed $pane */
        foreach ($decoded['panes'] as $pane) {
            /** @var mixed $id */
            $id = is_array($pane) ? ($pane['id'] ?? null) : null;
            /** @var mixed $chat */
            $chat = is_array($pane) ? ($pane['chat'] ?? null) : null;
            if (!is_string($id) || !is_string($chat)) {
                continue;
            }
            if ($this->readable($m, $chat)) {
                /** @var mixed $zoom */
                $zoom = is_array($pane) ? ($pane['zoom'] ?? null) : null;
                $kept = ['id' => $id, 'chat' => $chat];
                if (self::zoom($zoom)) {
                    $kept['zoom'] = $zoom;
                }
                $panes[] = $kept;
            } else {
                $dropped[] = $id;
            }
        }
        /** @var mixed $schema */
        $schema = $decoded['schema'] ?? null;
        /** @var mixed $tree */
        $tree = $decoded['tree'] ?? null;
        $layout = ['schema' => is_int($schema) ? $schema : 1, 'panes' => $panes, 'tree' => is_array($tree) ? $tree : []];
        return ['layout' => $layout, 'version' => $row['version'], 'dropped' => $dropped];
    }

    /**
     * Keeps the layout of a project; the last one wins. The envelope is checked: a schema from 1, panes with an id, a chat
     * and, when set, a zoom within the bounds, a tree as an object, all of it within the bound. A pane of what the
     * member does not read is left out.
     *
     * @param mixed $layout
     * @throws AppChatError not_found (project), title (the layout
     *     itself is wrong — the caller answers it as bad params)
     */
    public function put(Member $m, ?int $project, mixed $layout, string $window = AppWindows::MAIN): int {
        $this->project($m, $project, 'layout.put');
        if (!is_array($layout)) {
            throw new AppChatError(AppChatError::LAYOUT);
        }
        if (array_is_list($layout) && $layout !== []) {
            throw new AppChatError(AppChatError::LAYOUT);
        }
        /** @var mixed $schema */
        $schema = $layout['schema'] ?? null;
        /** @var mixed $panes */
        $panes = $layout['panes'] ?? null;
        /** @var mixed $tree */
        $tree = $layout['tree'] ?? null;
        if (!is_int($schema) || $schema < 1 || $schema > self::MAX_SCHEMA || !is_array($panes) || !array_is_list($panes)
            || count($panes) > self::MAX_PANES || !is_array($tree) || array_is_list($tree) && $tree !== []) {
            throw new AppChatError(AppChatError::LAYOUT);
        }
        $clean = [];
        $ids = [];
        $left = [];
        /** @var mixed $pane */
        foreach ($panes as $pane) {
            /** @var mixed $id */
            $id = is_array($pane) ? ($pane['id'] ?? null) : null;
            /** @var mixed $chat */
            $chat = is_array($pane) ? ($pane['chat'] ?? null) : null;
            if (!is_string($id) || preg_match(self::PANE_ID, $id) !== 1 || isset($ids[$id]) || !is_string($chat) || (strlen($chat) > 80 && !str_starts_with($chat, 'file:'))) {
                throw new AppChatError(AppChatError::LAYOUT);
            }
            $ids[$id] = true;
            if (!$this->readable($m, $chat)) {
                // one such pane must not keep the others from being kept: it is left out, as when the layout is given back
                $left[] = explode(':', $chat, 2)[0];
                continue;
            }
            $zoomed = is_array($pane) && array_key_exists('zoom', $pane);
            /** @var mixed $zoom */
            $zoom = $zoomed ? $pane['zoom'] : null;
            if ($zoomed && !self::zoom($zoom)) {
                throw new AppChatError(AppChatError::LAYOUT);
            }
            $kept = ['id' => $id, 'chat' => $chat];
            if ($zoomed) {
                $kept['zoom'] = $zoom;
            }
            $clean[] = $kept;
        }
        if ($left !== []) {
            $this->logger->notice('Panes left out of an app layout', ['member' => $m->id, 'project' => $project, 'panes' => array_values(array_unique($left))]);
        }
        try {
            $text = json_encode(['schema' => $schema, 'panes' => $clean, 'tree' => $tree], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 64);
        } catch (\JsonException) {
            throw new AppChatError(AppChatError::LAYOUT);
        }
        if (strlen($text) > self::MAX_BYTES) {
            throw new AppChatError(AppChatError::LAYOUT);
        }
        return $this->layouts->put($m->id, $project ?? 0, $text, $schema, $window);
    }

    /**
     * The zoom of a pane as the member set it: one for all their devices, kept with the pane.
     *
     * @psalm-assert-if-true int $zoom
     * @phpstan-assert-if-true int $zoom
     */
    private static function zoom(mixed $zoom): bool {
        return is_int($zoom) && $zoom >= self::MIN_ZOOM && $zoom <= self::MAX_ZOOM;
    }

    /** @throws AppChatError */
    private function project(Member $m, ?int $project, string $action): void {
        if ($project !== null && !$this->chats->readsProject($m, $project)) {
            $this->logger->notice('App layout refused', ['member' => $m->id, 'project' => $project, 'action' => $action, 'reason' => 'not_found']);
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
    }
}
