<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;

use function Mercurius\I18n\t;

/**
 * /machine — the machines one sees, their state and line; `- <id>` disconnects for good (the live connection closes
 * and the key is forbidden); `name <id> <name>` renames. A participant handles their own machines, the owner any.
 *
 * spec: brief/connections.md#регистрация-машины — revoking closes the live connection and forbids the key
 */
final class MachineCommands {
    private const NAME = '/^[A-Za-z0-9._-]{1,40}$/';

    public function __construct(
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
    ) {}

    public function handle(Member $who, string $argument): string {
        $words = preg_split('~\s+~', trim($argument)) ?: [];
        $verb = strtolower($words[0] ?? '');
        if ($verb === '') {
            return $this->list($who);
        }
        $id = $words[1] ?? '';
        $machine = ctype_digit($id) ? $this->machines->byId((int) $id) : null;
        if (!in_array($verb, ['-', 'name'], true) || $machine === null || $machine->status === Machine::REVOKED || !$this->mine($who, $machine)) {
            return t('machine.usage');
        }
        if ($verb === '-') {
            $this->machines->setStatus($machine->id, Machine::REVOKED, $who->id);
            $this->hub->close($machine->id);
            return sprintf(t('machine.disconnected'), $machine->name, $machine->id);
        }
        $name = $words[2] ?? '';
        if (preg_match(self::NAME, $name) !== 1 || count($words) > 3) {
            return t('machine.usage');
        }
        $this->machines->rename($machine->id, $name);
        return sprintf(t('machine.renamed'), $machine->id, $name);
    }

    private function list(Member $who): string {
        $list = array_values(array_filter($this->machines->live(), fn(Machine $m): bool => $this->mine($who, $m)));
        if ($list === []) {
            return t('machine.none');
        }
        return t('machine.list') . "\n" . implode("\n", array_map(fn(Machine $m): string => MachineCards::line($m, $this->hub->online($m->id)), $list)) . "\n\n" . t('machine.usage');
    }

    private function mine(Member $who, Machine $m): bool {
        return $who->isOwner() || $m->principalId === $who->id;
    }
}
