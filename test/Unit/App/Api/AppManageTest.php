<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Mercurius\Device\RpcError;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Api\AppChats;
use OpenCCK\App\Api\AppHistory;
use OpenCCK\App\Api\AppManage;
use OpenCCK\App\Api\AppProtocol;
use OpenCCK\App\Api\CommandCatalog;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Permission;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Mcp\McpConnection;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Test\Support\InMemoryAppChatRepository;
use OpenCCK\Test\Support\InMemoryAppMessageRepository;
use OpenCCK\Test\Support\InMemoryGroupRepository;
use OpenCCK\Test\Support\InMemoryJobRepository;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMcpInstallRepository;
use OpenCCK\Test\Support\InMemoryMcpServerRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryProjectPrefRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use OpenCCK\Test\Support\InMemoryRoleRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

use function Mercurius\I18n\t;

/**
 * spec: brief/client-app.md#чтения-разделов-управления — the sections of management: reads by the rights of
 *      the commands, every action a command of the catalog
 */
final class AppManageTest extends TestCase {
    private InMemoryMemberRepository $members;
    private InMemoryProjectRepository $projects;
    /** @var \ArrayObject<int, array<string, mixed>> what the settings of a project asked project_edit for */
    private \ArrayObject $edits;
    private InMemoryMcpServerRepository $mcp;
    private AppProtocol $protocol;
    private Member $agentOwner;
    private Member $roman;
    private Member $vera;
    private Member $other;
    private Member $operator;
    private Project $project;

