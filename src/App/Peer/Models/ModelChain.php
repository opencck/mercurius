<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer\Models;

use Closure;
use Revolt\EventLoop\FiberLocal;

/**
 * The path of the call of a model a neighbour made here: the fingerprints of the agents it went through. A model of
 * another neighbour called for it takes the path further, so a link that sees itself in it refuses the loop; the path
 * goes only up, to the givers. It lives with the fiber that serves the call, as the call goes through the router of
 * models and the clients of the providers.
 *
 * spec: brief/network.md#цепочки-моделей
 */
final class ModelChain {
    /** @var FiberLocal<list<string>>|null */
    private static ?FiberLocal $path = null;

    /** @return list<string> */
    private static function none(): array {
        return [];
    }

    /**
     * Runs $fn with the path of the call it serves.
     *
     * @template T
     * @param list<string> $path
     * @param Closure(): T $fn
     * @return T
     */
    public static function within(array $path, Closure $fn): mixed {
        $local = self::local();
        $before = $local->get();
        $local->set($path);
        try {
            return $fn();
        } finally {
            $local->set($before);
        }
    }

    /** @return list<string> the path of the call being served; [] — a call of this agent itself */
    public static function path(): array {
        return self::local()->get();
    }

    /** @return FiberLocal<list<string>> */
    private static function local(): FiberLocal {
        if (self::$path === null) {
            /** @var FiberLocal<list<string>> $local */
            $local = new FiberLocal(self::none(...));
            self::$path = $local;
        }
        return self::$path;
    }
}
