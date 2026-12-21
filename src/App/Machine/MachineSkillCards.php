<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Mercurius\Messenger\Button;
use Mercurius\Messenger\CallbackHandler;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\App\Agent\TakesOwnPresses;
use OpenCCK\App\Service\HomeMessenger;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function Mercurius\I18n\t;

/**
 * The cards of machine skills: the holder of a machine says once whether the skills of a folder of it may reach the
 * agent; after a yes, skills that came or changed are told with a button that turns the folder off. Only the holder
 * decides — not the owner of the agent, not a member of the project: the text is of the holder's computer. The card
 * goes to the holder's private chat; a card in a group would let anyone press.
 *
 * spec: brief/skills-mcp.md#согласие-и-проверка
 * ref: references/hermes-agent/agent/skill_utils.py@e96221fa:L511-L612 — skills of a project root load only after the
 *      root was trusted once by the person (`hermes skills trust`); here the trust is a button, per folder of a machine
 */
final class MachineSkillCards implements CallbackHandler, TakesOwnPresses {
    public const PREFIX = 'mk';
    private const DATA = '/^mk:(\d+):(w|p\d+):([yn]):([0-9a-f]{12})$/';
    /** names of skills a card shows */
    private const NAMES = 10;

    public function __construct(
        private readonly MachineSkills $skills,
        private readonly MachineRepository $machines,
        private readonly MemberRepository $members,
        private readonly Messenger $messenger,
        private readonly string $home,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /** The folder key in the data of a button: `w` or `p<number>`. */
    private static function code(string $folder): string {
        return $folder === MachineSkills::WORK ? 'w' : 'p' . substr($folder, strlen('project:'));
    }

    private static function folder(string $code): string {
        return $code === 'w' ? MachineSkills::WORK : MachineSkills::projectFolder((int) substr($code, 1));
    }

    /** The folder as the holder reads it. */
    private static function where(string $folder): string {
        return $folder === MachineSkills::WORK ? t('machine.skills.work') : sprintf(t('machine.skills.project'), (int) substr($folder, strlen('project:')));
    }

    /** @param list<string> $names */
    private static function names(array $names): string {
        $shown = array_slice($names, 0, self::NAMES);
        $more = count($names) - count($shown);
        return implode(', ', $shown) . ($more > 0 ? sprintf(t('machine.skills.more'), $more) : '');
    }

    /**
     * Asks the holder about the skills of a folder.
     *
     * @param list<string> $names
     */
    public function ask(Machine $machine, string $folder, array $names): bool {
        $text = sprintf(t('machine.skills.ask'), $machine->name, $machine->id, self::where($folder), count($names), self::names($names));
        return $this->send($machine, $text, [
            new Button(t('machine.skills.yes'), self::data($machine, $folder, 'y')),
            new Button(t('machine.skills.no'), self::data($machine, $folder, 'n')),
        ]);
    }

    /**
     * The data of a button: the machine, the folder and the start of the print of its path now — a card pressed after
     * the folder moved to another path decides nothing.
     */
    private static function data(Machine $machine, string $folder, string $choice): string {
        $print = substr(MachineSkills::print($machine, MachineSkills::folders($machine)[$folder] ?? ''), 0, 12);
        return sprintf('%s:%d:%s:%s:%s', self::PREFIX, $machine->id, self::code($folder), $choice, $print);
    }

    /**
     * Tells the holder that skills came or changed in a folder they said yes to.
     *
     * @param list<string> $names
     */
    public function changed(Machine $machine, string $folder, array $names): void {
        $text = sprintf(t('machine.skills.changed'), $machine->name, $machine->id, self::where($folder), self::names($names));
        $this->send($machine, $text, [new Button(t('machine.skills.off'), self::data($machine, $folder, 'n'))]);
    }

    /** @param list<Button> $buttons */
    private function send(Machine $machine, string $text, array $buttons): bool {
        // the holder's private chat; a machine of the private context was connected from it anyway
        $chat = HomeMessenger::personChat($this->members, $machine->memberId, $this->home)[1] ?? ($machine->projectId === null ? $machine->chatId : null);
        if ($chat === null) {
            $this->logger->warning('The holder of a machine has no private chat for the card of its skills', ['machine' => $machine->id]);
            return false;
        }
        $sent = $this->messenger->send(new OutgoingMessage($chat, $text, disableLinkPreview: true, buttons: [$buttons]));
        if (!$sent->success) {
            $this->logger->warning('The card of machine skills was not delivered', ['machine' => $machine->id]);
        }
        return $sent->success;
    }

    /** The holder of the machine presses their own card. */
    public function ownPress(IncomingCallback $callback): bool {
        return $this->presser($callback) !== null;
    }

    /** The machine of the card when the one who pressed is its holder. */
    private function presser(IncomingCallback $callback): ?Machine {
        if (preg_match(self::DATA, $callback->data, $m) !== 1) {
            return null;
        }
        $machine = $this->machines->byId((int) $m[1]);
        $who = $this->members->findByMessengerAccount($callback->messenger, $callback->userId);
        return $machine !== null && $who !== null && $who->id === $machine->memberId && $machine->status !== Machine::REVOKED ? $machine : null;
    }

    public function handleCallback(IncomingCallback $callback): void {
        $machine = $this->presser($callback);
        if ($machine === null || preg_match(self::DATA, $callback->data, $m) !== 1) {
            $this->messenger->answerCallback($callback->callbackId, t('machine.skills.not_holder'), true);
            return;
        }
        $folder = self::folder($m[2]);
        $yes = $m[3] === 'y';
        if (!$this->skills->decide($machine, $folder, $yes ? MachineSkills::YES : MachineSkills::NO, $machine->memberId, $m[4])) {
            $this->messenger->answerCallback($callback->callbackId, t('machine.skills.gone'));
            return;
        }
        $outcome = sprintf(t($yes ? 'machine.skills.allowed' : 'machine.skills.refused'), $machine->name, self::where($folder));
        $this->messenger->answerCallback($callback->callbackId, mb_substr($outcome, 0, 190));
        if ($callback->messageId !== null) {
            $this->messenger->edit($callback->chatId, $callback->messageId, $outcome);
        }
    }
}