    protected function setUp(): void {
        parent::setUp();
        Role::define('operator', 'Operator', 25, [Permission::Mcp, Permission::Machines]);
        $this->members = new InMemoryMemberRepository();
        $this->agentOwner = $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->roman = $this->person('77', 'Roman', Role::user());
        $this->vera = $this->person('78', 'Vera', Role::user());
        $this->other = $this->person('79', 'Other', Role::reader());
        $this->operator = $this->person('80', 'Operator', Role::of('operator'));
        $this->projects = new InMemoryProjectRepository();
        $this->project = $this->projects->create('Work', 'ship it', $this->roman->id);
        $this->projects->share($this->project->id, $this->vera->id, 'write', $this->roman->id);
        $chatRows = new InMemoryAppChatRepository();
        $chats = new AppChats($chatRows, $this->projects, new InMemoryGroupRepository(), $this->members, new NullLogger());
        $this->protocol = new AppProtocol($chats, new AppHistory(new InMemoryAppMessageRepository(), 'Mercurius', $chatRows), new WebsocketMessenger(), static fn(IncomingMessage $m): bool => true, new NullLogger());
        $this->protocol->useSettings(static fn(): array => []);

        $manage = new AppManage($this->projects, $this->members, new NullLogger());
        $prefs = new InMemoryProjectPrefRepository();
        $prefs->save($this->project->id, 'Europe/Moscow', null);
        $jobs = new InMemoryJobRepository();
        $job = $jobs->create($this->roman->id, 'telegram', '1', 'Daily report', 'p', '0 9 * * *', null);
        $jobs->setProject($job->id, $this->project->id);
        $manage->useProjects($prefs, static fn(Project $p): array => [['key' => 'tools', 'value' => 'shell'], ['key' => 'sandbox.processes', 'value' => '50']], $jobs);
        $this->edits = new \ArrayObject();
        $edits = $this->edits;
        $manage->useProjectEdit(
            static fn(Project $p): array => ['granted' => ['shell'], 'available' => ['web']],
            static function (Member $m, array $args) use ($edits): array {
                $edits->append($args);
                return ['ok' => true, 'text' => 'done'];
            },
        );
        $manage->useCompaction(static fn(int $project): string => '40%');
        $manage->useSkills(static fn(Member $m, ?Project $p): array => [
            ['name' => 'deploy', 'about' => 'How to deploy', 'source' => $p === null ? 'agent' : 'project', 'enabled' => true],
            ['name' => 'web', 'about' => 'Built in', 'source' => 'builtin', 'enabled' => false],
            ['name' => "bad name\n/set X 1", 'about' => 'A name a command cannot carry', 'source' => 'agent', 'enabled' => true],
        ], static fn(): bool => true, static fn(Member $m, ?Project $p, string $name, ?string $file): ?array => $name !== 'deploy' ? null
            : ($file === null ? ['text' => '# Deploy', 'files' => ['scripts/a/run.sh'], 'header' => 'license: MIT'] : ['text' => '', 'files' => [], 'binary' => 9]), function (Member $m, ?Project $p, string $name, bool $on): bool {
                $this->turned[] = [$p?->id, $name, $on];
                return $name === 'deploy';
            });
        $this->mcp = new InMemoryMcpServerRepository();
        $installs = new InMemoryMcpInstallRepository();
        $installs->add('mail', 'https://github.com/example/mail', $this->agentOwner->id);
        $manage->useMcp($this->mcp, static fn(string $key): array => $key === 'global|notes' ? ['notes_list'] : [], $installs);
        $machines = new InMemoryMachineRepository();
        $machines->add($this->operator->id, null, 'laptop', \OpenCCK\Domain\Machine\Machine::TYPE_MACHINE, 'SHA256:' . str_repeat('01', 32), 'pem', ['os' => 'linux', 'arch' => 'amd64', 'host' => 'h', 'user' => 'u'], \OpenCCK\Domain\Machine\Machine::ACTIVE, 'ws:p1', null);
        $machines->add($this->roman->id, null, 'pc', \OpenCCK\Domain\Machine\Machine::TYPE_MACHINE, 'SHA256:' . str_repeat('02', 32), 'pem', ['os' => 'linux', 'arch' => 'amd64', 'host' => 'h', 'user' => 'u'], \OpenCCK\Domain\Machine\Machine::ACTIVE, 'ws:p2', null);
        $manage->useMachines($machines, static fn(int $id): bool => true);
        $roles = new InMemoryRoleRepository();
        $roles->save('editor', 'Editor', 40, ['tools'], []);
        $manage->useRoles($roles);
        $manage->useModels(
            static fn(): array => [['role' => 'main', 'model' => 'openrouter:a/b', 'by' => 'owner']],
            static fn(): array => [['id' => 7, 'role' => 'main', 'model' => 'openrouter:a/c', 'at' => 1_700_000_000]],
            \OpenCCK\App\Agent\Model\ModelLists::TEXT,
            static fn(): array => [
                ['category' => 'main', 'setting' => 'LLM_MAIN_MODELS', 'models' => ['openrouter:a/b', 'gemini:flash']],
                ['category' => 'speech', 'setting' => 'MEDIA_SPEECH_MODELS', 'models' => ["bad\n/set X 1", 'parakeet:unified-asr-0.6b']],
                ['category' => 'image', 'setting' => 'MEDIA_IMAGE_MODELS', 'models' => []],
            ],
        );
        $manage->useModelBoard(
            static fn(): array => ['choice' => null, 'now' => 'parakeet:unified-asr-0.6b', 'options' => ['parakeet:unified-asr-0.6b', 'nemotron:streaming'], 'speakers' => true],
            static fn(string $model): ?string => $model === 'gemini:flash' ? '1000K · $0.1/$0.4' : null,
        );
        $manage->useSpend(static fn(int $days): array => [
            'models' => [['model' => 'gemini:flash', 'calls' => 3 * $days, 'cost' => 0.01 * (float) $days]],
            'days' => [['day' => '2026-12-18', 'calls' => 3, 'cost' => 0.01]],
        ]);
        $manage->useModules(static fn(): array => ['browser' => true, 'whisper' => false]);
        $manage->useKeys(
            static fn(): array => [['id' => 3, 'member' => 1, 'name' => 'laptop', 'created' => 1, 'used' => null]],
            static fn(Member $m): array => [['name' => 'db-password', 'kind' => 'password']],
        );
        $manage->useSshKeys(static fn(Member $m): array => [
            ['name' => 'id_ed25519', 'where' => 'own', 'fingerprint' => 'SHA256:abc', 'passphrase' => null],
            ['name' => 'deploy', 'where' => 'project LessTalk', 'fingerprint' => 'SHA256:def', 'passphrase' => 'DEPLOY_PASS'],
        ]);
        $manage->useVersion('1.2.3', '13');
        $this->protocol->useManage($manage);
    }

    protected function tearDown(): void {
        Role::reset();
        parent::tearDown();
    }

