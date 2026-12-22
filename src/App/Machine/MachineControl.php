<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Closure;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * What a person does with a remembered machine, from the panel and from /machine: disconnect it for good, take a
 * disconnected one out of the list, take the folder of a project away from the project and give it back.
 *
 * A machine is managed by its holder and by the owner of the agent; the owner of a project only takes the folder of
 * their project away — the machine itself stays as it is.
 *
 * spec: brief/connections.md#список-машин-и-отзыв
 */
final class MachineControl {
    public const REVOKE = 'revoke';
    public const DELETE = 'delete';
    public const UNBIND = 'unbind';
    public const REBIND = 'rebind';

    /** @var list<Closure(Machine): void> */
    private array $changed = [];
    /** @var (Closure(Machine, Member, string): void)|null */
    private ?Closure $tell = null;

    /** @param Closure(Member, int): bool $ownsProject whether a member is the owner of a project */
    public function __construct(
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
        private readonly Closure $ownsProject,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /** @param Closure(Machine): void $changed told the machine as it was before the change */
    public function onChange(Closure $changed): void {
        $this->changed[] = $changed;
    }

    /** @param Closure(Machine, Member, string): void $tell tells the holder what another person did with their machine */
    public function useTell(Closure $tell): void {
        $this->tell = $tell;
    }

    /**
     * What a member may do with a machine, in a project or outside of one.
     *
     * @return list<string>
     */
    public function may(Member $m, Machine $machine, ?int $project = null): array {
        if ($machine->type !== Machine::TYPE_MACHINE) {
            return [];
        }
        $can = [];
        if ($m->isAgentOwner() || $machine->memberId === $m->id) {
            $can[] = $machine->status === Machine::REVOKED ? self::DELETE : self::REVOKE;
        }
        if ($project !== null && $machine->projectId === null && $machine->status !== Machine::REVOKED && ($m->isAgentOwner() || ($this->ownsProject)($m, $project))) {
            if (in_array($project, $machine->blockedProjects, true)) {
                $can[] = self::REBIND;
            } elseif (isset($machine->projectFolders[$project])) {
                $can[] = self::UNBIND;
            }
        }
        return $can;
    }

    /** Does it; null — the member may not, or there is nothing to do it with: the two are not told apart. */
    public function act(Member $m, int $id, string $action, ?int $project = null): ?Machine {
        $machine = $this->machines->byId($id);
        if ($machine === null || !in_array($action, $this->may($m, $machine, $project), true)) {
            return null;
        }
        $done = match ($action) {
            self::REVOKE => $this->machines->setStatus($id, Machine::REVOKED, $m->id),
            self::DELETE => $this->machines->delete($id),
            default => $this->machines->blockProject($id, (int) $project, $action === self::UNBIND),
        };
        if (!$done) {
            return null;
        }
        if ($action === self::REVOKE) {
            $this->hub->close($id);
        }
        $this->logger->info('Machine managed by a person', ['machine' => $id, 'member' => $m->id, 'action' => $action, 'project' => $project]);
        foreach ($this->changed as $changed) {
            $changed($machine);
        }
        if ($this->tell !== null && $machine->memberId !== $m->id) {
            ($this->tell)($machine, $m, $action);
        }
        return $machine;
    }
}
