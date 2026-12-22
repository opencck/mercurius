<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;

use function Mercurius\I18n\t;

/**
 * /machine — the machines one sees, their state and line; `- <id>` disconnects for good (the live connection closes
 * and the key is forbidden); `delete <id>` forgets a disconnected one; `name <id> <name>` renames. A member handles their own machines, the owner any.
 *
 * spec: brief/connections.md#регистрация-машины — revoking closes the live connection and forbids the key
 */
final class MachineCommands {
    private const NAME = '/^[A-Za-z0-9._-]{1,40}$/';

    public function __construct(
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
        private readonly MachineControl $control,
    ) {}

    public function handle(Member $sender, string $argument): string {
        $words = preg_split('~\s+~', trim($argument)) ?: [];
        $verb = strtolower($words[0] ?? '');
        if ($verb === '') {
            return $this->list($sender);
        }
        $id = $words[1] ?? '';
        $machine = ctype_digit($id) ? $this->machines->byId((int) $id) : null;
        if ($verb === 'delete') {
            // spec: brief/connections.md#список-машин-и-отзыв — only one disconnected for good is forgotten
            return $machine !== null && $this->control->act($sender, $machine->id, MachineControl::DELETE) !== null ? sprintf(t('machine.deleted'), $machine->name, $machine->id) : t('machine.usage');
        }
        if (!in_array($verb, ['-', 'name'], true) || $machine === null || $machine->status === Machine::REVOKED || !$this->mine($sender, $machine)) {
            return t('machine.usage');
        }
        if ($verb === '-') {
            // a device of the client app is revoked here too, by the old way: the control knows machines only
            if ($this->control->act($sender, $machine->id, MachineControl::REVOKE) === null) {
                $this->machines->setStatus($machine->id, Machine::REVOKED, $sender->id);
                $this->hub->close($machine->id);
            }
            return sprintf(t('machine.disconnected'), $machine->name, $machine->id);
        }
        $name = $words[2] ?? '';
        if (preg_match(self::NAME, $name) !== 1 || count($words) > 3) {
            return t('machine.usage');
        }
        $this->machines->rename($machine->id, $name);
        return sprintf(t('machine.renamed'), $machine->id, $name);
    }

    private function list(Member $sender): string {
        $list = array_values(array_filter($this->machines->live(), fn(Machine $m): bool => $this->mine($sender, $m)));
        if ($list === []) {
            return t('machine.none');
        }
        $gone = array_values(array_filter($this->machines->remembered(), fn(Machine $m): bool => $m->status === Machine::REVOKED && $this->mine($sender, $m)));
        return t('machine.list') . "\n" . implode("\n", array_map(fn(Machine $m): string => MachineCards::line($m, $this->hub->online($m->id)), $list))
            . ($gone === [] ? '' : "\n" . sprintf(t('machine.gone'), implode(', ', array_map(static fn(Machine $m): string => $m->name . ' (' . $m->id . ')', array_slice($gone, 0, 20)))))
            . "\n\n" . t('machine.usage');
    }

    private function mine(Member $sender, Machine $m): bool {
        return $sender->isAgentOwner() || $m->memberId === $sender->id;
    }
}