    private function person(string $id, string $name, Role $role): Member {
        $m = $this->members->createVisitor('telegram', $id, $name);
        return $this->members->decideVisitor($m->id, $role, MemberStatus::Active) ?? $m;
    }

    /** @return array<array-key, mixed> */
    private function result(Member $m, string $method, mixed $params = []): array {
        $result = $this->protocol->call($m, 1, $method, $params);
        self::assertIsArray($result);
        return $result;
    }

    /** @return array{int, string} */
    private function refusal(Member $m, string $method, mixed $params = []): array {
        try {
            $this->protocol->call($m, 1, $method, $params);
        } catch (RpcError $e) {
            return [$e->getCode(), $e->getMessage()];
        }
        self::fail('No refusal of ' . $method);
    }

    /** @return list<array<array-key, mixed>> */
    private static function rows(mixed $value): array {
        self::assertIsArray($value);
        $out = [];
        foreach ($value as $row) {
            self::assertIsArray($row);
            $out[] = $row;
        }
        return $out;
    }

    /** @return list<mixed> the commands of a list of actions */
    private static function commands(mixed $actions): array {
        return array_column(self::rows($actions), 'command');
    }

    public function testHelloNamesTheSectionsByTheRightsOfTheCommands(): void {
        $offered = $this->result($this->agentOwner, 'app.hello');
        self::assertSame(['skills', 'mcp', 'settings', 'members', 'machines', 'jobs', 'models', 'spend', 'modules', 'keys', 'version'], $offered['manage'] ?? null);
        self::assertContains('manage', (array) ($offered['features'] ?? []));
        self::assertContains('manage.models', (array) ($offered['features'] ?? []));
        self::assertNotContains('manage.models', (array) ($this->result($this->vera, 'app.hello')['features'] ?? []));
        self::assertSame(['keys'], $this->result($this->vera, 'app.hello')['manage'] ?? null, 'a user keeps secrets, nothing else');
        self::assertSame([], $this->result($this->other, 'app.hello')['manage'] ?? null);
        self::assertSame(['mcp', 'machines'], $this->result($this->operator, 'app.hello')['manage'] ?? null);
    }

    public function testTheProjectIsReadByItsPeopleAndItsSecretActionIsTheOwners(): void {
        $page = $this->result($this->vera, 'manage.project', ['project' => $this->project->id]);

        self::assertSame(['project', 'name', 'goal', 'about', 'timezone', 'status', 'quiet', 'level', 'edit', 'tools', 'limits', 'compaction', 'people', 'policy', 'members', 'places', 'jobs', 'actions'], array_keys($page));
        // spec: brief/client-app.md#параметры-проекта-в-управлении — a writer renames and describes, its owner changes the rest
        self::assertSame(['rename', 'brief'], $page['edit']);
        self::assertSame('Write', $page['level']);
        self::assertSame(['granted' => ['shell'], 'available' => ['web']], $page['tools']);
        self::assertSame(['key' => 'sandbox.processes', 'value' => '50'], array_intersect_key(self::rows($page['limits'])[6] ?? [], ['key' => 1, 'value' => 1]));
        self::assertSame('Europe/Moscow', $page['timezone']);
        self::assertSame([[$this->roman->id, 'own'], [$this->vera->id, 'write']], array_map(static fn(array $p): array => [$p['id'] ?? null, $p['access'] ?? null], self::rows($page['members'])));
        self::assertSame(['Daily report'], array_column((array) $page['jobs'], 'title'));
        self::assertSame(['tools', 'sandbox.processes'], array_column((array) $page['policy'], 'key'));
        self::assertSame(['context'], array_column((array) $page['actions'], 'id'), 'a writer does not keep the secrets of the project');

        self::assertSame([], $page['people'], 'a writer does not give access');
        $own = $this->result($this->roman, 'manage.project', ['project' => $this->project->id]);
        $people = array_column(self::rows($own['people'] ?? null), 'id');
        self::assertContains($this->other->id, $people, 'who may be given access');
        self::assertNotContains($this->vera->id, $people, 'who has it already');
        $secret = array_values(array_filter(self::rows($own['actions']), static fn(array $a): bool => ($a['id'] ?? null) === 'project_secret'))[0] ?? [];
        self::assertSame('/secret Work: {value}', $secret['command'] ?? null);
        self::assertSame(['label' => 'Имя, значение и сайт', 'kind' => 'secret', 'placeholder' => 'db-password s3cr3t example.com'], $secret['input'] ?? null);

        self::assertSame(-32004, $this->refusal($this->other, 'manage.project', ['project' => $this->project->id])[0]);
    }

