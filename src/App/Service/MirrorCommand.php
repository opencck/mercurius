<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use InvalidArgumentException;
use Mercurius\Messenger\IncomingMessage;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Messenger\Place;
use OpenCCK\Domain\Project\ProjectLevel;
use OpenCCK\Domain\Repository\ProjectRepository;

use function Mercurius\I18n\t;

/**
 * /mirror [on|off|auto] [place] — whether a place of a project takes part in its mirror: what is said there goes to the
 * other places, what is said in them comes here. Without a place — the place the command is said in; without an action —
 * what it is now. The owner of the project or of the agent decides.
 *
 * spec: brief/channels.md#зеркало-места
 * В референсах такого нет: у hermes-agent проект не связан с несколькими местами, зеркала нет.
 */
final class MirrorCommand {
    private const ACTIONS = ['on' => true, 'off' => false, 'auto' => null];

    public function __construct(private readonly ProjectRepository $projects) {}

    public function run(Member $sender, IncomingMessage $message, string $argument): string {
        $parts = preg_split('~\s+~', trim($argument), -1, PREG_SPLIT_NO_EMPTY);
        $parts = $parts === false ? [] : $parts;
        $action = strtolower($parts[0] ?? '');
        if ($action !== '' && !array_key_exists($action, self::ACTIONS)) {
            return t('mirror.command.usage');
        }
        try {
            $place = isset($parts[1]) ? Place::parse($parts[1]) : new Place($message->messenger, $message->chatId, MessageMeta::topicKey($message));
        } catch (InvalidArgumentException) {
            return t('mirror.command.usage');
        }
        if (!isset($parts[1]) && $message->isPrivateChat) {
            return t('mirror.command.usage');
        }
        $thread = PlaceKind::placeThread($place->chatId, $place->threadId);
        $project = $this->projects->active($place->messenger, $place->chatId, $thread);
        if ($project === null || !PlaceKind::shared($place->chatId, $thread)) {
            return t('mirror.command.not_bound');
        }
        if (!$sender->isAgentOwner() && $project->levelOf($sender, $this->projects->memberLevel($project->id, $sender->id)) !== ProjectLevel::Owner) {
            return t('mirror.command.not_owner');
        }
        if ($action !== '') {
            $this->projects->setMirror($place->messenger, $place->chatId, $thread, self::ACTIONS[$action]);
        }
        $told = $this->projects->mirrorOf($place->messenger, $place->chatId, $thread);
        $on = $told ?? ProjectMirror::byDefault($place->messenger);
        return sprintf(t($on ? 'mirror.command.on' : 'mirror.command.off'), (string) $place, $project->name) . ($told === null ? ' ' . t('mirror.command.by_default') : '');
    }
}
