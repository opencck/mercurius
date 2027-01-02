<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use Mercurius\Device\RpcError;
use OpenCCK\App\Mcp\McpEntry;
use OpenCCK\Domain\Agent\WorkContext;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Permission;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Job\Job;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Mcp\McpConnection;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Domain\Project\ProjectLevel;
use OpenCCK\Domain\Repository\JobRepository;
use OpenCCK\Domain\Repository\MachineRepository;
use OpenCCK\Domain\Repository\McpInstallRepository;
use OpenCCK\Domain\Repository\McpServerRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\ProjectPrefRepository;
use OpenCCK\Domain\Repository\ProjectRepository;
use OpenCCK\Domain\Repository\RoleRepository;
use Psr\Log\LoggerInterface;

use function Mercurius\I18n\t;

/**
 * The reads of the sections of management of the client app: the project, its skills and MCP, and the sections of the
 * agent, each with the actions the member may take. An action is the chat command the member would type — sent into
 * their personal chat by `chat.submit`, it runs the same code with the same rights, cards and journal as in Telegram
 * (`{value}` in it is what the member enters). So the client never knows the syntax of commands, and the server never
 * gets a second way to change what a command changes. A read checks the same rights the command checks and is refused
 * without them; an action is offered only to one the command would let through, and the command checks again.
 * Nothing here writes; no value of a secret is read — only names. A name that could not stand in a command as one word
 * (a space, a line break, a control character) gets no action: a value never adds a command of its own.
 *
 * spec: brief/client-app.md#чтения-разделов-управления
 * spec: brief/members.md#права-доступа-к-сущностям — the same checks as the commands
 * В референсах такого нет: у hermes-agent нет участников с правами и разделов управления в клиенте; его интерфейс
 * управляет агентом своими командами (references/hermes-agent/tui_gateway), а здесь действие — команда в чат.
 */
final class AppManage {
    /** the sections of the agent, in the order of the client */
    public const AGENT = ['members', 'machines', 'jobs', 'models', 'spend', 'modules', 'keys', 'version'];
    /** rows of one block, items of one list */
    public const ROWS_MAX = 200;
    public const VALUE = '{value}';
    private const ABOUT_MAX = 500;