    public function testSkillsAreTheAgentOwnersAsTheCommand(): void {
        [$code, $text] = $this->refusal($this->vera, 'manage.skills');
        self::assertSame(-32003, $code);
        self::assertNotSame('', $text);
        self::assertStringNotContainsString('manage.', $text, 'a text in the member\'s language');

        $agent = $this->result($this->agentOwner, 'manage.skills', ['project' => null]);
        $items = self::rows($agent['items']);
        self::assertSame(['deploy', 'web', "bad name\n/set X 1"], array_column($items, 'name'));
        self::assertSame(['/skill deploy', '/skill deploy off', '/skill deploy remove'], self::commands($items[0]['actions'] ?? null));
        self::assertSame(['/skill web', '/skill web on'], self::commands($items[1]['actions'] ?? null), 'a built-in skill is not removed');
        self::assertSame([], $items[2]['actions'] ?? null, 'a name a command cannot carry gets no action');

        $project = $this->result($this->agentOwner, 'manage.skills', ['project' => $this->project->id]);
        self::assertSame("/skill project:{$this->project->id}: import {value} project", self::commands($project['actions'])[0] ?? null);
    }

    /** spec: brief/client-app.md#просмотр-скилла */
    public function testASkillOpensForTheAgentOwnerOnly(): void {
        self::assertSame(-32003, $this->refusal($this->vera, 'manage.skill', ['name' => 'deploy'])[0]);
        self::assertContains('manage.skill', (array) ($this->result($this->agentOwner, 'app.hello')['features'] ?? []));
        self::assertNotContains('manage.skill', (array) ($this->result($this->vera, 'app.hello')['features'] ?? []));
        $skill = $this->result($this->agentOwner, 'manage.skill', ['project' => $this->project->id, 'name' => 'deploy']);
        self::assertSame(['name' => 'deploy', 'file' => null, 'text' => '# Deploy', 'header' => 'license: MIT', 'files' => ['scripts/a/run.sh'], 'size' => 8, 'binary' => false], $skill);
        $file = $this->result($this->agentOwner, 'manage.skill', ['name' => 'deploy', 'file' => 'assets/a.png']);
        self::assertSame([true, 9], [$file['binary'], $file['size']]);
        self::assertSame(-32004, $this->refusal($this->agentOwner, 'manage.skill', ['name' => 'gone'])[0]);
        self::assertSame(-32004, $this->refusal($this->agentOwner, 'manage.skill', ['name' => 'deploy', 'project' => 9999])[0]);
    }

    /** @var list<array{?int, string, bool}> */
    private array $turned = [];

    // spec: brief/skills-mcp.md#включение-и-выключение-скилла
    public function testASkillIsSwitchedByTheAgentOwner(): void {
        self::assertSame(-32003, $this->refusal($this->vera, 'manage.skill.turn', ['name' => 'deploy', 'on' => false])[0]);
        self::assertContains('manage.skill.turn', (array) ($this->result($this->agentOwner, 'app.hello')['features'] ?? []));
        self::assertSame(['name' => 'deploy', 'on' => false], $this->result($this->agentOwner, 'manage.skill.turn', ['project' => $this->project->id, 'name' => 'deploy', 'on' => false]));
        self::assertSame([[$this->project->id, 'deploy', false]], $this->turned);
        self::assertSame(-32004, $this->refusal($this->agentOwner, 'manage.skill.turn', ['name' => 'gone', 'on' => true])[0]);
    }

