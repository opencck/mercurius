<?php

declare(strict_types=1);

namespace OpenCCK\App\Daemon;

use Closure;
use DateTimeImmutable;
use OpenCCK\Domain\Daemon\Daemon;
use OpenCCK\Domain\Repository\DaemonRepository;
use Throwable;

/**
 * The store of daemons that tells, after each change, in which context a daemon changed: the panels of the client app
 * read their list again. The supervisor writes a state only when it changed, so a quiet tick tells nothing.
 *
 * spec: brief/client-app.md#события-панелей
 */
final class WatchedDaemons implements DaemonRepository {
    /** @var list<Closure(string): void> */
    private array $watchers = [];

    public function __construct(private readonly DaemonRepository $inner) {}

    /** @param Closure(string): void $watcher told the context of a changed daemon */
    public function watch(Closure $watcher): void {
        $this->watchers[] = $watcher;
    }

    public function create(string $context, string $name, string $command, string $cwd, array $secrets, bool $autostart, string $restart, ?int $createdBy, array $ports = []): ?Daemon {
        $made = $this->inner->create($context, $name, $command, $cwd, $secrets, $autostart, $restart, $createdBy, $ports);
        if ($made !== null) {
            $this->told($context);
        }
        return $made;
    }

    public function update(int $id, string $command, string $cwd, array $secrets, bool $autostart, string $restart, array $ports = []): void {
        $this->inner->update($id, $command, $cwd, $secrets, $autostart, $restart, $ports);
        $this->toldOf($id);
    }

    public function find(int $id): ?Daemon {
        return $this->inner->find($id);
    }

    public function byName(string $context, string $name): ?Daemon {
        return $this->inner->byName($context, $name);
    }

    public function list(?string $context): array {
        return $this->inner->list($context);
    }

    public function setWanted(int $id, string $wanted): void {
        $this->inner->setWanted($id, $wanted);
        $this->toldOf($id);
    }

    public function setState(int $id, string $state, int $failures, ?int $lastExit, ?DateTimeImmutable $startedAt, string $note): void {
        $this->inner->setState($id, $state, $failures, $lastExit, $startedAt, $note);
        $this->toldOf($id);
    }

    public function delete(int $id): void {
        $context = $this->inner->find($id)?->context;
        $this->inner->delete($id);
        if ($context !== null) {
            $this->told($context);
        }
    }

    private function toldOf(int $id): void {
        $context = $this->inner->find($id)?->context;
        if ($context !== null) {
            $this->told($context);
        }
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
