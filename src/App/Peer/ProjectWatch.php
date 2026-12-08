<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer;

use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Domain\Project\ProjectLevel;
use OpenCCK\Domain\Repository\ProjectLinkRepository;
use OpenCCK\Domain\Repository\ProjectRepository;

use function Mercurius\I18n\t;

/**
 * A project as a channel for agents. A person is in a project by being in its chat or topic; an agent connected over
 * the network has no chat there, so it enters the project itself: it sees the projects it may work with, subscribes
 * to one to hear what is said in its chats and topics, and may make it its working project — then its tasks run in
 * that project, with the browser, mail, secrets and skills of the project, until it leaves.
 *
 * spec: brief/network.md#проект-как-канал-для-агентов
 */
final class ProjectWatch {
    /** the chats of agents: the place of the working project of an agent is `a2a-<agent>` there */
    private const MESSENGER = A2aServer::MESSENGER;

    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly ProjectLinkRepository $links,
    ) {}

    private static function home(Member $agent): string {
        return 'a2a-' . $agent->id;
    }

    public function levelOf(Project $project, Member $sender): ?ProjectLevel {
        return $project->levelOf($sender, $this->projects->memberLevel($project->id, $sender->id));
    }

    /**
     * The projects the member may work with: what a list of channels is for a person.
     *
     * @return list<array{id: int, name: string, access: string, subscribed: bool, working: bool}>
     */
    public function available(Member $sender): array {
        $working = $this->working($sender)?->id;
        $found = [];
        foreach ($this->projects->all(100, Project::scopeOf($sender)) as $project) {
            $level = $this->levelOf($project, $sender);
            if ($level !== null) {
                $found[] = ['id' => $project->id, 'name' => $project->name, 'access' => $level->label(), 'subscribed' => $this->links->subscribed($project->id, $sender->id), 'working' => $project->id === $working];
            }
        }
        return $found;
    }

    /** A project the member may work with, by its name or number. */
    public function find(Member $sender, string $project): ?Project {
        $project = trim($project);
        $found = ctype_digit($project) ? $this->projects->find((int) $project) : $this->projects->byName($project, Project::scopeOf($sender));
        return $found !== null && $this->levelOf($found, $sender) !== null ? $found : null;
    }

    public function subscribe(Member $sender, Project $project): void {
        $this->links->subscribe($project->id, $sender->id);
    }

    /** Stops listening; a working project that is left is no longer the working one. */
    public function unsubscribe(Member $sender, Project $project): bool {
        if ($this->working($sender)?->id === $project->id) {
            $this->leave($sender);
        }
        return $this->links->unsubscribe($project->id, $sender->id);
    }

    public function subscribed(int $projectId, int $memberId): bool {
        return $this->links->subscribed($projectId, $memberId);
    }

    /** Makes the project the working one of the agent: its next tasks run there. Entering is also listening. */
    public function enter(Member $agent, Project $project): void {
        $this->projects->activate(self::MESSENGER, self::home($agent), $project->id);
        $this->links->subscribe($project->id, $agent->id);
    }

    public function leave(Member $agent): bool {
        if ($this->projects->active(self::MESSENGER, self::home($agent)) === null) {
            return false;
        }
        $this->projects->activate(self::MESSENGER, self::home($agent), null);
        return true;
    }

    /** The working project of the agent, while it may still work with it. */
    public function working(Member $agent): ?Project {
        $project = $this->projects->active(self::MESSENGER, self::home($agent));
        if ($project !== null && $this->levelOf($project, $agent) === null) {
            // the access was taken back: the agent is out of the project
            $this->projects->activate(self::MESSENGER, self::home($agent), null);
            return null;
        }
        return $project;
    }

    /**
     * Puts a new chat of the agent (a task of the network) into its working project, or into the project the task
     * itself names; a task that names a project the agent may not work with gets the reason.
     *
     * @return ?string why the task cannot run in the named project; null — the chat is in its place
     */
    public function place(Member $agent, string $chatId, ?string $named = null): ?string {
        if ($named !== null && trim($named) !== '') {
            $project = $this->find($agent, $named);
            if ($project === null) {
                return sprintf(t('peer.project_channels.no_project'), trim($named));
            }
        } else {
            $project = $this->working($agent);
        }
        if ($project !== null) {
            $this->projects->activate(self::MESSENGER, $chatId, $project->id);
        }
        return null;
    }
}