    public function testMcpOfAContextNamesSecretsAndNeverTheirValues(): void {
        $this->mcp->add('global', 'notes', 'https://notes.example/mcp', 'notes-token');
        $this->mcp->update('global', 'notes', McpConnection::CONNECTED, 'h');
        $this->mcp->add('global', 'mail', 'https://mail.example/mcp', null);

        $page = $this->result($this->agentOwner, 'manage.mcp');
        self::assertSame('global', $page['context']);
        $items = self::rows($page['items']);
        self::assertSame([['mail', 'pending', true], ['notes', 'running', false]], array_map(static fn(array $i): array => [$i['name'] ?? null, $i['state'] ?? null, $i['pending'] ?? null], $items));
        self::assertSame(['notes-token'], $items[1]['secrets'] ?? null);
        self::assertSame(['notes_list'], $items[1]['tools'] ?? null);
        self::assertSame(['/mcp global: on mail', '/mcp global: tools mail {value}', '/mcp global: remove mail'], self::commands($items[0]['actions'] ?? null));
        self::assertSame([], $page['available'], 'an install already connected is not offered again');

        self::assertSame(-32003, $this->refusal($this->vera, 'manage.mcp')[0], 'without the permission mcp');
        self::assertSame(-32004, $this->refusal($this->operator, 'manage.mcp', ['project' => $this->project->id])[0], 'a project one has no access to looks missing');
        $this->projects->share($this->project->id, $this->operator->id, 'write', $this->roman->id);
        self::assertSame(-32003, $this->refusal($this->operator, 'manage.mcp', ['project' => $this->project->id])[0], 'a writer does not manage the MCP of the project');
        self::assertSame('member:' . $this->operator->id, $this->result($this->operator, 'manage.mcp')['context']);
        self::assertSame('project:' . $this->project->id, $this->result($this->agentOwner, 'manage.mcp', ['project' => $this->project->id])['context']);
    }

    public function testSectionsOfTheAgentGoToWhoMayAndRefuseTheRest(): void {
        self::assertSame(-32003, $this->refusal($this->vera, 'manage.agent', ['section' => 'members'])[0]);
        self::assertSame(-32003, $this->refusal($this->other, 'manage.agent', ['section' => 'keys'])[0]);
        self::assertSame(-32602, $this->refusal($this->agentOwner, 'manage.agent', ['section' => 'nope'])[0]);

        $machines = $this->result($this->operator, 'manage.agent', ['section' => 'machines']);
        self::assertSame(['laptop'], array_column(self::rows(self::rows($machines['blocks'])[0]['rows'] ?? null), 'title'), 'a member sees their own machines');
        // spec: brief/client-app.md#задания-и-службы-в-приложении — the app lists the machines itself, the devices are left
        self::assertSame([], self::rows($this->result($this->operator, 'manage.agent', ['section' => 'machines', 'devices' => true])['blocks'])[0]['rows'] ?? null);

        $keys = $this->result($this->vera, 'manage.agent', ['section' => 'keys']);
        self::assertCount(2, (array) $keys['blocks'], 'the keys of the API are the agent owner\'s');
        $ssh = self::rows(self::rows($keys['blocks'])[1]['rows'] ?? null);
        self::assertSame(['id_ed25519', 'deploy'], array_column($ssh, 'title'), 'own keys and those of a project side by side');
        self::assertStringContainsString('project LessTalk', json_encode($ssh[1] ?? [], JSON_THROW_ON_ERROR));
        self::assertSame(['/secret db-password {value}', '/secret - db-password'], self::commands(self::rows(self::rows($keys['blocks'])[0]['rows'] ?? null)[0]['actions'] ?? null));

        foreach (AppManage::AGENT as $section) {
            $page = $this->result($this->agentOwner, 'manage.agent', ['section' => $section]);
            self::assertSame(['section', 'title', 'blocks'], array_keys($page));
            self::assertNotSame([], $page['blocks'], $section);
        }
    }

    /** spec: brief/models.md#списки-категорий-в-клиентском-приложении — a block for every category, its changes are /models */
    public function testEveryCategoryOfModelsIsABlockWithItsCommands(): void {
        $blocks = $this->result($this->agentOwner, 'manage.agent', ['section' => 'models'])['blocks'];
        self::assertIsArray($blocks);
        $titles = array_column($blocks, 'title');
        self::assertContains(sprintf(t('manage.block.model_list'), t('manage.category.main'), 'LLM_MAIN_MODELS'), $titles);
        self::assertContains(sprintf(t('manage.block.model_list'), t('manage.category.image'), 'MEDIA_IMAGE_MODELS'), $titles, 'an empty category is shown to be filled');
        $main = self::rows($blocks)[1];
        $rows = self::rows($main['rows'] ?? null);
        self::assertSame(['/models remove main openrouter:a/b'], self::commands($rows[0]['actions'] ?? null), 'the first has no «up»');
        self::assertSame(['/models up main gemini:flash', '/models remove main gemini:flash'], self::commands($rows[1]['actions'] ?? null));
        $actions = self::rows($main['actions'] ?? null);
        self::assertSame(['/models add main {value}', '/models set main {value}'], self::commands($actions));
        self::assertSame(['label' => t('manage.input.models_add'), 'kind' => 'model', 'placeholder' => t('manage.placeholder.models_add'), 'category' => 'main'], $actions[0]['input'] ?? null);
        $speech = self::rows(self::rows($blocks)[2]['rows'] ?? null);
        self::assertSame([], $speech[0]['actions'] ?? null, 'a name that could change the command gets no action');
    }

