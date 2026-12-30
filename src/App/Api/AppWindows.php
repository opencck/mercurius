<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Mercurius\Device\RpcError;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\AppWindowRepository;

/**
 * The windows of the client app of a member, kept on the server so they are the same on every device of the member
 * (decision of the owner of the agent): what each shows — its view, its project, the tabs of its chats and the one
 * open — and where it stands — the screen it was on (its frame on the desktop) and its place there in shares of that
 * screen, so a window comes back on the same screen, or on another one in the same proportions. 'main' is the first
 * window, and each device has its own: two of them at once show different projects, and a client that takes the first
 * window of another device for its own closes its tabs. A window is checked as untrusted data: a tab of a chat the member does not read is not kept.
 *
 * spec: brief/client-app.md#окна-приложения
 * ref: references/hermes-agent/apps/desktop/electron/main.ts@e96221fa:L11948-L12080 (sessionWindows) — a window of a
 *      chat of its own, one per chat; here a window holds tabs of chats and consoles, moved between windows
 */
final class AppWindows {
    public const MAIN = 'main';
    /** windows of a member */
    public const MAX_WINDOWS = 16;
    /** tabs of chats of a window */
    public const MAX_TABS = 64;
    public const VIEWS = ['chat', 'console'];
    private const ID = '/^[a-z0-9-]{1,32}$/D';
    /** a frame of a screen in pixels of the desktop */
    private const PIXELS = 100_000;

    public function __construct(
        private readonly AppWindowRepository $windows,
        private readonly AppChats $chats,
    ) {}

    /** Whether a text names a window. */
    public static function valid(string $id): bool {
        return preg_match(self::ID, $id) === 1;
    }

    /**
     * The windows of the member for one of their devices, in their order, each without the tabs of chats the member no longer reads.
     *
     * @return list<array<string, mixed>>
     */
    public function list(Member $m, int $device): array {
        $out = [];
        foreach ($this->windows->list($m->id) as $row) {
            if ($row['id'] === self::mainOf($device)) {
                $row['id'] = self::MAIN;
            } elseif (!self::shared($row['id'])) {
                continue;
            }
            try {
                /** @var mixed $data */
                $data = json_decode($row['data'], true, 16, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                continue;
            }
            $window = is_array($data) ? $this->checked($m, ['id' => $row['id']] + $data) : null;
            if ($window !== null) {
                $out[] = $window;
            }
        }
        return $out;
    }

    /**
     * Keeps a window as the member's device says it is; returns it as kept.
     *
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     * @throws RpcError
     */
    public function put(Member $m, int $device, array $p): array {
        $window = $this->checked($m, $p) ?? throw new RpcError('window', AppProtocol::INVALID_PARAMS);
        $data = $window;
        unset($data['id']);
        $text = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if ($window['id'] === self::MAIN) {
            $this->windows->put($m->id, self::mainOf($device), $text, 0);
            return $window;
        }
        $known = array_values(array_filter(array_column($this->windows->list($m->id), 'id'), self::shared(...)));
        if (!in_array($window['id'], $known, true) && count($known) >= self::MAX_WINDOWS) {
            throw new RpcError('windows: at most ' . self::MAX_WINDOWS, AppProtocol::INVALID_PARAMS);
        }
        $at = array_search($window['id'], $known, true);
        $sort = $at === false ? count($known) + 1 : $at + 1;
        $this->windows->put($m->id, $window['id'], $text, $sort);
        return $window;
    }

    /** The key the first window of a device is kept under: no client may name it, and a record without a device is not read. */
    private static function mainOf(int $device): string {
        return self::MAIN . '@' . $device;
    }

    /** Whether a kept window is one for every device of the member: any but the first ones. */
    private static function shared(string $key): bool {
        return $key !== self::MAIN && self::valid($key);
    }

    /** Forgets a window of the member; the first one stays. */
    public function remove(Member $m, string $id): bool {
        if (!self::valid($id) || $id === self::MAIN) {
            return false;
        }
        return $this->windows->remove($m->id, $id);
    }

    /** @var (\Closure(Member, string): bool)|null whether a member sees a context of jobs */
    private ?\Closure $jobs = null;

    /**
     * spec: brief/client-app.md#задания-и-службы-в-приложении — a panel of jobs is a tab of a window too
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
     * A window as it may be kept, or null: its id, its view, its project, the tabs of chats the member reads, the one
     * open among them and its place.
     *
     * @param array<array-key, mixed> $p
     * @return ?array{id: string, view: string, project: ?int, chats: list<string>, active: ?string, place: ?array{screen: array{x: int, y: int, w: int, h: int}, x: float, y: float, w: float, h: float, maximized: bool}}
     */
    private function checked(Member $m, array $p): ?array {
        $id = isset($p['id']) && is_string($p['id']) ? $p['id'] : '';
        $view = isset($p['view']) && is_string($p['view']) ? $p['view'] : 'chat';
        $project = isset($p['project']) && is_int($p['project']) && $p['project'] > 0 ? $p['project'] : null;
        if (!self::valid($id) || !in_array($view, self::VIEWS, true) || (isset($p['project']) && $project === null)) {
            return null;
        }
        $chats = [];
        $given = isset($p['chats']) && is_array($p['chats']) ? array_slice($p['chats'], 0, self::MAX_TABS) : [];
        /** @var mixed $chat */
        foreach ($given as $chat) {
            if (is_string($chat) && strlen($chat) <= AppPanes::bound($chat, 200) && !in_array($chat, $chats, true) && $this->readable($m, $chat)) {
                $chats[] = $chat;
            }
        }
        $active = isset($p['active']) && is_string($p['active']) && in_array($p['active'], $chats, true) ? $p['active'] : null;
        return [
            'id' => $id,
            'view' => $view,
            'project' => $project,
            'chats' => $chats,
            'active' => $active,
            'place' => self::place($p['place'] ?? null),
        ];
    }

    /**
     * Where a window stands: the frame of its screen in pixels of the desktop and its place on it in shares (0..1).
     *
     * @return ?array{screen: array{x: int, y: int, w: int, h: int}, x: float, y: float, w: float, h: float, maximized: bool}
     */
    private static function place(mixed $v): ?array {
        if (!is_array($v) || !is_array($v['screen'] ?? null)) {
            return null;
        }
        $screen = [];
        foreach (['x', 'y', 'w', 'h'] as $k) {
            /** @var mixed $n */
            $n = $v['screen'][$k] ?? null;
            if (!is_int($n) || abs($n) > self::PIXELS || (in_array($k, ['w', 'h'], true) && $n < 1)) {
                return null;
            }
            $screen[$k] = $n;
        }
        $share = [];
        foreach (['x', 'y', 'w', 'h'] as $k) {
            /** @var mixed $n */
            $n = $v[$k] ?? null;
            if (!is_int($n) && !is_float($n)) {
                return null;
            }
            $share[$k] = round(max(0.0, min(1.0, (float) $n)), 4);
        }
        if ($share['w'] < 0.05 || $share['h'] < 0.05) {
            return null;
        }
        return ['screen' => $screen, ...$share, 'maximized' => ($v['maximized'] ?? false) === true];
    }
}
