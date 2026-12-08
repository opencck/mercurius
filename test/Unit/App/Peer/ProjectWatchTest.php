<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer;

use Amp\Http\Client\HttpClient;
use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Tool\Guard\AddressGuard;
use OpenCCK\App\Agent\Tool\Projects\ProjectEditTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\Web\BrowserTool;
use OpenCCK\App\Agent\Tool\Web\HttpRequestTool;
use OpenCCK\App\Peer\A2aServer;
use Mercurius\Peer\AgentIdentity;
use OpenCCK\App\Peer\ProjectWatch;
use OpenCCK\App\Peer\ProjectEvents;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\RunStatus;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Domain\Project\ProjectLevel;
use OpenCCK\Infrastructure\Browser\BrowserClient;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\FakeHttpClient;
use OpenCCK\Test\Support\InMemoryPeerRepository;
use OpenCCK\Test\Support\InMemoryProjectLinkRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use OpenCCK\Test\Support\InMemorySecretRepository;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

/**
 * A project as a channel for agents and as the place of shared things: an agent sees its projects, listens to one,
 * works in one; what the owner gave to the project — a browser login, a secret — serves those who work there, and
 * what is done with it is confirmed by the one it belongs to.
 *
 * spec: brief/network.md#проект-как-канал-для-агентов
 * spec: brief/participants.md#ресурсы-проекта
 */
final class ProjectWatchTest extends AsyncTestCase {
    private AgentStack $stack;
    private InMemoryProjectRepository $projects;
    private InMemoryProjectLinkRepository $links;
    private ProjectWatch $messengers;
    private Member $agentOwner;
    private Member $agent;
    private Member $other;
    private Project $project;
    /** @var list<array{int, string, array<string, mixed>}> */
    private array $pushed = [];