    /** spec: brief/client-app.md#раздел-модели — the models in tabs: each category with the words of its models, the roles, a live conversation */
    public function testTheBoardOfModelsIsTheAgentOwners(): void {
        $board = $this->result($this->agentOwner, 'manage.models');
        self::assertSame(['categories', 'roles', 'history', 'talk'], array_keys($board));
        $categories = self::rows($board['categories']);
        self::assertSame(['main', 'speech', 'image'], array_column($categories, 'category'));
        self::assertSame([['id' => 'openrouter:a/b', 'detail' => ''], ['id' => 'gemini:flash', 'detail' => '1000K · $0.1/$0.4']], $categories[0]['models'] ?? null);
        self::assertSame([['role' => 'main', 'model' => 'openrouter:a/b', 'by' => 'owner']], $board['roles']);
        self::assertSame(['choice' => null, 'now' => 'parakeet:unified-asr-0.6b', 'options' => ['parakeet:unified-asr-0.6b', 'nemotron:streaming'], 'speakers' => true], $board['talk']);
        self::assertSame(-32003, $this->refusal($this->vera, 'manage.models')[0]);
    }

    /** spec: brief/channels.md#зеркало-места — a place of the project names its mirror; its owner turns it on and off */
    public function testAPlaceOfTheProjectNamesItsMirror(): void {
        $this->projects->activate('telegram', '-100', $this->project->id, '5');
        $this->projects->activate('ws', 'ws:c53', $this->project->id);
        $places = self::rows($this->result($this->roman, 'manage.project', ['project' => $this->project->id])['places'] ?? null);
        $by = array_column($places, null, 'kind');
        self::assertTrue($by['telegram']['mirror'] ?? null, 'a place of a messenger takes part');
        self::assertSame(['/mirror off telegram:-100#5'], self::commands($by['telegram']['actions'] ?? null));
        self::assertFalse($by['ws']['mirror'] ?? null, 'a chat of the client app keeps to itself');
        self::assertSame(['/mirror on ws:ws:c53'], self::commands($by['ws']['actions'] ?? null));
        $read = self::rows($this->result($this->vera, 'manage.project', ['project' => $this->project->id])['places'] ?? null);
        self::assertSame([[], []], array_column($read, 'actions'), 'who may only write does not change it');
    }

    /** spec: brief/client-app.md#параметры-проекта-в-управлении — a change of a project goes to project_edit with only its own fields */
    public function testAProjectIsChangedInPlaceByItsLevel(): void {
        self::assertSame(['ok' => true, 'text' => 'done'], $this->result($this->vera, 'project.edit', ['project' => $this->project->id, 'action' => 'brief', 'text' => 'Site', 'evil' => 'x']));
        self::assertSame([['action' => 'brief', 'project' => 'Work', 'text' => 'Site']], $this->edits->getArrayCopy());
        self::assertSame(-32003, $this->refusal($this->vera, 'project.edit', ['project' => $this->project->id, 'action' => 'goal', 'text' => 'x'])[0], 'the goal is its owner\'s');
        self::assertSame(-32602, $this->refusal($this->roman, 'project.edit', ['project' => $this->project->id, 'action' => 'delete'])[0], 'no deleting from here');
        self::assertSame(-32004, $this->refusal($this->other, 'project.edit', ['project' => $this->project->id, 'action' => 'brief', 'text' => 'x'])[0]);
        $this->result($this->roman, 'project.edit', ['project' => $this->project->id, 'action' => 'set_limit', 'limit' => 'max_turns', 'value' => 40]);
        self::assertSame(['action' => 'set_limit', 'project' => 'Work', 'limit' => 'max_turns', 'value' => 40], $this->edits->getArrayCopy()[1] ?? null);
        $this->result($this->roman, 'project.edit', ['project' => $this->project->id, 'action' => 'context', 'point' => '40%']);
        self::assertSame(['action' => 'context', 'project' => 'Work', 'point' => '40%'], $this->edits->getArrayCopy()[2] ?? null);
        self::assertContains('context', (array) ($this->result($this->roman, 'manage.project', ['project' => $this->project->id])['edit'] ?? []));
    }

