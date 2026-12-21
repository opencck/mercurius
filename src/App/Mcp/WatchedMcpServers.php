<?php

declare(strict_types=1);

namespace OpenCCK\App\Mcp;

use Closure;
use OpenCCK\Domain\Mcp\McpConnection;
use OpenCCK\Domain\Repository\McpServerRepository;
use Throwable;

/**
 * The store of MCP connections that tells, after a change a person would see, in which context it happened: the
 * panels of MCP of the client app read their section again. A check of the connection that leaves its state and its
 * reason as they were tells nothing.
 *
 * spec: brief/client-app.md#события-панелей
 */
final class WatchedMcpServers implements McpServerRepository {
    /** @var list<Closure(string): void> */
    private array $watchers = [];

    public function __construct(private readonly McpServerRepository $inner) {}

    /** @param Closure(string): void $watcher told the context of a changed connection */
    public function watch(Closure $watcher): void {
        $this->watchers[] = $watcher;
    }

    public function add(string $context, string $name, string $url, ?string $secret): McpConnection {
        $made = $this->inner->add($context, $name, $url, $secret);
        $this->told($context);
        return $made;
    }

    public function find(string $context, string $name): ?McpConnection {
        return $this->inner->find($context, $name);
    }

    /** @return list<McpConnection> */
    public function all(): array {
        return $this->inner->all();
    }

    /** @return list<McpConnection> */
    public function inContext(string $context): array {
        return $this->inner->inContext($context);
    }

    public function update(string $context, string $name, string $state, ?string $toolsHash, string $reason = '', ?float $nextTry = null): ?McpConnection {
        $before = $this->inner->find($context, $name);
        $after = $this->inner->update($context, $name, $state, $toolsHash, $reason, $nextTry);
        if ($after !== null && ($before === null || $before->status !== $after->status || $before->note !== $after->note || $before->toolsHash !== $after->toolsHash)) {
            $this->told($context);
        }
        return $after;
    }

    public function remove(string $context, string $name): bool {
        $gone = $this->inner->remove($context, $name);
        if ($gone) {
            $this->told($context);
        }
        return $gone;
    }

    public function setAddress(string $context, string $name, string $url, ?string $secret): ?McpConnection {
        return $this->changed($context, $this->inner->setAddress($context, $name, $url, $secret));
    }

    public function setEntry(string $context, string $name, array $entry): ?McpConnection {
        return $this->changed($context, $this->inner->setEntry($context, $name, $entry));
    }

    public function setApproval(string $context, string $name, ?string $entryHash, ?int $by, ?array $entry = null): ?McpConnection {
        return $this->changed($context, $this->inner->setApproval($context, $name, $entryHash, $by, $entry));
    }

    public function asked(string $context, string $name): ?string {
        return $this->inner->asked($context, $name);
    }

    public function setAsked(string $context, string $name, string $entryHash): void {
        $this->inner->setAsked($context, $name, $entryHash);
    }

    public function setFilter(string $context, string $name, ?string $include, string $exclude): ?McpConnection {
        return $this->changed($context, $this->inner->setFilter($context, $name, $include, $exclude));
    }

    public function saveTools(string $context, string $name, string $listedBy, array $tools): void {
        $this->inner->saveTools($context, $name, $listedBy, $tools);
    }

    public function cachedTools(string $context, string $name, string $listedBy): ?array {
        return $this->inner->cachedTools($context, $name, $listedBy);
    }

    private function changed(string $context, ?McpConnection $connection): ?McpConnection {
        if ($connection !== null) {
            $this->told($context);
        }
        return $connection;
    }

    /** A watcher that fails never breaks the change. */
    private function told(string $context): void {
        foreach ($this->watchers as $watcher) {
            try {
                $watcher($context);
            } catch (Throwable) {
                // the change is made; only the telling failed
            }
        }
    }
}
