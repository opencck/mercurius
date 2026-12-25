<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Amp\Cancellation;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Domain\Project\ProjectLevel;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\ProjectRepository;
use Psr\Log\LoggerInterface;

use function Mercurius\I18n\t;

/**
 * A project for the page of the project in the client app: its card with the people who have access, and one level of
 * its folder — names, kinds, sizes and times, never the content. Any level of access reads both; a project the member
 * has no access to looks missing. The folder is read in the sandbox by the project's own user, as the tools and /ls
 * read it; a path is relative, without `.`, `..` and empty parts, and a path that leads through a link out of the
 * folder looks missing.
 *
 * spec: brief/client-app.md#страница-проекта
 * ref: references/hermes-agent/tui_gateway/contracts/canonical.py@e96221f:L156-L182 (SessionInventoryFields) — the
 *      client asks the gateway for what it shows beside the conversation (the project among it) instead of keeping
 *      it; here the card and the folder of a project, by the rights of the member
 */
final class AppProjects {
    /** entries of one level of a folder, as the executor lists them */
    public const FILES_MAX = 500;
    /** people of a project the card names */
    public const PEOPLE_MAX = 200;
    public const PATH_MAX = 1024;
    public const DEPTH_MAX = 16;
    /** the projects listed at most, as the WebSocket API lists them */
    private const LIST_MAX = 200;
    private const INSIDE = '--inside--';