    /** spec: brief/client-app.md#раздел-расход — today, a week and a month, a week by models and by days */
    public function testTheSpendIsASectionOfItsOwn(): void {
        $blocks = self::rows($this->result($this->agentOwner, 'manage.agent', ['section' => 'spend'])['blocks']);
        self::assertSame([t('manage.block.spend_total'), t('manage.block.spend_models'), t('manage.block.spend_days')], array_column($blocks, 'title'));
        $totals = self::rows($blocks[0]['rows'] ?? null);
        self::assertSame([t('manage.spend.days_1'), t('manage.spend.days_7'), t('manage.spend.days_30')], array_column($totals, 'title'));
        self::assertSame('$0.0700 · ' . sprintf(t('manage.spend.calls'), 21), $totals[1]['detail'] ?? null, 'the sum before the calls, where the client shows it');
        self::assertSame(-32003, $this->refusal($this->vera, 'manage.agent', ['section' => 'spend'])[0]);
    }

    /** spec: brief/models.md#списки-категорий-в-клиентском-приложении — the models of the catalog for «add», only to the agent owner */
    public function testTheCatalogForAddIsTheAgentOwners(): void {
        $stores = new \OpenCCK\Test\Support\InMemoryModelStores();
        $stores->replace('openrouter', [
            new \Mercurius\Llm\ModelCatalog\ModelInfo('acme/chat', 'Acme Chat', 128000, 0.000001, 0.000002, ['text'], ['text'], ['tools'], 4096),
            new \Mercurius\Llm\ModelCatalog\ModelInfo('acme/eye', 'Acme Eye', 32000, 0.000001, 0.000002, ['text', 'image'], ['text'], ['tools'], 4096),
            new \Mercurius\Llm\ModelCatalog\ModelInfo('acme/paint', 'Acme Paint', null, 0.0, 0.0, ['text'], ['image'], [], 4096),
        ]);
        $this->protocol->useModelCatalog(new \OpenCCK\App\Agent\Model\ModelCatalogView($stores, ['openrouter']));

        self::assertSame([['id' => 'openrouter:acme/eye', 'detail' => '32K · $1/$2']], $this->result($this->agentOwner, 'manage.catalog', ['category' => 'vision'])['items']);
        self::assertSame([['id' => 'openrouter:acme/paint', 'detail' => '']], $this->result($this->agentOwner, 'manage.catalog', ['category' => 'image'])['items'], 'no price per token is no price');
        self::assertSame(['openrouter:acme/chat'], array_column(self::rows($this->result($this->agentOwner, 'manage.catalog', ['category' => 'main', 'query' => 'chat'])['items'] ?? null), 'id'));
        self::assertSame(-32602, $this->refusal($this->agentOwner, 'manage.catalog', ['category' => 'nope'])[0]);
        self::assertSame(-32003, $this->refusal($this->vera, 'manage.catalog', ['category' => 'vision'])[0]);
    }

    /** a name that could carry a second line, a removal, a mask or a placeholder gets no action that names it */
    public function testANameOutsideTheStrictPatternGetsNoActionNamingIt(): void {
        foreach (["x\u{2028}/role add evil", "x\u{0085}/role add evil", "x\u{000B}/role add evil", "x\u{2029}y", '- foo', '*', '*: x', 'a{value}b', '/set', 'Work '] as $name) {
            $project = $this->projects->create($name, '', $this->roman->id);
            $page = $this->result($this->roman, 'manage.project', ['project' => $project->id]);
            self::assertSame(['/context ' . $project->id], self::commands($page['actions']), json_encode($name, JSON_THROW_ON_ERROR));
        }
        $manage = new AppManage($this->projects, $this->members, new NullLogger());
        $manage->useSkills(static fn(Member $m, ?Project $p): array => [
            ['name' => "deploy\u{2028}/set X 1", 'about' => '', 'source' => 'agent', 'enabled' => true],
            ['name' => '-x', 'about' => '', 'source' => 'agent', 'enabled' => true],
            ['name' => 'a{value}', 'about' => '', 'source' => 'agent', 'enabled' => true],
        ], static fn(): bool => true);
        $this->protocol->useManage($manage);
        foreach (self::rows($this->result($this->agentOwner, 'manage.skills')['items']) as $item) {
            self::assertSame([], $item['actions'] ?? null);
        }
    }

