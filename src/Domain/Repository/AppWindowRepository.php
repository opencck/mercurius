<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * The windows of the client app of members, the same on every device of a member: each kept as the text the caller
 * checked and bounded (AppWindows), in its order.
 *
 * spec: brief/client-app.md#окна-приложения
 */
interface AppWindowRepository {
    /** @return list<array{id: string, data: string}> in their order */
    public function list(int $memberId): array;

    /** Keeps a window (the last one wins). */
    public function put(int $memberId, string $id, string $data, int $sort): void;

    /** Forgets a window and the layouts of its consoles; false — there was none. */
    public function remove(int $memberId, string $id): bool;
}
