<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use DomainException;
use OpenCCK\App\Agent\ProjectContext;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Domain\Repository\ProjectRepository;

use function Mercurius\I18n\t;

/**
 * The owner's commands for projects: the list, the project of this chat, binding a chat to a project.
 *
 * spec: brief/memory.md#проекты-и-отношение-участника-к-проекту — the active project is set by the conversation or by
 *       the owner's command; a change takes effect from the next conversation
 */
final class ProjectCommands {
    private const LIST = 30;

    public function __construct(private readonly ProjectRepository $projects) {}

    private ?ProjectRemovalCards $removal = null;

    /** spec: brief/members.md#удаление-проекта — `/project delete` asks with buttons; without it the command says it cannot */
    public function useRemoval(ProjectRemovalCards $removal): void {
        $this->removal = $removal;
    }

    /** The name of the project a chat or topic works in; null — none. */
    public function activeName(string $messenger, string $chatId, string $threadId = ''): ?string {
        return $this->projects->active($messenger, $chatId, $threadId)?->name;
    }

    public function list(string $messenger, string $chatId, string $threadId = ''): string {
        $all = $this->projects->all(self::LIST);
        if ($all === []) {
            return t('service.project_commands.proektov_poka_net_project_imya');
        }
        $active = $this->projects->active($messenger, $chatId, $threadId);
        return t('service.project_commands.proekty') . implode("\n", array_map(
            static fn(Project $p): string => sprintf('%s%s — %s', $active?->id === $p->id ? '▶ ' : '', $p->name, ProjectContext::status($p->status)),
            $all,
        ));
    }

    /**
     * "/project" shows the chat's project, "/project <name>" binds the chat to it (creating it), "/project -" unbinds,
     * "/project new <name>" creates one and leaves the chat as it is, "/project delete <name>" asks and deletes one.
     *
     * @return ?string the answer; null — a question with buttons went to the chat
     */
    public function project(string $messenger, string $chatId, string $argument, string $threadId = ''): ?string {
        $name = trim($argument);
        $words = preg_split('~\s+~u', $name, 2) ?: [];
        $sub = mb_strtolower($words[0] ?? '');
        if ($sub === 'new' || $sub === 'delete') {
            $of = trim($words[1] ?? '');
            return $sub === 'new' ? $this->create($of) : $this->ask($of, $chatId, $threadId);
        }
        if ($name === '') {
            $project = $this->projects->active($messenger, $chatId, $threadId);
            if ($project === null) {
                return t('service.project_commands.u_etogo_chata_net_proekta');
            }
            return SecretMasker::mask(implode("\n\n", array_filter([
                sprintf(t('service.project_commands.proekt_chata'), $project->name, ProjectContext::status($project->status)),
                $project->goal === '' ? '' : t('service.project_commands.tsel') . $project->goal,
                $project->brief === '' ? '' : t('service.project_commands.brief') . $project->brief,
            ], static fn(string $part): bool => $part !== '')));
        }
        if ($name === '-') {
            $this->projects->activate($messenger, $chatId, null, $threadId);
            return t('service.project_commands.chat_otvyazan_ot_proekta_so');
        }
        if (mb_strlen($name) > Project::NAME_MAX) {
            return sprintf(t('service.project_commands.imya_proekta_do_simvolov'), Project::NAME_MAX);
        }
        if (!Project::nameAllowed($name)) {
            return t('tool.project_edit.name_one_line');
        }
        $project = $this->projects->byName($name);
        $created = false;
        if ($project === null) {
            try {
                $project = $this->projects->create($name, '');
                $created = true;
            } catch (DomainException $e) {
                return $e->getMessage();
            }
        }
        $this->projects->activate($messenger, $chatId, $project->id, $threadId);
        return sprintf(t('service.project_commands.active_project_set'), $created ? t('service.project_commands.zaveden_proekt') : '', $project->name);
    }

    private function create(string $name): string {
        if ($name === '') {
            return t('service.project_commands.new_usage');
        }
        if (mb_strlen($name) > Project::NAME_MAX) {
            return sprintf(t('service.project_commands.imya_proekta_do_simvolov'), Project::NAME_MAX);
        }
        if (!Project::nameAllowed($name)) {
            return t('tool.project_edit.name_one_line');
        }
        try {
            return sprintf(t('service.project_commands.created'), $this->projects->create($name, '')->name);
        } catch (DomainException $e) {
            return $e->getMessage();
        }
    }

    private function ask(string $name, string $chatId, string $threadId): ?string {
        if ($name === '' || $this->removal === null) {
            return t('service.project_commands.delete_usage');
        }
        $project = $this->projects->byName($name);
        if ($project === null) {
            return sprintf(t('service.project_commands.no_project'), mb_substr($name, 0, Project::NAME_MAX));
        }
        $this->removal->ask($project, $chatId, $threadId);
        return null;
    }
}