    protected function setUp(): void {
        parent::setUp();
        $this->stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('Готово.')]));
        $this->agentOwner = $this->stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->agent = $this->stack->members->createAgent('helper', Role::user());
        $this->other = $this->stack->members->createAgent('visitor', Role::user());
        $this->projects = new InMemoryProjectRepository();
        $this->links = new InMemoryProjectLinkRepository();
        $this->messengers = new ProjectWatch($this->projects, $this->links);
        $this->project = $this->projects->create('Job Hunt', 'работа');
        $this->projects->share($this->project->id, $this->agent->id, 'full', null);
    }

    private function server(): A2aServer {
        $server = new A2aServer(
            new InMemoryPeerRepository(),
            $this->stack->members,
            $this->stack->loop,
            $this->stack->runs,
            $this->stack->transcript,
            $this->stack->conversations,
            $this->stack->policies,
            'test/model',
            'https://self.example',
            'Self',
            'test',
            new NullLogger(),
            AgentIdentity::generate(),
            'entrance-token-entrance-token',
        );
        $server->useProjects($this->messengers);
        return $server;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function call(A2aServer $server, Member $agent, string $method, array $params = []): array {
        [, $answer] = $server->handle($agent, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
        return $answer;
    }

    /**
     * The list of projects an answer carries.
     *
     * @param array<string, mixed> $params
     * @return list<array{id: int, name: string, access: string, subscribed: bool, working: bool}>|null null — the call was refused
     */
    private function listed(A2aServer $server, Member $agent, string $method, array $params = []): ?array {
        $answer = $this->call($server, $agent, $method, $params);
        if (isset($answer['error'])) {
            return null;
        }
        self::assertIsArray($answer['result'] ?? null);
        /** @var array{projects: list<array{id: int, name: string, access: string, subscribed: bool, working: bool}>} $result */
        $result = $answer['result'];
        return $result['projects'];
    }

    /**
     * @param array<array-key, mixed> $answer
     * @return array{code: mixed, message: string}
     */
    private static function errorOf(array $answer): array {
        $error = $answer['error'] ?? null;
        self::assertIsArray($error);
        /** @var mixed $message */
        $message = $error['message'] ?? null;
        /** @var mixed $code */
        $code = $error['code'] ?? null;
        return ['code' => $code, 'message' => is_string($message) ? $message : ''];
    }

    /** spec: brief/network.md#сообщения-агента-в-места — ListPlaces answers with the places of the agent */
    public function testListPlacesAnswersWithThePlacesOfTheAgent(): void {
        $server = $this->server();
        self::assertSame(A2aServer::ERR_METHOD_NOT_FOUND, self::errorOf($this->call($server, $this->agent, 'ListPlaces'))['code'], 'no places without AgentPlaces');
        $this->projects->activate('telegram', '-100600', $this->project->id, '3');
        $server->useAgentPlaces(new \OpenCCK\App\Peer\PeerPlaceAccesses(new \OpenCCK\Test\Support\InMemoryPlaceStreamRepository(), $this->projects, $this->messengers, static fn(string $messenger): bool => $messenger === 'telegram'));

        self::assertSame(['places' => [['place' => '-100600/3', 'title' => 'Job Hunt', 'channel' => 'telegram', 'project' => $this->project->id, 'via' => 'project', 'write' => true, 'ask' => true], \OpenCCK\App\Peer\PeerPlaceAccess::privateOf($this->agent->id)->toArray()]], $this->call($server, $this->agent, 'ListPlaces')['result'] ?? null);
        self::assertSame(['places' => [\OpenCCK\App\Peer\PeerPlaceAccess::privateOf($this->other->id)->toArray()]], $this->call($server, $this->other, 'ListPlaces')['result'] ?? null, 'only its own private conversation');
    }

    /** spec: brief/network.md#сообщения-агента-в-места — PostMessage posts into a place or says why not */
    public function testPostMessageAnswersOrRefuses(): void {
        $server = $this->server();
        self::assertSame(A2aServer::ERR_METHOD_NOT_FOUND, self::errorOf($this->call($server, $this->agent, 'PostMessage'))['code'], 'no posting without AgentPosts');
        $this->projects->activate('telegram', '-100600', $this->project->id, '3');
        $places = new \OpenCCK\App\Peer\PeerPlaceAccesses(new \OpenCCK\Test\Support\InMemoryPlaceStreamRepository(), $this->projects, $this->messengers, static fn(string $messenger): bool => $messenger === 'telegram');
        $events = new ProjectEvents($this->stack->runs, $this->stack->conversations, $this->stack->transcript, $this->projects, $this->stack->members, static fn(): bool => true);
        $server->useAgentPosts(new \OpenCCK\App\Peer\PeerPosts($places, new \OpenCCK\Test\Support\InMemoryPeerPostRepository(), $this->stack->messenger, $events, static function (): void {}, new NullLogger()));

        self::assertSame(['posted' => ['-100600/3']], $this->call($server, $this->agent, 'PostMessage', ['place' => '-100600/3', 'text' => 'Готово', 'messageId' => 'm1'])['result'] ?? null);
        self::assertSame(1, count($this->stack->messenger->texts('send')));
        $refused = $this->call($server, $this->other, 'PostMessage', ['place' => '-100600/3', 'text' => 'Готово', 'messageId' => 'm1']);
        self::assertSame(A2aServer::ERR_INVALID_PARAMS, self::errorOf($refused)['code']);
        self::assertStringContainsString('ListPlaces', self::errorOf($refused)['message']);
    }

    /** spec: brief/network.md#сообщения-агента-в-места — AskMessage answers with a task; a loop is refused before sending */
    public function testAskMessageAnswersWithATaskAndRefusesALoop(): void {
        $server = $this->server();
        $this->projects->activate('telegram', '-100600', $this->project->id, '3');
        $places = new \OpenCCK\App\Peer\PeerPlaceAccesses(new \OpenCCK\Test\Support\InMemoryPlaceStreamRepository(), $this->projects, $this->messengers, static fn(string $messenger): bool => $messenger === 'telegram');
        $events = new ProjectEvents($this->stack->runs, $this->stack->conversations, $this->stack->transcript, $this->projects, $this->stack->members, static fn(): bool => true);
        $posts = new \OpenCCK\App\Peer\PeerPosts($places, new \OpenCCK\Test\Support\InMemoryPeerPostRepository(), $this->stack->messenger, $events, static function (): void {}, new NullLogger());
        $submitted = 0;
        $posts->useAsks(new InMemoryPeerRepository(), $this->stack->runs, $this->stack->transcript, $this->stack->conversations, static function () use (&$submitted): void {
            $submitted++;
        }, $server->notifyTask(...));
        $server->useAgentPosts($posts);

        $loop = $this->call($server, $this->agent, 'AskMessage', ['place' => '-100600/3', 'text' => 'Кто тут?', 'messageId' => 'q1', 'metadata' => ['mercurius' => ['path' => [$server->chainName()]]]]);
        self::assertSame(A2aServer::ERR_INVALID_PARAMS, self::errorOf($loop)['code']);
        self::assertSame([[], 0], [$this->stack->messenger->log, $submitted], 'nothing is sent for a question that came around');

        /** @var array{result?: array{task?: array{status?: array{state?: string}}}} $asked */
        $asked = $this->call($server, $this->agent, 'AskMessage', ['place' => '-100600/3', 'text' => 'Кто тут?', 'messageId' => 'q2']);
        self::assertSame('TASK_STATE_WORKING', $asked['result']['task']['status']['state'] ?? null);
        self::assertSame(1, $submitted);
    }

    public function testAnAgentListsItsProjectsSubscribesAndLeaves(): void {
        $server = $this->server();

        self::assertSame([['id' => $this->project->id, 'name' => 'Job Hunt', 'access' => ProjectLevel::Full->label(), 'subscribed' => false, 'working' => false]], $this->listed($server, $this->agent, 'ListProjects'));
        self::assertSame([], $this->listed($server, $this->other, 'ListProjects'), 'a project is seen by those who work with it');

        $subscribed = $this->listed($server, $this->agent, 'SubscribeProject', ['project' => 'Job Hunt']) ?? [];
        self::assertSame([true, false], [$subscribed[0]['subscribed'] ?? null, $subscribed[0]['working'] ?? null], 'listening is not working in the project');

        $working = $this->listed($server, $this->agent, 'SubscribeProject', ['project' => $this->project->id, 'work' => true]) ?? [];
        self::assertTrue($working[0]['working'] ?? false);
        self::assertSame($this->project->id, $this->messengers->working($this->agent)?->id);

        self::assertNull($this->listed($server, $this->other, 'SubscribeProject', ['project' => 'Job Hunt']), 'not their project');
        self::assertFalse($this->links->subscribed($this->project->id, $this->other->id));

        $left = $this->listed($server, $this->agent, 'UnsubscribeProject', ['project' => 'Job Hunt']) ?? [];
        self::assertSame([false, false], [$left[0]['subscribed'] ?? null, $left[0]['working'] ?? null]);
        self::assertNull($this->messengers->working($this->agent));
    }

    public function testATaskOfAnAgentRunsInItsWorkingProject(): void {
        $server = $this->server();
        $send = fn(string $id, array $metadata = []): array => $this->call($server, $this->agent, 'SendMessage', ['message' => ['messageId' => $id, 'contextId' => 'ctx-' . $id, 'parts' => [['kind' => 'text', 'text' => 'Проверь hh']]] + ($metadata === [] ? [] : ['metadata' => $metadata])]);

        $send('m1');
        self::assertNull($this->projects->active('a2a', 'a2a-' . $this->agent->id . '-ctx-m1'), 'no working project: the task is in no project');

        $this->messengers->enter($this->agent, $this->project);
        self::assertTrue($this->links->subscribed($this->project->id, $this->agent->id), 'entering is also listening');
        $send('m2');
        self::assertSame($this->project->id, $this->projects->active('a2a', 'a2a-' . $this->agent->id . '-ctx-m2')?->id);

        // a task may name its project itself; a project of someone else is refused
        $this->messengers->leave($this->agent);
        $send('m3', ['project' => 'Job Hunt']);
        self::assertSame($this->project->id, $this->projects->active('a2a', 'a2a-' . $this->agent->id . '-ctx-m3')?->id);
        $foreign = $this->projects->create('Чужой', 'не его');
        $refused = $send('m4', ['project' => (string) $foreign->id]);
        self::assertStringContainsString('reject', strtolower(json_encode($refused, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
        self::assertNull($this->projects->active('a2a', 'a2a-' . $this->agent->id . '-ctx-m4'));

        // access taken back: the agent is out of the project
        $this->messengers->enter($this->agent, $this->project);
        $this->projects->unshare($this->project->id, $this->agent->id);
        self::assertNull($this->messengers->working($this->agent));
        \Amp\delay(0.02);
    }

    public function testATaskOfAnAgentInAProjectRunsWithTheRightsOfTheProject(): void {
        // spec: brief/participants.md#права-проекта — a member works with the project's rights, an agent's task as a
        // person's message in the project's chat; outside the project the agent has its own
        $this->stack->registry->register(new \OpenCCK\Test\Support\FakeTool('http_request'));
        $this->stack->registry->register(new \OpenCCK\Test\Support\FakeTool('read_file'));
        $this->stack->policies->update($this->agent, ['tools' => []]);
        $this->projects->share($this->project->id, $this->agent->id, 'write', null);
        $rights = new \OpenCCK\App\Service\ProjectPolicies(
            new \OpenCCK\Test\Support\InMemoryProjectPolicyRepository(),
            $this->projects,
            $this->stack->members,
            $this->stack->policies,
            static fn(\OpenCCK\Domain\Agent\MemberPolicy $p): array => array_values(array_filter(['http_request', 'read_file'], $p->allowsTool(...))),
            new NullLogger(),
        );
        $server = $this->server();
        $server->useProjectPolicies($rights, $this->projects);
        $llm = $this->stack->llm;
        $send = fn(string $id, array $metadata = []): array => $this->call($server, $this->agent, 'SendMessage', ['message' => ['messageId' => $id, 'contextId' => 'ctx-' . $id, 'parts' => [['kind' => 'text', 'text' => 'Запрос']]] + ($metadata === [] ? [] : ['metadata' => $metadata])]);
        $tools = static fn(int $i): array => array_map(static fn($d): string => $d->name, $llm->requests[$i]->tools ?? []);

        $send('r1', ['project' => 'Job Hunt']);
        \Amp\delay(0.05);
        self::assertContains('http_request', $tools(0), 'in the project: the project\'s rights');

        $rights->revoke($this->project, 'http_request');
        $send('r2', ['project' => 'Job Hunt']);
        \Amp\delay(0.05);
        self::assertNotContains('http_request', $tools(1), 'taken from the project: gone for its member too');
        self::assertContains('read_file', $tools(1));

        $send('r3');
        \Amp\delay(0.05);
        self::assertNotContains('read_file', $tools(2), 'outside the project: the agent\'s own rights');
    }

    public function testCancellingATaskStopsItsRunThatWaitsForTheAgentOwner(): void {
        // spec: brief/network.md#вызов-и-раздача-соседям — a canceled task does not go on: its run waiting for a card is
        // stopped, so a press on the card later does not wake it to ask again
        $server = $this->server();
        $sent = $this->call($server, $this->agent, 'SendMessage', ['message' => ['messageId' => 'c1', 'contextId' => 'ctx-c1', 'parts' => [['kind' => 'text', 'text' => 'Долго']]]]);
        $result = $sent['result'] ?? null;
        self::assertIsArray($result);
        /** @var array{id?: string, task?: array{id?: string}} $result */
        $taskId = $result['id'] ?? ($result['task']['id'] ?? '');
        $runs = array_filter($this->stack->runs->runs, fn(\OpenCCK\Domain\Agent\Run $r): bool => $r->memberId === $this->agent->id);
        $run = end($runs);
        self::assertInstanceOf(\OpenCCK\Domain\Agent\Run::class, $run);
        $this->stack->runs->setStatus($run->id, RunStatus::WaitingApproval);

        $canceled = $this->call($server, $this->agent, 'CancelTask', ['id' => $taskId]);

        self::assertArrayNotHasKey('error', $canceled);
        self::assertSame(RunStatus::Stopped, $this->stack->runs->find($run->id)?->status);
        \Amp\delay(0.02);
    }

    public function testAnAgentEntersAProjectFromItsOwnTask(): void {
        $edit = new ProjectEditTool($this->projects, $this->stack->conversations, members: $this->stack->members);
        $edit->useProjectWatch($this->messengers);
        $conversation = $this->stack->conversations->openConversation($this->agent->id, 'a2a', 'a2a-' . $this->agent->id . '-ctx-1');
        $context = new ToolContext(1, $conversation, $this->agent, new NullCancellation());

        $entered = $edit->execute(['action' => 'activate', 'project' => 'Job Hunt'], $context);
        self::assertFalse($entered->isError, $entered->content);
        self::assertSame($this->project->id, $this->messengers->working($this->agent)?->id, 'the next tasks of the agent run in the project too');

        self::assertFalse($edit->execute(['action' => 'deactivate'], $context)->isError);
        self::assertNull($this->messengers->working($this->agent));
    }

    /** @return list<int> the agents an event was sent to */
    private function told(): array {
        return array_map(static fn(array $event): int => $event[0], $this->pushed);
    }

    public function testWhatIsSaidInAProjectReachesTheAgentsThatSubscribed(): void {
        $this->projects->activate('telegram', '-100500', $this->project->id, '4');
        $events = new ProjectEvents(
            $this->stack->runs,
            $this->stack->conversations,
            $this->stack->transcript,
            $this->projects,
            $this->stack->members,
            function (int $memberId, string $method, array $params): bool {
                /** @var array<string, mixed> $params */
                $this->pushed[] = [$memberId, $method, $params];
                return true;
            },
            new NullLogger(),
            $this->messengers->subscribed(...),
        );
        $say = function () use ($events): void {
            $conversation = $this->stack->conversations->openConversation($this->agentOwner->id, 'telegram', '-100500', '4');
            $run = $this->stack->runs->start($conversation, $this->agentOwner->id, 'test/model', new RunLimits(30, 100_000, 900, 120)) ?? self::fail('no run');
            $this->stack->transcript->appendUser($conversation, $run->id, 'Что с откликами?');
            $this->stack->transcript->appendAssistant($conversation, $run->id, 'Отправлено три.', []);
            $this->stack->runs->setStatus($run->id, RunStatus::Done);
            $events->finished($run->id);
        };

        $say();
        self::assertSame([], $this->told(), 'a member that did not subscribe hears nothing');

        $this->messengers->subscribe($this->agent, $this->project);
        $say();
        self::assertSame([$this->agent->id], $this->told());
    }

    public function testASecretOfAProjectServesItsSiteAndIsConfirmedByItsAuthor(): void {
        // spec: brief/participants.md#секреты-проекта
        $vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $vault->putProject($this->project->id, 'hh-token', 'hh.ru', 'hh-secret-value-123', $this->agentOwner);

        self::assertSame($this->agentOwner->id, $vault->sharedWith('hh-token', $this->project->id, 'api.hh.ru'));
        self::assertNull($vault->sharedWith('hh-token', $this->project->id, 'evil.example'), 'a secret of a project never leaves for another site');
        self::assertNull($vault->sharedWith('hh-token', $this->project->id, 'nothh.ru'));
        self::assertNull($vault->sharedWith('hh-token', $this->project->id + 1, 'hh.ru'));
        self::assertNull($vault->reveal('hh-token', $this->agent), 'the agent still cannot read it as its own');

        $http = new FakeHttpClient(['https://api.hh.ru/me' => [200, ['content-type' => 'application/json'], '{"ok":true}']]);
        $inProject = true;
        $tool = new HttpRequestTool(
            $http,
            new AddressGuard(static fn(string $host): array => ['93.184.216.34']),
            $vault,
            projectOf: function (int $conversationId, Member $sender) use (&$inProject): ?int {
                /** @var bool $inProject */
                return $inProject && $sender->id === $this->agent->id ? $this->project->id : null;
            },
            members: $this->stack->members,
        );
        $prepared = $tool->prepareIn(['url' => 'https://api.hh.ru/me', 'secret' => 'hh-token', 'secret_owner' => 999], $this->agent, 1, new NullCancellation());
        self::assertSame($this->agentOwner->id, $prepared['secret_owner'] ?? null, 'what a model wrote there is replaced');
        self::assertSame($this->agentOwner->id, $tool->decider($prepared)?->id, 'the one who stored the secret confirms the request');
        self::assertSame(DangerClass::Irreversible, $tool->danger($prepared));

        $elsewhere = $tool->prepareIn(['url' => 'https://evil.example/', 'secret' => 'hh-token'], $this->agent, 1, new NullCancellation());
        self::assertArrayNotHasKey('secret_owner', $elsewhere);
        self::assertTrue($tool->execute($elsewhere, new ToolContext(1, 1, $this->agent, new NullCancellation()))->isError);

        $result = $tool->execute($prepared, new ToolContext(1, 1, $this->agent, new NullCancellation()));
        self::assertFalse($result->isError, $result->content);
        self::assertSame('Bearer hh-secret-value-123', $http->headers[0]['authorization'] ?? null);
        self::assertStringNotContainsString('hh-secret-value-123', $result->content);

        // out of the project: the mark on the call no longer opens the secret
        $inProject = false;
        self::assertTrue($tool->execute($prepared, new ToolContext(1, 1, $this->agent, new NullCancellation()))->isError);

        $inProject = true;
        self::assertTrue($vault->removeProject('hh-token', $this->project->id));
        self::assertTrue($tool->execute($prepared, new ToolContext(1, 1, $this->agent, new NullCancellation()))->isError);
    }

    public function testWithSecretsOfTheSameNameTheRequestGoesWithTheProjectsOne(): void {
        // spec: brief/participants.md#секреты-проекта
        $vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $vault->put('hh-token', 'token', 'personal-value-111', $this->agent);
        $vault->putProject($this->project->id, 'hh-token', 'hh.ru', 'project-value-222', $this->agentOwner);
        $http = new FakeHttpClient(['https://api.hh.ru/me' => [200, ['content-type' => 'application/json'], '{"ok":true}']]);
        $tool = new HttpRequestTool(
            $http,
            new AddressGuard(static fn(string $host): array => ['93.184.216.34']),
            $vault,
            projectOf: fn(int $conversationId, Member $sender): int => $this->project->id,
            members: $this->stack->members,
        );

        $prepared = $tool->prepareIn(['url' => 'https://api.hh.ru/me', 'secret' => 'hh-token'], $this->agent, 1, new NullCancellation());
        $result = $tool->execute($prepared, new ToolContext(1, 1, $this->agent, new NullCancellation()));

        self::assertFalse($result->isError, $result->content);
        self::assertSame('Bearer project-value-222', $http->headers[0]['authorization'] ?? null, 'the project\'s secret wins over the personal one');
        self::assertSame('personal-value-111', $vault->reveal('hh-token', $this->agent), 'the personal secret stays as it was');
    }

    public function testAClickUnderSomeoneElsesLoginIsTheirsToAllow(): void {
        $tool = new BrowserTool(
            new BrowserClient(new HttpClient(new FakeHttpClient([]), []), 'http://browser:3000', 'token-token-token'),
            new FakeMessenger(),
            '42',
            projectOf: fn(int $conversationId): ?int => $conversationId === 7 ? $this->project->id : null,
            holderOf: fn(int $projectId, Member $sender): int => $this->agentOwner->id,
            members: $this->stack->members,
        );

        $own = $tool->prepareIn(['action' => 'click', 'ref' => 3, 'holder' => 999], $this->agentOwner, 7, new NullCancellation());
        self::assertArrayNotHasKey('holder', $own);
        self::assertSame(DangerClass::Write, $tool->danger($own), 'in their own profile the installation\'s rule stands');
        self::assertNull($tool->decider($own));

        $foreign = $tool->prepareIn(['action' => 'click', 'ref' => 3], $this->agent, 7, new NullCancellation());
        self::assertSame($this->agentOwner->id, $foreign['holder'] ?? null);
        self::assertSame(DangerClass::Irreversible, $tool->danger($foreign));
        self::assertSame($this->agentOwner->id, $tool->decider($foreign)?->id);
        self::assertSame(DangerClass::Irreversible, $tool->danger(['action' => 'type', 'ref' => 1, 'text' => 'x', 'submit' => true] + $foreign));
        self::assertSame(DangerClass::Read, $tool->danger(['action' => 'read'] + $foreign), 'reading the project\'s pages needs no card');

        self::assertArrayNotHasKey('holder', $tool->prepareIn(['action' => 'click', 'ref' => 3], $this->agent, 8, new NullCancellation()), 'outside the project the profile is the agent\'s own');
    }
}