    /** every action is a command the chat service knows: the client sends it as it is, with {value} put in */
    public function testEveryActionIsACommandOfTheCatalog(): void {
        $this->mcp->add('global', 'notes', 'https://notes.example/mcp', 'notes-token');
        $pages = [
            $this->result($this->agentOwner, 'manage.project', ['project' => $this->project->id]),
            $this->result($this->roman, 'manage.project', ['project' => $this->project->id]),
            $this->result($this->agentOwner, 'manage.skills'),
            $this->result($this->agentOwner, 'manage.skills', ['project' => $this->project->id]),
            $this->result($this->agentOwner, 'manage.mcp'),
        ];
        foreach (AppManage::AGENT as $section) {
            $pages[] = $this->result($this->agentOwner, 'manage.agent', ['section' => $section]);
        }
        $commands = [];
        array_walk_recursive($pages, static function (mixed $value, mixed $key) use (&$commands): void {
            if ($key === 'command' && is_string($value)) {
                $commands[] = $value;
            }
        });
        self::assertGreaterThan(20, count($commands));
        foreach ($commands as $command) {
            foreach (explode("\n", str_replace(AppManage::VALUE, 'x', $command)) as $line) {
                self::assertMatchesRegularExpression('~^/([a-z]+)(\s|$)~', $line, $command);
                self::assertArrayHasKey(substr((string) strtok($line, ' '), 1), CommandCatalog::COMMANDS, $command);
            }
        }
    }

    /** spec: brief/client-app.md#чтения-разделов-управления — in the language of the interface; a released client names none */
    public function testSectionsComeInTheLanguageTheClientNames(): void {
        $catalogs = \Mercurius\I18n\Catalogs::bundled();
        $languages = new \OpenCCK\Infrastructure\I18n\ScopedTranslator(new \Mercurius\I18n\CatalogTranslator('ru', $catalogs), $catalogs);
        $before = \Mercurius\I18n\Lang::current();
        \Mercurius\I18n\Lang::use($languages);
        $this->protocol->useLanguages($languages);
        try {
            $read = fn(array $with): string => json_encode([
                $this->protocol->call($this->agentOwner, 1, 'manage.agent', ['section' => 'members'] + $with),
                $this->protocol->call($this->agentOwner, 1, 'commands.list', $with),
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $russian = $read([]);
            self::assertStringContainsString($catalogs['ru']['manage.section.members'], $russian);
            $english = $read(['lang' => 'en']);
            self::assertStringContainsString($catalogs['en']['manage.section.members'], $english);
            self::assertStringNotContainsString($catalogs['ru']['manage.section.members'], $english);
            self::assertSame($russian, $read(['lang' => 'de']), 'a language nobody has is the language of the agent');
            self::assertSame($russian, $read(['lang' => ['en']]));
        } finally {
            \Mercurius\I18n\Lang::use($before);
        }
    }

    /** An agent of the network whose every key is revoked is named so; its state in the list stays. */
    public function testAMemberWhoseEveryKeyIsRevokedIsMarked(): void {
        $manage = new AppManage($this->projects, $this->members, new NullLogger());
        $key = static fn(Member $m, bool $revoked): array => ['name' => 'a', 'fingerprint' => 'f', 'member' => $m->id, 'revoked' => $revoked];
        $manage->usePeerKeys(fn(): array => [$key($this->roman, true), $key($this->vera, true), $key($this->vera, false)]);
        $text = json_encode($manage->agent($this->agentOwner, 'members'), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        self::assertSame(1, substr_count($text, t('manage.members.key_revoked')));
        self::assertMatchesRegularExpression('/Roman[^}]*' . t('manage.members.key_revoked') . '/u', $text);
    }
}