    private ?ProjectPrefRepository $prefs = null;
    /** @var (Closure(Project): list<array{key: string, value: string}>)|null */
    private ?Closure $policy = null;
    private ?JobRepository $jobs = null;
    /** @var (Closure(Member, ?Project): list<array{name: string, about: string, source: string, enabled: bool, where?: string, shadows?: list<string>, waiting?: bool, here?: bool, fixed?: bool}>)|null */
    private ?Closure $skills = null;
    /** @var Closure(): bool */
    private Closure $skillMarks;
    /** @var ?Closure(Member, ?Project, string, ?string): ?array{text: string, files: list<string>, header?: string, binary?: int, ...} */
    private ?Closure $skillOpen = null;
    /** @var ?Closure(Member, ?Project, string, bool): bool */
    private ?Closure $skillTurn = null;
    private ?McpServerRepository $mcp = null;
    /** @var (Closure(string): list<string>)|null */
    private ?Closure $mcpTools = null;
    private ?McpInstallRepository $installs = null;
    /** @var (Closure(string, string): bool)|null */
    private ?Closure $allowedIn = null;
    private ?MachineRepository $machines = null;
    /** @var (Closure(int): bool)|null */
    private ?Closure $online = null;
    private ?RoleRepository $roles = null;
    /** @var (Closure(): list<array{role: string, model: string, by: string}>)|null */
    private ?Closure $models = null;
    /** @var (Closure(): list<array{id: int, role: string, model: string, at: int}>)|null */
    private ?Closure $modelHistory = null;
    /** @var array<string, string> role => the setting of its list of models */
    private array $modelLists = [];
    /** @var (Closure(): array<string, bool>)|null */
    private ?Closure $modules = null;
    /** @var (Closure(): list<array{id: int, member: int, name: string, created: int, used: ?int}>)|null */
    private ?Closure $apiKeys = null;
    /** @var (Closure(Member): list<array{name: string, kind: string}>)|null */
    private ?Closure $secrets = null;
    /** @var array{string, string}|null the version of the application and of its core prompt */
    private ?array $version = null;

    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly MemberRepository $members,
        private readonly LoggerInterface $logger,
    ) {
        $this->skillMarks = static fn(): bool => false;
    }

    /** what the settings of a project in the client change, by the actions of project_edit */
    public const PROJECT_EDITS = ['rename', 'goal', 'status', 'brief', 'timezone', 'quiet', 'share', 'unshare', 'grant_tool', 'revoke_tool', 'set_limit', 'context'];
    /** the changes that wait for the owner when the agent makes them: here only the owner of the project makes them */
    private const OWNERS_EDITS = ['goal', 'status'];

    /** @var (Closure(int): ?string)|null the compaction point set for a project */
    private ?Closure $compaction = null;

    /** @param Closure(int): ?string $compaction */
    public function useCompaction(Closure $compaction): void {
        $this->compaction = $compaction;
    }

    /** @var (Closure(Project): array{granted: list<string>, available: list<string>})|null */
    private ?Closure $projectTools = null;
    /** @var (Closure(\OpenCCK\Domain\Messenger\Place): string)|null a place as people name it */
    private ?Closure $placeTitle = null;

    /** @param Closure(\OpenCCK\Domain\Messenger\Place): string $title */
    public function usePlaceTitles(Closure $title): void {
        $this->placeTitle = $title;
    }

    /** the messengers whose places people see; the places of jobs and of agents of the network are inner */
    private const SEEN_PLACES = ['telegram', 'slack', 'discord', 'ws', 'max', 'vk', 'whatsapp', 'email'];
    /** @var (Closure(Member, array<string, mixed>): array{ok: bool, text: string})|null */
    private ?Closure $projectEdit = null;

    /**
     * The settings of a project changed in the client: the tools it has and may get, and a change made by the checks of
     * project_edit (levels, the ceiling of the owner, no secrets).
     *
     * spec: brief/client-app.md#параметры-проекта-в-управлении
     *
     * @param Closure(Project): array{granted: list<string>, available: list<string>} $tools
     * @param Closure(Member, array<string, mixed>): array{ok: bool, text: string} $edit
     */
    public function useProjectEdit(Closure $tools, Closure $edit): void {
        $this->projectTools = $tools;
        $this->projectEdit = $edit;
    }

    /**
     * One change of a project from its settings in the client. Its name, goal, status, description, clock, tools,
     * limits and people, each by the action of project_edit with its checks; the goal and the status, which wait for
     * the owner when the agent changes them, are changed here by the owner of the project only.
     *
     * spec: brief/client-app.md#параметры-проекта-в-управлении
     *
     * @param array<array-key, mixed> $p
     * @return array{ok: bool, text: string}
     * @throws AppChatError
     * @throws RpcError
     */
    public function editProject(Member $m, int $projectId, array $p): array {
        $edit = $this->projectEdit ?? throw new \Mercurius\Device\MethodNotFound();
        [$project, $level] = $this->readable($m, $projectId, 'project.edit');
        $action = is_string($p['action'] ?? null) ? $p['action'] : '';
        if (!in_array($action, self::PROJECT_EDITS, true)) {
            throw new RpcError('action: one of ' . implode(', ', self::PROJECT_EDITS), AppProtocol::INVALID_PARAMS);
        }
        if (in_array($action, self::OWNERS_EDITS, true) && $level !== ProjectLevel::Owner) {
            throw $this->forbidden($m, 'project.' . $action);
        }
        // the tool finds the project by its name: another project of the same name is not changed instead
        if ($this->projects->byName($project->name, Project::scopeOf($m))?->id !== $project->id) {
            throw new RpcError(t('manage.project.same_name'), AppProtocol::INVALID_PARAMS);
        }
        $args = ['action' => $action, 'project' => $project->name];
        foreach (['name' => 200, 'text' => Project::BRIEF_MAX, 'status' => 20, 'member' => 100, 'access' => 10, 'tool' => 128, 'limit' => 40, 'point' => 17] as $key => $max) {
            if (isset($p[$key]) && is_string($p[$key])) {
                $args[$key] = mb_substr($p[$key], 0, $max);
            }
        }
        if (isset($p['value']) && is_int($p['value'])) {
            $args['value'] = $p['value'];
        } elseif (isset($p['value']) && is_float($p['value'])) {
            $args['value'] = $p['value'];
        }
        $done = $edit($m, $args);
        $this->logger->info('Project changed from the app', ['member' => $m->id, 'project' => $project->id, 'action' => $action, 'ok' => $done['ok']]);
        return $done;
    }

    /** @param (Closure(Project): list<array{key: string, value: string}>)|null $policy the rights of a project as rows */
    public function useProjects(?ProjectPrefRepository $prefs, ?Closure $policy, ?JobRepository $jobs): void {
        $this->prefs = $prefs;
        $this->policy = $policy;
        $this->jobs = $jobs;
    }

    /**
     * @param Closure(Member, ?Project): list<array{name: string, about: string, source: string, enabled: bool, where?: string, shadows?: list<string>, waiting?: bool, here?: bool, fixed?: bool}> $skills
     * @param Closure(): bool $marks whether a skill can be turned off and on: the use of skills is counted
     * @param ?Closure(Member, ?Project, string, ?string): ?array{text: string, files: list<string>, header?: string, binary?: int, ...} $open the text of a skill or a file of it
     * @param ?Closure(Member, ?Project, string, bool): bool $turn switches a skill on or off
     */
    public function useSkills(Closure $skills, Closure $marks, ?Closure $open = null, ?Closure $turn = null): void {
        $this->skillTurn = $turn;
        $this->skills = $skills;
        $this->skillOpen = $open;
        $this->skillMarks = $marks;
    }

    /**
     * @param Closure(string): list<string> $tools the tools of a connection by its key
     * @param (Closure(string, string): bool)|null $allowedIn whether an install may run in a context
     */
    public function useMcp(McpServerRepository $servers, Closure $tools, ?McpInstallRepository $installs = null, ?Closure $allowedIn = null): void {
        $this->mcp = $servers;
        $this->mcpTools = $tools;
        $this->installs = $installs;
        $this->allowedIn = $allowedIn;
    }

    /** @param Closure(int): bool $online whether a machine is connected now */
    public function useMachines(MachineRepository $machines, Closure $online): void {
        $this->machines = $machines;
        $this->online = $online;
    }

    /** @var (Closure(): list<array{name: string, fingerprint: string, member: int, revoked: bool}>)|null */
    private ?Closure $peerKeys = null;

    /** @param Closure(): list<array{name: string, fingerprint: string, member: int, revoked: bool}> $keys the keys of agents of the network */
    public function usePeerKeys(Closure $keys): void {
        $this->peerKeys = $keys;
    }

    public function useRoles(RoleRepository $roles): void {
        $this->roles = $roles;
    }

    /**
     * @param Closure(): list<array{role: string, model: string, by: string}> $models
     * @param Closure(): list<array{id: int, role: string, model: string, at: int}> $history
     * @param array<string, string> $lists role => the setting of its list of models
     * @param (Closure(): list<array{category: string, setting: string, models: list<string>}>)|null $categories every
     *        category and its models
     */
    public function useModels(Closure $models, Closure $history, array $lists, ?Closure $categories = null): void {
        $this->models = $models;
        $this->modelHistory = $history;
        $this->modelLists = $lists;
        $this->categories = $categories;
    }

    /** @var (Closure(): list<array{category: string, setting: string, models: list<string>}>)|null every category and its models */
    private ?Closure $categories = null;

    /** @var (Closure(): array{choice: ?string, now: ?string, options: list<string>, speakers: bool})|null the model of a live conversation */
    private ?Closure $talk = null;
    /** @var (Closure(string): ?string)|null a model of the catalog in a few words: its window and its price */
    private ?Closure $detail = null;
    /** @var (Closure(int): array{models: list<array{model: string, calls: int, cost: float}>, days: list<array{day: string, calls: int, cost: float}>})|null */
    private ?Closure $spend = null;

    /**
     * The section «Модели» of the client: the model of a live conversation and the words of a model of the catalog.
     *
     * @param Closure(): array{choice: ?string, now: ?string, options: list<string>, speakers: bool} $talk
     * @param Closure(string): ?string $detail
     */
    public function useModelBoard(Closure $talk, Closure $detail): void {
        $this->talk = $talk;
        $this->detail = $detail;
    }

    /**
     * The section «Расход»: the spend on models over the days asked.
     *
     * @param Closure(int): array{models: list<array{model: string, calls: int, cost: float}>, days: list<array{day: string, calls: int, cost: float}>} $spend
     */
    public function useSpend(Closure $spend): void {
        $this->spend = $spend;
    }

    /**
     * The models of the agent as the section «Модели» of the client shows them: each category with its models in
     * order and the words of each, the models of the roles, the model of a live conversation and the history. The
     * changes are the commands /models and /set of the owner of the agent, with their checks.
     *
     * spec: brief/client-app.md#раздел-модели
     *
     * @return array{categories: list<array{category: string, setting: string, models: list<array{id: string, detail: string}>}>, roles: list<array{role: string, model: string, by: string}>, history: list<array{id: int, role: string, model: string, at: int}>, talk: ?array{choice: ?string, now: ?string, options: list<string>, speakers: bool}}
     * @throws RpcError
     */
    public function board(Member $m): array {
        if (!in_array('models', $this->sections($m, false), true)) {
            throw $this->forbidden($m, 'models');
        }
        $categories = [];
        foreach ($this->categories === null ? [] : ($this->categories)() as $list) {
            if (preg_match('/^[a-z]{1,20}$/', $list['category']) !== 1) {
                continue;
            }
            $models = [];
            foreach (array_slice($list['models'], 0, self::ROWS_MAX) as $model) {
                $models[] = ['id' => $model, 'detail' => $this->detail === null ? '' : (($this->detail)($model) ?? '')];
            }
            $categories[] = ['category' => $list['category'], 'setting' => $list['setting'], 'models' => $models];
        }
        $roles = [];
        foreach ($this->models === null ? [] : ($this->models)() as $role) {
            $roles[] = ['role' => $role['role'], 'model' => $role['model'], 'by' => $role['by']];
        }
        $history = array_slice($this->modelHistory === null ? [] : ($this->modelHistory)(), 0, self::ROWS_MAX);
        return ['categories' => $categories, 'roles' => $roles, 'history' => $history, 'talk' => $this->talk === null ? null : ($this->talk)()];
    }

    /** @param Closure(): array<string, bool> $modules every module of delivery set up and whether it is up */
    public function useModules(Closure $modules): void {
        $this->modules = $modules;
    }

    /**
     * @param (Closure(): list<array{id: int, member: int, name: string, created: int, used: ?int}>)|null $apiKeys
     * @param (Closure(Member): list<array{name: string, kind: string}>)|null $secrets the names a member reads
     */
    public function useKeys(?Closure $apiKeys, ?Closure $secrets): void {
        $this->apiKeys = $apiKeys;
        $this->secrets = $secrets;
    }

    /** @var (Closure(Member): list<array{name: string, where: string, fingerprint: string, passphrase: ?string}>)|null */
    private ?Closure $sshKeys = null;

    /**
     * spec: brief/servers.md#ключи-ssh-проекта — the member's own keys and those of the projects it manages, side by side
     *
     * @param Closure(Member): list<array{name: string, where: string, fingerprint: string, passphrase: ?string}> $keys
     */
    public function useSshKeys(Closure $keys): void {
        $this->sshKeys = $keys;
    }

    public function useVersion(string $application, string $prompt): void {
        $this->version = [$application, $prompt];
    }

    /**
     * The sections of the agent the member may open, by the same rights as their commands.
     *
     * @return list<string>
     */
    public function sections(Member $m, bool $settings): array {
        if ($m->status !== MemberStatus::Active) {
            return [];
        }
        $agentOwner = $m->isAgentOwner();
        $on = [
            'skills' => $agentOwner && $this->skills !== null,
            'mcp' => $m->role->may(Permission::Mcp) && $this->mcp !== null,
            'settings' => $agentOwner && $settings,
            'members' => $agentOwner,
            'machines' => $m->role->may(Permission::Machines) && $this->machines !== null,
            'jobs' => $agentOwner && $this->jobs !== null,
            'models' => $agentOwner && $this->models !== null,
            'spend' => $agentOwner && $this->spend !== null,
            'modules' => $agentOwner && $this->modules !== null,
            'keys' => ($agentOwner && $this->apiKeys !== null) || ($m->role->may(Permission::Secrets) && $this->secrets !== null),
            'version' => $agentOwner && $this->version !== null,
        ];
        return array_keys(array_filter($on));
    }

    /**
     * The settings of a project: any level of access reads it, as the page of the project.
     *
     * @return array<string, mixed>
     * @throws AppChatError
     */
    public function project(Member $m, int $projectId): array {
        [$project, $level] = $this->readable($m, $projectId, 'manage.project');
        $policy = [];
        foreach ($this->policy === null ? [] : ($this->policy)($project) as $row) {
            $policy[] = ['key' => $row['key'], 'label' => self::policyLabel($row['key']), 'value' => $row['value']];
        }
        $people = [];
        if ($project->ownerId !== null && ($own = $this->members->find($project->ownerId)) !== null) {
            $people[] = ['id' => $own->id, 'name' => self::name($own), 'access' => 'own'];
        }
        $given = array_slice($this->projects->members($project->id), 0, self::ROWS_MAX);
        $known = $this->members->findMany(array_column($given, 'memberId'));
        foreach ($given as $access) {
            $found = $known[$access['memberId']] ?? null;
            if ($found !== null && $found->status === MemberStatus::Active) {
                $people[] = ['id' => $found->id, 'name' => self::name($found), 'access' => $access['access']];
            }
        }
        $places = [];
        foreach (array_slice($this->projects->placesOf($project->id), 0, self::ROWS_MAX) as $place) {
            if (!in_array($place['messenger'], self::SEEN_PLACES, true)) {
                continue;
            }
            $id = $place['messenger'] . ':' . $place['chatId'] . ($place['threadId'] === '' ? '' : ':' . $place['threadId']);
            // spec: brief/channels.md#зеркало-места — the owner of the project turns the mirror of a place on and off
            $mirror = $this->projects->mirrorOf($place['messenger'], $place['chatId'], $place['threadId']) ?? \OpenCCK\App\Service\ProjectMirror::byDefault($place['messenger']);
            $named = (string) new \OpenCCK\Domain\Messenger\Place($place['messenger'], $place['chatId'], $place['threadId']);
            $actions = $level === ProjectLevel::Owner && preg_match('~^[A-Za-z0-9_-]{1,20}:[A-Za-z0-9:_@.-]{1,120}(#[A-Za-z0-9._-]{1,64})?$~', $named) === 1
                ? [self::action($mirror ? 'mirror_off' : 'mirror_on', '/mirror ' . ($mirror ? 'off' : 'on') . ' ' . $named)] : [];
            $title = $this->placeTitle === null ? $place['chatId'] . ($place['threadId'] === '' ? '' : ' / ' . $place['threadId'])
                : ($this->placeTitle)(new \OpenCCK\Domain\Messenger\Place($place['messenger'], $place['chatId'], $place['threadId']));
            $places[] = ['id' => $id, 'kind' => $place['messenger'], 'title' => $title, 'mirror' => $mirror, 'mirrorCommand' => $named, 'actions' => $actions];
        }
        $jobs = [];
        foreach (array_slice($this->jobs?->ofProjects([$project->id]) ?? [], 0, self::ROWS_MAX) as $job) {
            $jobs[] = ['id' => $job->id, 'title' => $job->title, 'schedule' => $job->schedule, 'state' => $job->status];
        }
        $actions = [self::action('context', '/context ' . $project->id)];
        // spec: brief/members.md#секреты-проекта — the owner of the project and the owner of the agent keep its secrets
        $named = self::line($project->name);
        if ($level === ProjectLevel::Owner && $m->role->may(Permission::Secrets) && $named !== null) {
            $actions[] = self::action('project_secret', '/secret ' . $named . ': ' . self::VALUE, 'secret');
        }
        return [
            'project' => $project->id,
            'name' => $project->name,
            'goal' => $project->goal,
            'about' => $project->brief,
            'timezone' => $this->prefs?->get($project->id)['timezone'] ?? null,
            // spec: brief/client-app.md#параметры-проекта-в-управлении — what the settings may change, and with what
            'status' => $project->status,
            'quiet' => $this->prefs?->get($project->id)['quiet'] ?? null,
            'level' => $level->name,
            'edit' => $this->projectEdit === null ? [] : $this->edits($level),
            'tools' => $this->projectTools === null ? null : ($this->projectTools)($project),
            'limits' => $this->limits($project),
            // spec: brief/agent-loop.md#уровни-точки-сжатия — null: the value of the agent holds
            ...($this->compaction === null ? [] : ['compaction' => ($this->compaction)($project->id)]),
            // who may be given access: active people not in the project, for who may give it
            'people' => $level->atLeast(ProjectLevel::Full) && $this->projectEdit !== null ? $this->candidates(array_column($people, 'id')) : [],
            'policy' => $policy,
            'members' => $people,
            'places' => $places,
            'jobs' => $jobs,
            'actions' => $actions,
        ];
    }

    /**
     * @param list<int> $in the people of the project
     * @return list<array{id: int, name: string}>
     */
    private function candidates(array $in): array {
        $out = [];
        foreach ($this->members->all() as $p) {
            if ($p->status === MemberStatus::Active && $p->type === \OpenCCK\Domain\Entity\MemberType::Human && !in_array($p->id, $in, true)) {
                $out[] = ['id' => $p->id, 'name' => self::name($p)];
            }
        }
        return array_slice($out, 0, self::ROWS_MAX);
    }

    /** @return list<string> the changes of project.edit the member's level of the project allows */
    private function edits(ProjectLevel $level): array {
        $by = [
            ProjectLevel::Write->value => ['rename', 'brief'],
            ProjectLevel::Full->value => ['share', 'unshare'],
            ProjectLevel::Owner->value => ['goal', 'status', 'timezone', 'quiet', 'grant_tool', 'revoke_tool', 'set_limit', ...($this->compaction === null ? [] : ['context'])],
        ];
        $out = [];
        foreach ($by as $needs => $actions) {
            if ($level->value >= $needs) {
                $out = [...$out, ...$actions];
            }
        }
        return $out;
    }

    /** @return list<array{key: string, label: string, value: ?string}> every limit of the policy, set or not */
    private function limits(Project $project): array {
        $set = [];
        foreach ($this->policy === null ? [] : ($this->policy)($project) as $row) {
            $set[$row['key']] = $row['value'];
        }
        return array_map(static fn(string $key): array => ['key' => $key, 'label' => self::policyLabel($key), 'value' => $set[$key] ?? null], \OpenCCK\App\Service\ProjectPolicy::LIMITS);
    }

    /** Whether a skill can be read for the viewer (`manage.skill`). */
    public function opensSkills(): bool {
        return $this->skillOpen !== null;
    }

    /**
     * A skill for the viewer of the client: its text with the names of its files, or one file. The same read, places and
     * check as the agent's `skill_view`; it is not counted as an opening.
     *
     * spec: brief/client-app.md#просмотр-скилла
     *
     * @return array<string, mixed>
     */
    public function skill(Member $m, ?int $projectId, string $name, ?string $file): array {
        $open = $this->skillOpen;
        if ($open === null || !$m->isAgentOwner() || $m->status !== MemberStatus::Active) {
            throw $this->forbidden($m, 'skill');
        }
        $project = $projectId === null ? null : $this->readable($m, $projectId, 'manage.skill')[0];
        $got = $open($m, $project, $name, $file);
        if ($got === null) {
            throw new RpcError(t($file === null ? 'manage.skill.none' : 'manage.skill.no_file'), AppProtocol::NOT_FOUND);
        }
        return ['name' => $name, 'file' => $file, 'text' => $got['text'], 'header' => $got['header'] ?? '', 'files' => array_slice($got['files'], 0, 1000), 'size' => $got['binary'] ?? strlen($got['text']), 'binary' => isset($got['binary'])];
    }

    /** Whether a skill can be switched without a command in a chat (`manage.skill.turn`). */
    public function turnsSkills(): bool {
        return $this->skillTurn !== null && ($this->skillMarks)();
    }

    /**
     * Switches a skill on or off; in a project a skill of another place — for this project alone.
     *
     * spec: brief/skills-mcp.md#включение-и-выключение-скилла
     *
     * @return array{name: string, on: bool}
     */
    public function turnSkill(Member $m, ?int $projectId, string $name, bool $on): array {
        $turn = $this->skillTurn;
        if ($turn === null || !$m->isAgentOwner() || $m->status !== MemberStatus::Active) {
            throw $this->forbidden($m, 'skill');
        }
        $project = $projectId === null ? null : $this->readable($m, $projectId, 'manage.skill.turn')[0];
        if (!$turn($m, $project, $name, $on)) {
            throw new RpcError(t('manage.skill.no_turn'), AppProtocol::NOT_FOUND);
        }
        $this->logger->info('A skill is switched', ['member' => $m->id, 'project' => $projectId, 'skill' => $name, 'on' => $on]);
        return ['name' => $name, 'on' => $on];
    }

    /**
     * The skills of the agent or of a project, as `/skills` lists them — for the owner of the agent, as the command.
     *
     * @return array{items: list<array<string, mixed>>, actions: list<array<string, mixed>>}
     * @throws AppChatError
     */
    public function skills(Member $m, ?int $projectId): array {
        $skills = $this->skills;
        if ($skills === null || !$m->isAgentOwner() || $m->status !== MemberStatus::Active) {
            throw $this->forbidden($m, 'skills');
        }
        $project = $projectId === null ? null : $this->readable($m, $projectId, 'manage.skills')[0];
        // the command names the project: the chat it goes through stays in its own context, and one answer comes back
        $in = '/skill ' . ($project === null ? '' : 'project:' . $project->id . ': ');
        $marks = ($this->skillMarks)();
        $items = [];
        foreach (array_slice($skills($m, $project), 0, self::ROWS_MAX) as $skill) {
            $name = self::word($skill['name']);
            $actions = [];
            if ($name !== null && ($skill['waiting'] ?? false) !== true) {
                $actions[] = self::action('skill_show', $in . $name);
                if ($marks && ($skill['fixed'] ?? false) !== true) {
                    $actions[] = $skill['enabled'] ? self::action('skill_off', $in . $name . ' off') : self::action('skill_on', $in . $name . ' on');
                }
                if ($skill['source'] !== 'builtin' && $skill['source'] !== 'machine') {
                    $actions[] = self::action('skill_remove', $in . $name . ' remove', danger: true);
                }
            }
            $item = ['name' => $skill['name'], 'about' => mb_substr($skill['about'], 0, self::ABOUT_MAX), 'source' => $skill['source'], 'enabled' => $skill['enabled'], 'actions' => $actions];
            // spec: brief/skills-mcp.md#включение-и-выключение-скилла — the switch of a skill of another place is this project's
            if (($skill['here'] ?? false) === true) {
                $item['here'] = true;
            }
            // spec: brief/client-app.md#задания-и-службы-в-приложении — the place of the skill and what it hides
            if (isset($skill['where'])) {
                $item['where'] = mb_substr($skill['where'], 0, self::ABOUT_MAX);
            }
            if (isset($skill['shadows']) && $skill['shadows'] !== []) {
                $item['shadows'] = array_map(static fn(string $w): string => mb_substr($w, 0, self::ABOUT_MAX), array_slice($skill['shadows'], 0, 8));
            }
            $items[] = $item;
        }
        return ['items' => $items, 'actions' => [self::action('skill_import', $in . 'import ' . self::VALUE . ($project === null ? '' : ' project'), 'text')]];
    }

    /**
     * The MCP connections of a context, as `/mcp` lists them: a project's for whoever manages it, the agent's for the
     * owner of the agent, one's own for a member with the permission mcp.
     *
     * spec: brief/skills-mcp.md#как-сделано-команды-mcp — another context is managed by its own
     *
     * @return array{context: string, items: list<array<string, mixed>>, available: list<array<string, mixed>>, actions: list<array<string, mixed>>}
     * @throws AppChatError
     */
    public function mcp(Member $m, ?int $projectId, bool $own = false): array {
        $servers = $this->mcp;
        if ($servers === null || !$m->role->may(Permission::Mcp) || $m->status !== MemberStatus::Active) {
            throw $this->forbidden($m, 'mcp');
        }
        if ($projectId !== null) {
            $project = $this->readable($m, $projectId, 'manage.mcp')[0];
            if (!$m->isAgentOwner() && $project->ownerId !== $m->id) {
                throw $this->forbidden($m, 'mcp');
            }
            $context = WorkContext::project($project->id);
        } else {
            // the owner's MCP without a project are the agent's, unless their own are asked for
            $context = $m->isAgentOwner() && !$own ? WorkContext::GLOBAL : WorkContext::member($m->id);
        }
        $in = '/mcp ' . $context . ': ';
        $tools = $this->mcpTools ?? static fn(string $key): array => [];
        $items = [];
        $connected = [];
        foreach (array_slice($servers->inContext($context), 0, self::ROWS_MAX) as $s) {
            $connected[$s->name] = true;
            $state = self::state($s->status);
            $machine = \OpenCCK\App\Machine\MachineMcp::addressOf($s);
            $pending = in_array($s->status, [McpConnection::PENDING, McpConnection::CHANGED, McpConnection::NAMES], true);
            $name = self::word($s->name);
            $actions = [];
            if ($name !== null) {
                if ($state !== 'running') {
                    $actions[] = self::action($pending ? 'mcp_approve' : 'mcp_on', $in . 'on ' . $name);
                }
                if ($state !== 'off' && !$pending) {
                    $actions[] = self::action('mcp_off', $in . 'off ' . $name);
                }
                $actions[] = self::action('mcp_tools', $in . 'tools ' . $name . ' ' . self::VALUE, 'text');
                // an entry of a machine is taken out of .mcp.json on the machine, not here
                if ($machine === null) {
                    $actions[] = self::action('mcp_remove', $in . 'remove ' . $name, danger: true);
                }
            }
            $items[] = [
                'name' => $s->name,
                // spec: brief/skills-mcp.md#mcp-машины — an entry of a machine is named by its machine and folder
                'about' => mb_substr($machine === null ? \OpenCCK\App\Agent\Tool\Guard\SecretMasker::mask($s->url) : $this->machineName($machine['machine']) . sprintf(t('machine.mcp.where'), $machine['machine'], $machine['folder'] === \OpenCCK\App\Machine\MachineSkills::WORK ? t('machine.skills.work') : sprintf(t('machine.skills.project'), (int) substr($machine['folder'], strlen('project:'))), $machine['kind']), 0, self::ABOUT_MAX),
                'state' => $state,
                'error' => $state === 'failed' || $s->note !== '' ? ($s->note === '' ? null : mb_substr(\OpenCCK\App\Agent\Tool\Guard\SecretMasker::mask($s->note), 0, self::ABOUT_MAX)) : null,
                'tools' => array_slice($tools($s->key()), 0, self::ROWS_MAX),
                'secrets' => self::secretNames($s),
                'pending' => $pending,
                // spec: brief/client-app.md#задания-и-службы-в-приложении — the context of the entry
                'source' => $machine === null ? self::contextKind($context) : ($machine['folder'] === \OpenCCK\App\Machine\MachineSkills::WORK ? 'machine' : 'machine_project'),
                'actions' => $actions,
            ];
        }
        $available = [];
        foreach ($this->installs?->all() ?? [] as $install) {
            if (count($available) >= self::ROWS_MAX) {
                break;
            }
            if (isset($connected[$install->name]) || ($this->allowedIn !== null && !($this->allowedIn)($install->name, $context))) {
                continue;
            }
            // an install is connected by an entry of .mcp.json the agent writes (mcp_manage): no command for it
            $available[] = ['name' => $install->name, 'about' => mb_substr($install->source . ' · ' . ($install->revision ?? '—'), 0, self::ABOUT_MAX), 'actions' => []];
        }
        return ['context' => $context, 'items' => $items, 'available' => $available, 'actions' => [self::action('mcp_add', $in . 'add ' . self::VALUE, 'text')]];
    }

    /** The name of a machine before the words of its place; '' — not known. */
    private function machineName(int $id): string {
        $machine = $this->machines?->byId($id);
        return $machine === null ? '' : mb_substr($machine->name, 0, 64) . ' · ';
    }

    /** The kind of a context of MCP for the client app: `project`, `member` or `global`. */
    private static function contextKind(string $context): string {
        return str_starts_with($context, 'project:') ? 'project' : (str_starts_with($context, 'member:') ? 'member' : 'global');
    }

    /**
     * A section of the agent as blocks of rows with their actions.
     *
     * @return array{section: string, title: string, blocks: list<array<string, mixed>>}
     * @throws AppChatError
     * @throws RpcError a section this server does not know
     */
    public function agent(Member $m, string $section, bool $devicesOnly = false): array {
        if (!in_array($section, self::AGENT, true)) {
            throw new RpcError('section: one of ' . implode(', ', self::AGENT), AppProtocol::INVALID_PARAMS);
        }
        if (!in_array($section, $this->sections($m, false), true)) {
            throw $this->forbidden($m, $section);
        }
        $blocks = match ($section) {
            'members' => $this->peopleBlocks(),
            'machines' => $this->machineBlocks($m, $devicesOnly),
            'jobs' => $this->jobBlocks(),
            'models' => $this->modelBlocks(),
            'spend' => $this->spendBlocks(),
            'modules' => $this->moduleBlocks(),
            'keys' => $this->keyBlocks($m),
            default => $this->versionBlocks(),
        };
        return ['section' => $section, 'title' => t('manage.section.' . $section), 'blocks' => $blocks];
    }

    /** @return list<array<string, mixed>> */
    private function peopleBlocks(): array {
        $rows = [];
        // an agent of the network that lost its last key stays a member and looked as if it still came in
        $live = [];
        foreach ($this->peerKeys === null ? [] : ($this->peerKeys)() as $key) {
            $live[$key['member']] = ($live[$key['member']] ?? false) || !$key['revoked'];
        }
        foreach ($this->members->all() as $p) {
            if (count($rows) >= self::ROWS_MAX) {
                break;
            }
            if ($p->status === MemberStatus::Rejected) {
                continue;
            }
            // a member's role is changed by the agent at the owner's word (a card), not by a command
            $rows[] = self::row(self::name($p), \OpenCCK\App\Service\RoleCatalog::label($p->role) . (($live[$p->id] ?? true) ? '' : ' · ' . t('manage.members.key_revoked')), $p->status->value);
        }
        $blocks = [self::block('members', $rows)];
        if ($this->roles !== null) {
            $roles = [];
            foreach (array_slice($this->roles->all(), 0, self::ROWS_MAX) as $role) {
                $name = self::word($role['name']);
                $builtin = array_key_exists($role['name'], Role::BUILTIN);
                $roles[] = self::row($role['title'] === '' ? $role['name'] : $role['title'], $role['name'] . ': ' . implode(', ', $role['permissions']), null,
                    $name === null || $builtin ? [] : [self::action('role_remove', '/role remove ' . $name, danger: true)]);
            }
            $blocks[] = self::block('roles', $roles, [self::action('role_add', '/role add ' . self::VALUE, 'text')]);
        }
        return $blocks;
    }

    /**
     * @param bool $devicesOnly the client shows the machines by `machines.list` itself: only the devices of the app are left
     * @return list<array<string, mixed>>
     */
    private function machineBlocks(Member $m, bool $devicesOnly): array {
        $machines = $this->machines ?? throw new AppChatError(AppChatError::NOT_FOUND);
        $online = $this->online ?? static fn(int $id): bool => false;
        $rows = [];
        foreach ($machines->live() as $machine) {
            if (count($rows) >= self::ROWS_MAX) {
                break;
            }
            // as /machines: the owner of the agent sees every machine, a member their own
            if ($machine->status === Machine::REVOKED || (!$m->isAgentOwner() && $machine->memberId !== $m->id) || ($devicesOnly && $machine->type === Machine::TYPE_MACHINE)) {
                continue;
            }
            $rows[] = self::row($machine->name, '#' . $machine->id . ' · ' . $machine->type, $online($machine->id) ? 'online' : $machine->status, [
                self::action('machine_rename', '/machine name ' . $machine->id . ' ' . self::VALUE, 'text'),
                self::action('machine_off', '/machine - ' . $machine->id, danger: true),
            ]);
        }
        return [self::block($devicesOnly ? 'devices' : 'machines', $rows)];
    }

    /** @return list<array<string, mixed>> */
    private function jobBlocks(): array {
        $rows = [];
        foreach (array_slice($this->jobs?->list(null) ?? [], 0, self::ROWS_MAX) as $job) {
            // a job is set and changed by the agent (job_create, job_manage); a command binds the webhook of one by event
            $rows[] = self::row($job->title, $job->schedule . ($job->projectId === null ? '' : ' · #' . $job->projectId), $job->status,
                $job->byEvent() ? [self::action('job_hook', '/hook ' . $job->id . ' ' . self::VALUE, 'text')] : []);
        }
        return [self::block('jobs', $rows)];
    }

    /** @return list<array<string, mixed>> */
    private function modelBlocks(): array {
        $roles = [];
        foreach ($this->models === null ? [] : ($this->models)() as $role) {
            $setting = $this->modelLists[$role['role']] ?? null;
            $roles[] = self::row($role['role'], $role['model'], $role['by'],
                $setting === null ? [] : [self::action('models_set', '/set ' . $setting . ' ' . self::VALUE, 'text')]);
        }
        $history = [];
        foreach (array_slice($this->modelHistory === null ? [] : ($this->modelHistory)(), 0, self::ROWS_MAX) as $record) {
            $history[] = self::row('#' . $record['id'] . ' ' . $record['role'] . ' → ' . $record['model'], gmdate('Y-m-d H:i', $record['at']) . ' UTC', null,
                [self::action('models_rollback', '/models rollback ' . $record['id'])]);
        }
        return [self::block('models', $roles), ...$this->categoryBlocks(), self::block('model_history', $history)];
    }

    /**
     * A block for each category of models: its models in order, each with «up» and «remove», and «add» — a model of the
     * catalog chosen in a list with a search, or a name typed — and «set» for the whole list. The changes are commands
     * /models of the owner of the agent, with the checks of the tool model_list.
     *
     * spec: brief/models.md#списки-категорий-в-клиентском-приложении
     *
     * @return list<array<string, mixed>>
     */
    private function categoryBlocks(): array {
        $blocks = [];
        foreach ($this->categories === null ? [] : ($this->categories)() as $list) {
            $category = $list['category'];
            if (preg_match('/^[a-z]{1,20}$/', $category) !== 1) {
                continue;
            }
            $rows = [];
            foreach (array_slice($list['models'], 0, self::ROWS_MAX) as $i => $model) {
                // a name that could change the meaning of the command gets no actions
                $safe = preg_match('~^[A-Za-z0-9][A-Za-z0-9._:/@+-]{0,199}$~', $model) === 1;
                $rows[] = self::row($model, $i === 0 ? t('manage.models.first') : '#' . ($i + 1), null, $safe ? [
                    ...($i === 0 ? [] : [self::action('models_up', '/models up ' . $category . ' ' . $model)]),
                    self::action('models_remove', '/models remove ' . $category . ' ' . $model),
                ] : []);
            }
            $add = self::action('models_add', '/models add ' . $category . ' ' . self::VALUE, 'model', false, $category);
            $blocks[] = [
                'title' => sprintf(t('manage.block.model_list'), t('manage.category.' . $category), $list['setting']),
                'rows' => $rows,
                'actions' => [$add, self::action('models_set', '/models set ' . $category . ' ' . self::VALUE, 'text')],
            ];
        }
        return $blocks;
    }

    /** the days the section «Расход» shows: today, a week, a month */
    private const SPEND_DAYS = [1, 7, 30];

    /**
     * The spend on models: the sums of today, a week and a month, a week by models and by days. The same figures as
     * /usage, which tells the rest (the tools, the costliest runs).
     *
     * spec: brief/client-app.md#раздел-расход
     *
     * @return list<array<string, mixed>>
     */
    private function spendBlocks(): array {
        $spend = $this->spend;
        if ($spend === null) {
            return [];
        }
        $totals = [];
        $week = $spend(7);
        foreach (self::SPEND_DAYS as $days) {
            $got = $days === 7 ? $week : $spend($days);
            $cost = array_sum(array_map(static fn(array $r): float => $r['cost'], $got['models']));
            $calls = array_sum(array_map(static fn(array $r): int => $r['calls'], $got['models']));
            $totals[] = self::row(t('manage.spend.days_' . $days), self::usd($cost) . ' · ' . sprintf(t('manage.spend.calls'), $calls));
        }
        $models = [];
        foreach (array_slice($week['models'], 0, self::ROWS_MAX) as $r) {
            $models[] = self::row($r['model'], self::usd($r['cost']) . ' · ' . sprintf(t('manage.spend.calls'), $r['calls']));
        }
        $byDay = [];
        foreach (array_slice($week['days'], 0, self::ROWS_MAX) as $r) {
            $byDay[] = self::row($r['day'], self::usd($r['cost']) . ' · ' . sprintf(t('manage.spend.calls'), $r['calls']));
        }
        return [self::block('spend_total', $totals), self::block('spend_models', $models), self::block('spend_days', $byDay)];
    }

    private static function usd(float $cost): string {
        return '$' . number_format($cost, $cost >= 1.0 ? 2 : 4, '.', '');
    }

    /** @return list<array<string, mixed>> */
    private function moduleBlocks(): array {
        $rows = [];
        // a module of delivery is switched on by the administrator on the server (a profile of compose): no command
        foreach ($this->modules === null ? [] : ($this->modules)() as $name => $up) {
            $rows[] = self::row($name, '', $up ? 'up' : 'down');
        }
        return [self::block('modules', array_slice($rows, 0, self::ROWS_MAX))];
    }

    /** @return list<array<string, mixed>> */
    private function keyBlocks(Member $m): array {
        $blocks = [];
        if ($m->isAgentOwner() && $this->apiKeys !== null) {
            $rows = [];
            foreach (array_slice(($this->apiKeys)(), 0, self::ROWS_MAX) as $key) {
                $holder = $this->members->find($key['member']);
                $rows[] = self::row('#' . $key['id'] . ' ' . ($key['name'] === '' ? '—' : $key['name']), ($holder === null ? '?' : self::name($holder)) . ' (#' . $key['member'] . ')',
                    $key['used'] === null ? null : gmdate('Y-m-d H:i', $key['used']) . ' UTC', [self::action('apikey_revoke', '/apikey revoke ' . $key['id'], danger: true)]);
            }
            $blocks[] = self::block('api_keys', $rows, [self::action('apikey_new', '/apikey new ' . self::VALUE, 'text')]);
        }
        if ($m->role->may(Permission::Secrets) && $this->secrets !== null) {
            $rows = [];
            foreach (array_slice(($this->secrets)($m), 0, self::ROWS_MAX) as $secret) {
                $name = self::word($secret['name']);
                $rows[] = self::row($secret['name'], $secret['kind'], null, $name === null ? [] : [
                    self::action('secret_set', '/secret ' . $name . ' ' . self::VALUE, 'secret'),
                    self::action('secret_remove', '/secret - ' . $name, danger: true),
                ]);
            }
            $blocks[] = self::block('secrets', $rows, [self::action('secret_add', '/secret ' . self::VALUE, 'secret')]);
        }
        if ($this->sshKeys !== null) {
            $rows = [];
            foreach (array_slice(($this->sshKeys)($m), 0, self::ROWS_MAX) as $key) {
                $rows[] = self::row($key['name'], $key['where'] . ' · ' . $key['fingerprint'] . ($key['passphrase'] === null ? '' : ' · ' . sprintf(t('manage.ssh_keys.passphrase'), $key['passphrase'])));
            }
            // keys are made and handed to a project by the agent: the private part never leaves the sandbox
            $blocks[] = self::block('ssh_keys', $rows);
        }
        return $blocks;
    }

    /** @return list<array<string, mixed>> */
    private function versionBlocks(): array {
        [$application, $prompt] = $this->version ?? ['—', '—'];
        return [self::block('version', [
            self::row(t('manage.version.application'), $application),
            self::row(t('manage.version.prompt'), $prompt),
        ], [self::action('doctor', '/doctor'), self::action('restart', '/restart', danger: true)])];
    }

    /**
     * The rows of skills for the client app: each with its place — the project on a machine, the project, a machine,
     * the member (in a project — its owner), the global ones, built in —, the label of that place and the places a
     * nearer one hides; then the skills of machines that wait, with why.
     *
     * spec: brief/client-app.md#задания-и-службы-в-приложении — откуда скилл
     *
     * @param array<array-key, array{description: string, where: string, dir: ?string, owner: ?int, machine?: int, folder?: string, path?: string, skill?: string, holder?: int, shadows?: list<string>}> $catalog
     * @param array<array-key, array{views: int, last: ?int, created: int, pinned: bool, off: bool}> $stats
     * @param list<array{name: string, where: string, state: string}> $waiting skills of machines not given now, with why
     * @param ?Closure(array{description: string, where: string, dir: ?string, owner: ?int, machine?: int, folder?: string, path?: string, skill?: string, holder?: int, shadows?: list<string>}): bool $switchable whether the member can switch a skill here
     * @return list<array{name: string, about: string, source: string, where: string, enabled: bool, shadows?: list<string>, waiting?: bool, here?: bool, fixed?: bool}>
     */
    public static function skillItems(array $catalog, array $stats, array $waiting = [], ?Closure $switchable = null, bool $inProject = false): array {
        $items = [];
        foreach ($catalog as $name => $skill) {
            $source = match (true) {
                // spec: brief/skills-mcp.md#места-и-порядок — a skill of a machine, with its machine
                isset($skill['machine']) => ($skill['folder'] ?? '') === \OpenCCK\App\Machine\MachineSkills::WORK ? 'machine' : 'machine_project',
                $skill['dir'] === null => 'builtin',
                str_starts_with($skill['dir'], 'projects/') => 'project',
                $skill['owner'] === \OpenCCK\App\Skill\SkillLibrary::AGENT_OWNERS => 'global',
                default => 'member',
            };
            $about = isset($skill['machine']) ? $skill['description'] . ' · ' . $skill['where'] : $skill['description'];
            $item = ['name' => (string) $name, 'about' => $about, 'source' => $source, 'where' => $skill['where'], 'enabled' => !($stats[$name]['off'] ?? false)];
            if ($switchable !== null && !$switchable($skill)) {
                $item['fixed'] = true;
            } elseif ($inProject && $source !== 'project') {
                $item['here'] = true;
            }
            $shadows = $skill['shadows'] ?? [];
            if ($shadows !== []) {
                $item['shadows'] = $shadows;
            }
            $items[] = $item;
        }
        foreach ($waiting as $w) {
            $items[] = ['name' => $w['name'], 'about' => $w['where'] . ' · ' . t('skill.library.state.' . $w['state']), 'source' => 'machine', 'where' => $w['where'], 'enabled' => false, 'waiting' => true];
        }
        return $items;
    }

    /**
     * @return array{Project, ProjectLevel}
     * @throws AppChatError
     */
    private function readable(Member $m, int $projectId, string $action): array {
        $project = $m->status === MemberStatus::Active ? $this->projects->find($projectId) : null;
        $level = $project?->levelOf($m, $this->projects->memberLevel($project->id, $m->id));
        if ($project === null || $level === null) {
            $this->logger->notice('App management refused', ['member' => $m->id, 'project' => $projectId, 'action' => $action]);
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        return [$project, $level];
    }

    private function forbidden(Member $m, string $section): RpcError {
        $this->logger->notice('App management refused', ['member' => $m->id, 'section' => $section]);
        return new RpcError(t('manage.forbidden'), AppProtocol::FORBIDDEN);
    }

    /**
     * An action of a section: the command, its label and, for one that needs input, what is asked; a dangerous one asks
     * to confirm first.
     *
     * @param 'text'|'multiline'|'secret'|'model'|null $input `model` — a name of a model, chosen from the catalog of
     *        `manage.catalog` for the category of the action, or typed
     * @return array<string, mixed>
     */
    private static function action(string $id, string $command, ?string $input = null, bool $danger = false, ?string $category = null): array {
        $action = ['id' => $id, 'label' => t('manage.action.' . $id), 'command' => $command];
        if ($input !== null) {
            $action['input'] = ['label' => t('manage.input.' . $id), 'kind' => $input, 'placeholder' => t('manage.placeholder.' . $id)]
                + ($category === null ? [] : ['category' => $category]);
        }
        if ($danger) {
            $action['danger'] = true;
            $action['confirm'] = t('manage.confirm.' . $id);
        }
        return $action;
    }

    /**
     * @param list<array<string, mixed>> $actions
     * @return array<string, mixed>
     */
    private static function row(string $title, string $detail, ?string $state = null, array $actions = []): array {
        $row = ['title' => $title, 'detail' => $detail];
        if ($state !== null) {
            $row['state'] = $state;
        }
        $row['actions'] = $actions;
        return $row;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $actions
     * @return array<string, mixed>
     */
    private static function block(string $id, array $rows, array $actions = []): array {
        return ['title' => t('manage.block.' . $id), 'rows' => $rows, 'actions' => $actions];
    }

    /** spec: brief/skills-mcp.md#три-слоя-установленный-mcp-запись-подключение — the states of a connection, for the client */
    private static function state(string $status): string {
        return match ($status) {
            McpConnection::CONNECTED => 'running',
            McpConnection::ERROR => 'failed',
            McpConnection::DISABLED => 'off',
            McpConnection::PENDING, McpConnection::CHANGED, McpConnection::NAMES, McpConnection::CONNECTING, McpConnection::UPDATE => 'pending',
            default => 'stopped',
        };
    }

    /**
     * The names of the secrets a connection takes from the vault — never their values.
     *
     * @return list<string>
     */
    private static function secretNames(McpConnection $s): array {
        $names = $s->secret === null ? [] : [$s->secret];
        if ($s->entry !== null) {
            try {
                $names = [...$names, ...McpEntry::fromArray($s->name, $s->entry)->placeholders()];
            } catch (\InvalidArgumentException) {
            }
        }
        return array_slice(array_values(array_unique($names)), 0, self::ROWS_MAX);
    }

    private static function policyLabel(string $key): string {
        return t('manage.policy.' . str_replace('.', '_', $key));
    }

    /**
     * A name that stands in a command as one word, or null: letters, digits and `._-`, starting with a letter or a
     * digit. Nothing else passes — no white space or line separator of any kind (a second line would be a second
     * command with the rights of whoever sends it), no leading dash (a removal), no `*`, `/`, `:`, `{` or `}`.
     */
    private static function word(string $name): ?string {
        return strlen($name) <= 200 && preg_match('~^[\p{L}\p{N}][\p{L}\p{N}._-]*$~uD', $name) === 1 ? $name : null;
    }

    /** A name that stands at the end of a command line: as a word, with single spaces between its words. */
    private static function line(string $name): ?string {
        return strlen($name) <= 400 && preg_match('~^[\p{L}\p{N}][\p{L}\p{N}._-]*(?: [\p{L}\p{N}._-]+)*$~uD', $name) === 1 ? $name : null;
    }

    private static function name(Member $m): string {
        return $m->displayName ?? ('#' . $m->id);
    }
}
