<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Closure;
use Mercurius\Messenger\Button;
use Mercurius\Messenger\CallbackHandler;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Domain\Repository\ProjectRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function Mercurius\I18n\t;

/**
 * The question before `/project delete`: what goes with the project and two buttons. Only owners of the agent press
 * them (CallbackRouter), and a question older than ten minutes decides nothing: a press on an old message far up a
 * chat must not take a project away.
 *
 * spec: brief/members.md#удаление-проекта
 */
final class ProjectRemovalCards implements CallbackHandler {
    public const PREFIX = 'pd';
    public const TTL = 600;

    /**
     * @param Closure(Project): string $delete deletes the project and says what came of it
     * @param (Closure(): int)|null $now
     */
    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly Messenger $messenger,
        private readonly Closure $delete,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?Closure $now = null,
    ) {}

    public function ask(Project $project, string $chatId, string $threadId = ''): void {
        $id = $project->id . ':' . $this->now();
        $this->messenger->send(new OutgoingMessage($chatId, sprintf(t('tool.project_edit.delete_card'), $project->name, $project->id), threadId: $threadId === '' ? null : $threadId, buttons: [[
            new Button(t('service.project_commands.delete_yes'), self::PREFIX . ':' . $id . ':y'),
            new Button(t('service.project_commands.delete_no'), self::PREFIX . ':' . $id . ':n'),
        ]]));
    }

    public function handleCallback(IncomingCallback $callback): void {
        if (preg_match('/^' . self::PREFIX . ':([1-9]\d{0,17}):(\d{1,12}):([yn])$/D', $callback->data, $m) !== 1) {
            $this->messenger->answerCallback($callback->callbackId);
            return;
        }
        // answered before the work: stopping the daemons of the project may take seconds
        $this->messenger->answerCallback($callback->callbackId);
        $project = $this->projects->find((int) $m[1]);
        $text = match (true) {
            $m[3] === 'n' => t('service.project_commands.delete_kept'),
            $this->now() - (int) $m[2] > self::TTL => t('service.project_commands.delete_late'),
            $project === null => t('service.project_commands.delete_gone'),
            default => ($this->delete)($project),
        };
        if ($m[3] === 'y') {
            $this->logger->notice('A project was asked to be deleted by the command', ['project' => (int) $m[1], 'left' => $this->projects->find((int) $m[1]) !== null]);
        }
        if ($callback->messageId !== null) {
            $this->messenger->edit($callback->chatId, $callback->messageId, $text);
        }
    }

    private function now(): int {
        return $this->now === null ? time() : ($this->now)();
    }
}