    /**
     * @param (Closure(Project): ?int)|null $holder whose folder the project is in the sandbox; null — no sandbox
     * @param (Closure(Project): ?SandboxLimits)|null $limits the limits the folder is read with
     */
    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly MemberRepository $members,
        private readonly LoggerInterface $logger,
        private readonly ?Sandbox $sandbox = null,
        private readonly ?Closure $holder = null,
        private readonly ?Closure $limits = null,
    ) {}

    /**
     * The projects the member sees, as the WebSocket API lists them (`WsApiLists`): own, given and, for the owner of
     * the agent, all. A method of its own: after the hello a frame of the WebSocket API reaches a device as an event of
     * a chat, so the list could not come back as a frame.
     *
     * @return list<array{id: int, name: string, goal: string, status: string, access: string}>
     */
    public function list(Member $m): array {
        $out = [];
        foreach ($this->projects->all(self::LIST_MAX, $m->isAgentOwner() ? null : $m->id) as $p) {
            $out[] = ['id' => $p->id, 'name' => $p->name, 'goal' => mb_substr($p->goal, 0, 500), 'status' => $p->status, 'access' => $this->access($m, $p)];
        }
        return $out;
    }

    /** @var (Closure(Project): array{ok: bool, text: string})|null */
    private ?Closure $delete = null;

    /**
     * spec: brief/members.md#удаление-проекта — the same deleting as the tool and the command
     *
     * @param Closure(Project): array{ok: bool, text: string} $delete deletes a project and says what came of it
     */
    public function useDeleting(Closure $delete): void {
        $this->delete = $delete;
    }

    public function deletes(): bool {
        return $this->delete !== null;
    }

    /**
     * A new project of the owners of the agent. For everyone else a project is made by the agent, with the card of the
     * owner of the agent: the app has no card, so it refuses.
     *
     * spec: brief/client-app.md#создание-и-удаление-проекта-в-приложении
     * ref: references/hermes-agent/apps/desktop/src/store/projects.ts@e96221fa:L1113 (createProject) — a project is made
     *      from the list of projects by its name; here the server checks the name and the right
     *
     * @return array{ok: bool, text: string, project?: array{id: int, name: string, goal: string, status: string, access: string}}
     * @throws AppChatError
     */
    public function create(Member $m, string $name): array {
        if (!$m->isAgentOwner() || $m->status !== MemberStatus::Active) {
            throw new AppChatError(AppChatError::FORBIDDEN);
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > Project::NAME_MAX) {
            return ['ok' => false, 'text' => sprintf(t('service.project_commands.imya_proekta_do_simvolov'), Project::NAME_MAX)];
        }
        if (!Project::nameAllowed($name)) {
            return ['ok' => false, 'text' => t('tool.project_edit.name_one_line')];
        }
        try {
            $p = $this->projects->create($name, '');
        } catch (\DomainException $e) {
            return ['ok' => false, 'text' => $e->getMessage()];
        }
        $this->logger->notice('Project created from the app', ['member' => $m->id, 'project' => $p->id]);
        return ['ok' => true, 'text' => '', 'project' => ['id' => $p->id, 'name' => $p->name, 'goal' => $p->goal, 'status' => $p->status, 'access' => $this->access($m, $p)]];
    }

    /**
     * Deletes a project by its number: its owner and the owners of the agent. The name the person saw in the question
     * comes too: a project renamed meanwhile is asked about again.
     *
     * spec: brief/client-app.md#создание-и-удаление-проекта-в-приложении
     *
     * @return array{ok: bool, text: string}
     * @throws AppChatError
     */
    public function delete(Member $m, int $projectId, string $name): array {
        $project = $this->readable($m, $projectId, 'delete');
        if ($project->levelOf($m, $this->projects->memberLevel($projectId, $m->id)) !== ProjectLevel::Owner) {
            throw new AppChatError(AppChatError::FORBIDDEN);
        }
        if ($this->delete === null) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        if ($project->name !== $name) {
            return ['ok' => false, 'text' => sprintf(t('app.project.renamed'), $project->name)];
        }
        $this->logger->notice('Project deletion asked from the app', ['member' => $m->id, 'project' => $projectId]);
        return ($this->delete)($project);
    }

    private function access(Member $m, Project $project): string {
        return $project->ownerId === $m->id ? 'own' : ($m->isAgentOwner() ? 'full' : ($this->projects->memberLevel($project->id, $m->id) ?? 'read'));
    }

    /**
     * @return array{id: int, name: string, goal: string, status: string, access: string, owner: ?array{id: int, name: string}, members: list<array{id: int, name: string, level: string}>}
     * @throws AppChatError
     */
    public function get(Member $m, int $projectId): array {
        $project = $this->readable($m, $projectId, 'project');
        $projectOwner = $project->ownerId === null ? null : $this->members->find($project->ownerId);
        $people = [];
        $given = array_slice($this->projects->members($project->id), 0, self::PEOPLE_MAX);
        $known = $this->members->findMany(array_column($given, 'memberId'));
        foreach ($given as $access) {
            $found = $known[$access['memberId']] ?? null;
            if ($found !== null && $found->status === MemberStatus::Active) {
                $people[] = ['id' => $found->id, 'name' => self::name($found), 'level' => $access['access']];
            }
        }
        return [
            'id' => $project->id,
            'name' => $project->name,
            'goal' => $project->goal,
            'status' => $project->status,
            // as the WebSocket API names it (WsApiLists)
            'access' => $this->access($m, $project),
            'owner' => $projectOwner === null ? null : ['id' => $projectOwner->id, 'name' => self::name($projectOwner)],
            'members' => $people,
        ];
    }

    /**
     * One level of the folder of a project: folders first, then files, by name. A project whose folder is not made yet
     * has an empty one.
     *
     * @return array{path: string, items: list<array{name: string, dir: bool, size: int, modified: ?string}>}
     * @throws AppChatError
     */
    public function files(Member $m, int $projectId, string $path, Cancellation $cancellation): array {
        $path = self::path($path) ?? throw new AppChatError(AppChatError::PATH);
        $project = $this->readable($m, $projectId, 'files');
        $holder = $this->holder === null ? null : ($this->holder)($project);
        $limits = $this->limits === null ? null : ($this->limits)($project);
        if ($this->sandbox === null || $holder === null || $limits === null) {
            throw new AppChatError(AppChatError::FOLDER);
        }
        try {
            if ($path !== '' && !$this->inside($holder, $limits, $path, $cancellation)) {
                throw new AppChatError(AppChatError::FOLDER);
            }
            $entries = $this->sandbox->list($holder, $limits, $path === '' ? '.' : $path, 1, $cancellation);
        } catch (SandboxFailure $e) {
            if ($path === '') {
                return ['path' => '', 'items' => []];
            }
            $this->logger->notice('App project folder not read', ['member' => $m->id, 'project' => $project->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            throw new AppChatError(AppChatError::FOLDER);
        }
        $items = [];
        foreach ($entries as $entry) {
            $name = $entry['path'];
            // a name `path` could not address (a slash, a backslash, a control character) or that is not text is not
            // listed: the client drops the same names
            if ($name === '' || str_contains($name, '/') || str_contains($name, '\\') || !mb_check_encoding($name, 'UTF-8') || preg_match('/[\p{Cc}]/u', $name) === 1) {
                continue;
            }
            $modified = $entry['modified'] ?? null;
            $items[] = [
                'name' => $name,
                'dir' => $entry['type'] === 'dir',
                'size' => max(0, $entry['size']),
                'modified' => $modified === null ? null : (new DateTimeImmutable('@' . $modified))->format(DateTimeInterface::ATOM),
            ];
        }
        usort($items, static fn(array $a, array $b): int => [!$a['dir'], $a['name']] <=> [!$b['dir'], $b['name']]);
        return ['path' => $path, 'items' => array_slice($items, 0, self::FILES_MAX)];
    }

    /**
     * A path of a project folder as the client gives it: relative, its parts not empty, not `.` or `..`, without
     * control characters; trailing and leading slashes are not taken. Null — not such a path.
     */
    public static function path(string $path): ?string {
        if ($path === '') {
            return '';
        }
        if (strlen($path) > self::PATH_MAX || !mb_check_encoding($path, 'UTF-8') || preg_match('/[\p{Cc}\\\\]/u', $path) === 1) {
            return null;
        }
        $parts = explode('/', $path);
        if (count($parts) > self::DEPTH_MAX) {
            return null;
        }
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return null;
            }
        }
        return $path;
    }

    /** Whether the folder of the path, links resolved, is inside the folder of the project. */
    private function inside(int $holder, SandboxLimits $limits, string $path, Cancellation $cancellation): bool {
        $sandbox = $this->sandbox ?? throw new AppChatError(AppChatError::FOLDER);
        $command = sprintf(
            'h=$(pwd -P) && cd -P -- %s 2>/dev/null && d=$(pwd -P) && case "$d" in "$h"/*) echo %s;; esac; exit 0',
            escapeshellarg($path),
            self::INSIDE,
        );
        $out = $sandbox->exec($holder, $limits, 'app-files-' . bin2hex(random_bytes(4)), $command, '.', 30, $cancellation);
        return trim($out->stdout) === self::INSIDE;
    }

    /** @throws AppChatError */
    private function readable(Member $m, int $projectId, string $action): Project {
        $project = $m->status === MemberStatus::Active ? $this->projects->find($projectId) : null;
        if ($project === null || $project->levelOf($m, $this->projects->memberLevel($project->id, $m->id)) === null) {
            $this->logger->notice('App project refused', ['member' => $m->id, 'project' => $projectId, 'action' => $action]);
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        return $project;
    }

    private static function name(Member $m): string {
        return $m->displayName ?? ('#' . $m->id);
    }
}
