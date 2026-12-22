<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Mercurius\Messenger\CallbackHandler;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\App\Agent\TakesOwnPresses;
use OpenCCK\App\Service\HomeMessenger;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MemberRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function Mercurius\I18n\t;

/**
 * The news of machine skills: the holder of a machine is told in one message which skills came or changed in a folder
 * of it, and where to turn them off. No card asks first: the switch of the skills in the client of the machine is the
 * consent. The message goes to the holder's private chat. A button of a card of before only answers that it is old.
 *
 * spec: brief/skills-mcp.md#согласие-и-проверка
 * ref: references/hermes-agent/agent/skill_utils.py@e96221fa:L511-L612 — skills of a project root load only after the
 *      root was trusted by the person; here the trust is the switch on the machine, kept by its client
 */
final class MachineSkillCards implements CallbackHandler, TakesOwnPresses {
    public const PREFIX = 'mk';
    private const DATA = '/^mk:\d+:(?:w|p\d+):[yn]:[0-9a-f]{12}$/';
    /** names of skills a message shows */
    private const NAMES = 10;

    public function __construct(
        private readonly MemberRepository $members,
        private readonly Messenger $messenger,
        private readonly string $home,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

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
     * Tells the holder that skills came or changed in a folder of their machine.
     *
     * @param list<string> $names
     */
    public function changed(Machine $machine, string $folder, array $names): void {
        $text = sprintf(t('machine.skills.changed'), $machine->name, $machine->id, self::where($folder), self::names($names));
        // the holder's private chat; a machine of the private context was connected from it anyway
        $chat = HomeMessenger::personChat($this->members, $machine->memberId, $this->home)[1] ?? ($machine->projectId === null ? $machine->chatId : null);
        if ($chat === null) {
            $this->logger->warning('The holder of a machine has no private chat for the news of its skills', ['machine' => $machine->id]);
            return;
        }
        if (!$this->messenger->send(new OutgoingMessage($chat, $text, disableLinkPreview: true))->success) {
            $this->logger->warning('The news of machine skills was not delivered', ['machine' => $machine->id]);
        }
    }

    /** A button of a card of before is answered here, whoever presses it. */
    public function ownPress(IncomingCallback $callback): bool {
        return preg_match(self::DATA, $callback->data) === 1;
    }

    public function handleCallback(IncomingCallback $callback): void {
        $this->messenger->answerCallback($callback->callbackId, mb_substr(t('machine.skills.card_old'), 0, 190), true);
    }
}
