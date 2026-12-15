<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\AppSidebarNodeRepository;

/**
 * The open nodes of the list of chats of a member (sidebar nodes): which projects and archives are unfolded on the left
 * of the chat view, the same on every device of the member, as the layout of the console panes is. Only explicit
 * choices are kept — a node without one takes the default of the client — so a default that changes does not turn a
 * choice over. A node of a project the member no longer sees is left out when the nodes are given back.
 *
 * spec: brief/client-app.md#вид-чат
 * ref: references/hermes-agent/apps/desktop/src/store/layout.ts@e96221fa:L162-L186 ($sidebarWorkspaceNodeOpen) — явный выбор «раскрыт / свёрнут» на узел, а не отличие от умолчания; отступление: на сервере, одно на все устройства участника
 */
final class AppSidebarNodes {
    public const MAX_NODES = 500;
    private const KEY = '/^(none|project:[1-9][0-9]{0,9}|archive:(none|[1-9][0-9]{0,9}))$/D';

    public function __construct(
        private readonly AppSidebarNodeRepository $nodes,
        private readonly AppChats $chats,
    ) {}

    /**
     * The nodes of the member and their version (0 — never kept); nodes of projects the member does not see are left out.
     *
     * @return array{nodes: array<string, bool>, version: int}
     */
    public function get(Member $m): array {
        $row = $this->nodes->get($m->id);
        if ($row === null) {
            return ['nodes' => [], 'version' => 0];
        }
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($row['nodes'], true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['nodes' => [], 'version' => $row['version']];
        }
        $nodes = [];
        foreach (is_array($decoded) ? $decoded : [] as $key => $open) {
            if (!is_string($key) || !is_bool($open) || preg_match(self::KEY, $key) !== 1) {
                continue;
            }
            $project = self::projectOf($key);
            if ($project === null || $this->chats->readsProject($m, $project)) {
                $nodes[$key] = $open;
            }
        }
        return ['nodes' => $nodes, 'version' => $row['version']];
    }

    /**
     * Keeps the nodes of the member; the last ones win. Each key is a node the client knows and each value a boolean,
     * up to {@see self::MAX_NODES}.
     *
     * @throws AppChatError nodes — not a set of nodes (the caller answers it as bad params)
     */
    public function put(Member $m, mixed $nodes): int {
        if (!is_array($nodes) || count($nodes) > self::MAX_NODES || (array_is_list($nodes) && $nodes !== [])) {
            throw new AppChatError(AppChatError::NODES);
        }
        foreach ($nodes as $key => $open) {
            if (!is_string($key) || !is_bool($open) || preg_match(self::KEY, $key) !== 1) {
                throw new AppChatError(AppChatError::NODES);
            }
        }
        return $this->nodes->put($m->id, json_encode((object) $nodes, JSON_THROW_ON_ERROR));
    }

    /** The project a node is of (a project or its archive); null — the chats without a project. */
    private static function projectOf(string $key): ?int {
        return preg_match('/^(?:project|archive):([1-9][0-9]*)$/D', $key, $match) === 1 ? (int) $match[1] : null;
    }
}
