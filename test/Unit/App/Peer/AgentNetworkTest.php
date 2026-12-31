<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer;

use Amp\Http\Client\HttpClient;
use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Tool\Agents\PeerDelegateTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use Mercurius\Peer\A2aClient;
use OpenCCK\App\Peer\A2aServer;
use Mercurius\Peer\AgentIdentity;
use OpenCCK\App\Peer\PeerNetwork;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Peer\A2aTask;
use OpenCCK\Test\Support\A2aWire;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryPeerRepository;
use OpenCCK\Test\Support\InMemorySecretRepository;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

use function Amp\delay;
use function Mercurius\I18n\t;

/**
 * Two agents in one process: the leader's HTTP goes straight into the follower's server, signed both ways.
 */
final class AgentNetworkTest extends AsyncTestCase {
    private const FOLLOWER = 'https://follower.example';
    private const LEADER = 'https://leader.example';
    private const ENTRANCE = 'entrance-token-of-the-follower';

    private AgentStack $follower;
    private InMemoryPeerRepository $followerPeers;
    private A2aServer $server;
    private AgentIdentity $leaderKey;
    private AgentIdentity $followerKey;

    private function follower(ScriptedLlm $llm): void {
        $this->leaderKey = AgentIdentity::generate();
        $this->followerKey = AgentIdentity::generate();
        $this->follower = new AgentStack($llm);
        $this->follower->members->ensureAgentOwner('telegram', '42', 'Owner of follower');
        $this->followerPeers = new InMemoryPeerRepository();
        $this->server = new A2aServer(
            $this->followerPeers,
            $this->follower->members,
            $this->follower->loop,
            $this->follower->runs,
            $this->follower->transcript,
            $this->follower->conversations,
            $this->follower->policies,
            'test/model',
            self::FOLLOWER,
            'Follower',
            'test',
            new NullLogger(),
            $this->followerKey,
            self::ENTRANCE,
            files: new \OpenCCK\App\Peer\A2aFiles(new \OpenCCK\Test\Support\InMemoryA2aFileRepository()),
        );
        $this->follower->scheduler->useChatlessRuns($this->server);
        $network = $this->network($this->followerPeers, $this->follower, $this->followerKey, self::FOLLOWER, null);
        // spec: brief/members.md#свои-роли — an agent never holds a role with the permission owner
        try {
            $network->allow('chief', $this->leaderKey->fingerprint(), Role::admin());
            self::fail('an agent became an owner');
        } catch (\DomainException) {
        }
        self::assertStringContainsString('может подключаться', $network->allow('leader', $this->leaderKey->fingerprint(), Role::user()));
    }

    private function network(InMemoryPeerRepository $peers, AgentStack $stack, AgentIdentity $key, string $self, ?Member $agentOwner, ?Vault $vault = null): PeerNetwork {
        return new PeerNetwork(
            $peers,
            $stack->members,
            $vault ?? new Vault(new InMemorySecretRepository(), random_bytes(32)),
            new A2aClient(new HttpClient(new A2aWire($this->server), []), $key),
            $stack->conversations,
            $stack->transcript,
            $stack->messenger,
            $self,
            new NullLogger(),
            $key,
            static fn(): ?Member => $agentOwner,
        );
    }

    /**
     * A signed request as the leader sends it.
     *
     * @param array<string, mixed> $call
     * @return array{Member|null, int, string}
     */
    private function authenticate(array $call, ?AgentIdentity $key = null, string $token = self::ENTRANCE, ?string $nonce = null, ?int $at = null, string $audience = self::FOLLOWER): array {
        $key ??= $this->leaderKey;
        $body = json_encode($call, JSON_THROW_ON_ERROR);
        $timestamp = (string) ($at ?? time());
        $nonce ??= bin2hex(random_bytes(16));
        return $this->server->authenticate([
            'authorization' => 'Bearer ' . $token,
            'x-a2a-key' => base64_encode($key->publicKey),
            'x-a2a-timestamp' => $timestamp,
            'x-a2a-nonce' => $nonce,
            'x-a2a-signature' => $key->sign(AgentIdentity::requestData('POST', '/a2a', $timestamp, $nonce, $body, $audience)),
        ], 'POST', '/a2a', $body);
    }

    private function leaderAgent(): Member {
        [$agent] = $this->authenticate(['jsonrpc' => '2.0', 'id' => 0, 'method' => 'GetTask', 'params' => []]);
        self::assertNotNull($agent);
        return $agent;
    }

    /**
     * @param array<string, mixed> $chain
     * @return array<string, mixed>
     */
    private function send(string $messageId, string $text, array $chain = [], ?string $contextId = null): array {
        $message = ['messageId' => $messageId, 'parts' => [['text' => $text]]] + ($contextId === null ? [] : ['contextId' => $contextId]);
        [, $answer] = $this->server->handle($this->leaderAgent(), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'SendMessage', 'params' => ['message' => $message, 'metadata' => ['mercurius' => $chain]]]);
        return $answer;
    }

    /** A value deep in a JSON answer; null when the path is not there. */
    private static function dig(mixed $data, string|int ...$path): mixed {
        foreach ($path as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return null;
            }
            /** @var mixed $data */
            $data = $data[$key];
        }
        return $data;
    }

    private static function text(mixed $data, string|int ...$path): string {
        /** @var mixed $value */
        $value = self::dig($data, ...$path);
        return is_string($value) ? $value : '';
    }

    public function testAgentsAreKnownByTheirKeysAndOnlyWithTheEntranceToken(): void {
        $this->follower(new ScriptedLlm([]));
        $call = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'GetTask', 'params' => ['id' => 'x']];

        [$agent, $status] = $this->authenticate($call);
        self::assertSame(200, $status);
        self::assertSame([MemberType::Agent, 'leader'], [$agent?->type, $agent?->displayName]);

        self::assertSame(401, $this->authenticate($call, token: 'wrong')[1], 'the entrance needs the token from .env');
        [, $status, $why] = $this->authenticate($call, AgentIdentity::generate());
        self::assertSame(403, $status, 'a visitor key is not let in');
        self::assertStringContainsString('/peer pair', $why);
        self::assertSame(401, $this->authenticate($call, at: time() - A2aServer::CLOCK_SKEW - 5)[1], 'an old signature');
        $this->authenticate($call, nonce: 'nonce-used-once-000');
        self::assertSame(401, $this->authenticate($call, nonce: 'nonce-used-once-000')[1], 'a replay');

        $forged = $this->server->authenticate([
            'authorization' => 'Bearer ' . self::ENTRANCE,
            'x-a2a-key' => base64_encode($this->leaderKey->publicKey),
            'x-a2a-timestamp' => (string) time(),
            'x-a2a-nonce' => 'forged-signature-01',
            'x-a2a-signature' => AgentIdentity::generate()->sign('anything'),
        ], 'POST', '/a2a', '{}');
        self::assertSame(401, $forged[1], 'the leader key cannot be claimed without its private half');

        self::assertTrue($this->followerPeers->revokeKey('leader'));
        self::assertSame(403, $this->authenticate($call)[1], 'a revoked agent no longer connects');
    }

    public function testTheNumberOfATaskAPeerGivesIsANumberNotAPath(): void {
        // spec: brief/network.md#подпись-адреса-доказательство-ключа-и-маскирование — files of an answer stay in the inbox of their task
        self::assertSame('task-8cb1b5099f171751', A2aClient::taskId(['id' => 'task-8cb1b5099f171751']));
        foreach (['../scripts', 'a/b', '..', '', str_repeat('x', 101), "a\nb"] as $id) {
            self::assertNull(A2aClient::taskId(['id' => $id]), $id);
        }
        self::assertNull(A2aClient::taskId(['id' => 42]));
        $out = new \OpenCCK\Domain\Peer\OutgoingA2aTask(7, 'peer', '../x', 1, 'telegram', '1', 't', A2aTask::WORKING, null);
        self::assertSame('inbox/peer-7', PeerNetwork::inboxOf($out), 'the path comes from our own number of the task');
    }

    public function testARequestSignedForAnotherInstanceIsRefused(): void {
        $this->follower(new ScriptedLlm([]));

        // spec: brief/network.md#подпись-адреса-доказательство-ключа-и-маскирование — a signed request names the instance it is for
        [$agent, $status] = $this->authenticate(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'GetTask', 'params' => []], audience: 'https://other.example');
        self::assertNull($agent);
        self::assertSame(401, $status);
        [$agent] = $this->authenticate(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'GetTask', 'params' => []], audience: self::FOLLOWER . '/');
        self::assertNotNull($agent, 'the same address in another spelling is the same instance');
    }

    public function testAPeerIsAddedOnlyWhenItsCardProvesTheKey(): void {
        $this->follower(new ScriptedLlm([]));
        $leader = new AgentStack(new ScriptedLlm([]));
        $agentOwner = $leader->members->ensureAgentOwner('telegram', '7', 'Owner of leader');
        $vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $vault->put('m-entrance', 'token', self::ENTRANCE, $agentOwner);
        // M answers at its own address with the card of the follower: the key of someone else, asked on M's behalf
        $server = $this->server;
        $relay = new class($server) implements \Amp\Http\Client\DelegateHttpClient {
            public function __construct(private readonly A2aServer $server) {}

            public function request(\Amp\Http\Client\Request $request, \Amp\Cancellation $cancellation): \Amp\Http\Client\Response {
                parse_str($request->getUri()->getQuery(), $query);
                $nonce = isset($query['nonce']) && is_string($query['nonce']) ? $query['nonce'] : null;
                return new \Amp\Http\Client\Response('1.1', 200, null, [], json_encode($this->server->card($nonce), JSON_THROW_ON_ERROR), $request);
            }
        };
        $network = new PeerNetwork(new InMemoryPeerRepository(), $leader->members, $vault, new A2aClient(new HttpClient($relay, []), $this->leaderKey), $leader->conversations, $leader->transcript, $leader->messenger, self::LEADER, new NullLogger(), $this->leaderKey, static fn(): Member => $agentOwner);

        try {
            $network->add($agentOwner, 'm', 'https://m.example', 'm-entrance');
            self::fail('a card with a key proven for another address was taken');
        } catch (\DomainException $e) {
            self::assertStringContainsString('ключ', $e->getMessage());
        }
    }

    public function testATaskOfAPeerRunsUnderItsOwnAgentAndAnswersWithoutSecrets(): void {
        $this->follower(new ScriptedLlm([ScriptedLlm::text('Готово. Ключ sk-or-v1-0123456789abcdef0123456789abcdef использовать нельзя.')]));

        $answer = $this->send('m1', 'Проверь, сколько будет 2+2');
        self::assertSame(A2aTask::WORKING, self::dig($answer, 'result', 'task', 'status', 'state'));
        $taskId = self::text($answer, 'result', 'task', 'id');
        delay(0.05);

        [, $got] = $this->server->handle($this->leaderAgent(), ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tasks/get', 'params' => ['id' => $taskId]]);
        self::assertSame(A2aTask::COMPLETED, self::dig($got, 'result', 'status', 'state'));
        $text = self::text($got, 'result', 'status', 'message', 'parts', 0, 'text');
        self::assertStringStartsWith('Готово.', $text);
        self::assertStringNotContainsString('0123456789abcdef', $text, 'the answer leaves without secrets');
        $prompt = array_slice($this->follower->llm->requests[0]->messages, -1)[0]->content ?? '';
        self::assertStringContainsString('Задача от агента «leader»', $prompt);
        self::assertSame([], $this->follower->llm->requests[0]->tools, 'an agent starts with no tools');

        self::assertSame($taskId, self::dig($this->send('m1', 'Проверь, сколько будет 2+2'), 'result', 'task', 'id'), 'the same messageId is the same task');
        self::assertCount(1, $this->follower->llm->requests);
    }

    /** spec: brief/network.md#как-устроен-вход-mcp — the end of a task reaches the sessions of /mcp of the key too */
    public function testTheEndOfATaskReachesTheSessionsOfMcpOfTheKey(): void {
        $this->follower(new ScriptedLlm([ScriptedLlm::text('Готово.')]));
        $listeners = new \OpenCCK\App\Peer\KeyListeners();
        $events = new \Mercurius\Peer\Mcp\EventBuffer();
        $listeners->listen($this->leaderKey->fingerprint(), $events);
        $this->server->useListeners($listeners);

        $taskId = self::text($this->send('m1', 'Проверь, сколько будет 2+2'), 'result', 'task', 'id');
        delay(0.05);

        $told = $events->after(0, 10)['events'];
        self::assertSame('TaskStatusUpdate', \OpenCCK\Test\Support\Json::at($told, 0, 'kind'));
        self::assertSame(['id' => $taskId, 'state' => A2aTask::COMPLETED], \OpenCCK\Test\Support\Json::at($told, 0, 'data'));
    }

    public function testLoopsDepthAndPingPongAreRefused(): void {
        $this->follower(new ScriptedLlm([]));

        $loop = $this->send('m1', 'x', ['depth' => 1, 'path' => [self::LEADER, self::FOLLOWER]]);
        self::assertSame(A2aTask::REJECTED, self::dig($loop, 'result', 'task', 'status', 'state'));
        self::assertStringContainsString('Цикл', self::text($loop, 'result', 'task', 'status', 'message', 'parts', 0, 'text'));

        $deep = $this->send('m2', 'x', ['depth' => A2aServer::MAX_DEPTH, 'path' => ['a', 'b', 'c']]);
        self::assertSame(A2aTask::REJECTED, self::dig($deep, 'result', 'task', 'status', 'state'));

        $leader = $this->leaderAgent();
        for ($i = 0; $i < A2aServer::MAX_TURNS; $i++) {
            $this->followerPeers->createTask('t' . $i, $leader->id, 'ctx-chat', 'old' . $i, A2aTask::COMPLETED);
        }
        self::assertStringContainsString('не больше 5', self::text($this->send('m3', 'x', [], 'ctx-chat'), 'result', 'task', 'status', 'message', 'parts', 0, 'text'));

        [, $unknown] = $this->server->handle($leader, ['jsonrpc' => '2.0', 'id' => 9, 'method' => 'tasks/resubscribe', 'params' => []]);
        self::assertSame(A2aServer::ERR_METHOD_NOT_FOUND, self::dig($unknown, 'error', 'code'));
        [, $bad] = $this->server->handle($leader, ['jsonrpc' => '2.0', 'id' => 9, 'method' => 'SendMessage', 'params' => ['message' => ['parts' => []]]]);
        self::assertSame(A2aServer::ERR_INVALID_PARAMS, self::dig($bad, 'error', 'code'));
    }

    public function testTheRateIsCappedPerAgent(): void {
        $this->follower(new ScriptedLlm([]));
        $leader = $this->leaderAgent();
        for ($i = 0; $i < A2aServer::RATE; $i++) {
            $this->server->handle($leader, ['jsonrpc' => '2.0', 'id' => $i, 'method' => 'GetTask', 'params' => ['id' => 'none']]);
        }
        [$status] = $this->server->handle($leader, ['jsonrpc' => '2.0', 'id' => 99, 'method' => 'GetTask', 'params' => ['id' => 'none']]);
        self::assertSame(429, $status);
    }

    public function testTheLeaderDelegatesChecksWhoAnsweredAndGetsTheAnswerAsData(): void {
        $this->follower(new ScriptedLlm([ScriptedLlm::text('Столица Франции — Париж.')]));
        $leader = new AgentStack(new ScriptedLlm([]));
        $agentOwner = $leader->members->ensureAgentOwner('telegram', '7', 'Owner of leader');
        $vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $vault->put('follower-entrance', 'token', self::ENTRANCE, $agentOwner);
        $leaderPeers = new InMemoryPeerRepository();
        $network = $this->network($leaderPeers, $leader, $this->leaderKey, self::LEADER, $agentOwner, $vault);
        $ended = [];
        $network->onFinished(static function (\OpenCCK\Domain\Peer\OutgoingA2aTask $out) use (&$ended): void {
            $ended[] = $out;
        });
        $tainted = [];
        $network->onAnswered(static function (int $conversationId, string $source) use (&$tainted): void {
            $tainted[] = [$conversationId, $source];
        });

        $added = $network->add($agentOwner, 'follower', self::FOLLOWER, 'follower-entrance');
        self::assertStringContainsString($this->followerKey->fingerprint(), $added, 'the owner sees the key to compare');
        self::assertStringContainsString('/peer pair <имя для меня> ' . $this->leaderKey->fingerprint(), $added);

        $leader->say('привет', '7');
        $conversation = $leader->conversations->openConversation($agentOwner->id, 'telegram', '7');
        $tool = new PeerDelegateTool($network, $leaderPeers, $leader->conversations);
        $result = $tool->execute(['peer' => 'follower', 'task' => 'Какая столица Франции?'], new ToolContext(1, $conversation, $agentOwner, new NullCancellation()));
        self::assertFalse($result->isError, $result->content);
        self::assertStringContainsString('Задача #1 отдана соседу «follower»', $result->content);

        delay(0.05);
        $network->poll();

        $sent = implode("\n", $leader->messenger->texts('send'));
        self::assertStringContainsString('📨 Агент «follower», задача #1', $sent);
        self::assertStringContainsString('Париж', $sent);
        self::assertSame(A2aTask::COMPLETED, $leaderPeers->outgoing[1]->state ?? null);
        self::assertCount(1, $ended, 'the server of the leader learns the task ended');
        // spec: brief/agent-loop.md#запуск-начатый-внешними-данными — the answer of a peer marks the next run of the conversation
        self::assertSame([[$conversation, 'agent:follower']], $tainted);
        self::assertSame(1, $ended[0]->leaderRun);
        $first = array_key_first($this->followerPeers->tasks);
        self::assertNotNull($first);
        self::assertSame([self::LEADER, self::FOLLOWER], $this->followerPeers->tasks[$first]->path, 'the chain carries both instances');

        // Someone else at the follower's address: answers signed by another key are refused.
        $leaderPeers->addPeer('follower', self::FOLLOWER, 'follower-entrance', AgentIdentity::generate()->publicKey, null);
        $impostor = $tool->execute(['peer' => 'follower', 'task' => 'ещё вопрос'], new ToolContext(1, $conversation, $agentOwner, new NullCancellation()));
        self::assertTrue($impostor->isError);
        self::assertStringContainsString('не ключом этого соседа', $impostor->content);
    }

    public function testATaskThatDelegatedFurtherWaitsForTheAnswerAndThenSumsUp(): void {
        $llm = new ScriptedLlm([ScriptedLlm::text('Спросил соседа C, жду ответа.'), ScriptedLlm::text('Итог: по данным C — Париж.')]);
        $llm->delay = 0.02;
        $this->follower($llm);
        $answer = $this->send('msg-chain', 'Какая столица Франции? Узнай у C.', [], 'ctx-chain');
        $taskId = self::text($answer, 'result', 'task', 'id');
        $task = $this->followerPeers->task($taskId);
        self::assertNotNull($task);
        self::assertNotNull($task->runId);
        // The run gives a task to C while it works: the task of the leader waits for C.
        $chat = 'a2a-' . $task->memberId . '-ctx-chain';
        $out = $this->followerPeers->addOutgoing('c', 'remote-1', $task->memberId, A2aServer::MESSENGER, $chat, 'столица Франции', A2aTask::WORKING, $task->runId);
        delay(0.1);
        self::assertSame(A2aTask::WORKING, $this->followerPeers->task($taskId)?->state, 'the run ended, but C has not answered yet');

        // C answers: the reply is in the conversation, a new run sums up and the leader's task is completed with it.
        $this->followerPeers->finishOutgoing($out->id, A2aTask::COMPLETED, 'Париж');
        $conversation = $this->follower->conversations->openConversation($task->memberId, A2aServer::MESSENGER, $chat);
        $this->follower->transcript->appendUser($conversation, null, 'Итог задачи #1 соседу «c»: Париж');
        $this->server->chainAnswered($this->followerPeers->outgoing[$out->id]);
        delay(0.1);
        $done = $this->followerPeers->tasks[$taskId] ?? self::fail('the task is gone');
        self::assertSame(A2aTask::COMPLETED, $done->state);
        self::assertSame('Итог: по данным C — Париж.', $done->result);
        $last = end($llm->requests);
        self::assertNotFalse($last);
        self::assertStringContainsString('Париж', json_encode($last->messages, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'the summing run sees the answer of C');

        // An answer of C for a task that already ended changes nothing.
        $this->server->chainAnswered($this->followerPeers->outgoing[$out->id]);
        delay(0.05);
        self::assertSame('Итог: по данным C — Париж.', $this->followerPeers->task($taskId)?->result);
    }

    public function testATaskOfATaskCarriesEachInstanceOnceInItsPath(): void {
        $this->follower(new ScriptedLlm([ScriptedLlm::text('ок')]));
        $leader = new AgentStack(new ScriptedLlm([]));
        $agentOwner = $leader->members->ensureAgentOwner('telegram', '7', 'Owner of leader');
        $vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $vault->put('follower-entrance', 'token', self::ENTRANCE, $agentOwner);
        $network = $this->network(new InMemoryPeerRepository(), $leader, $this->leaderKey, self::LEADER, $agentOwner, $vault);
        $network->add($agentOwner, 'follower', self::FOLLOWER, 'follower-entrance');

        // the run is a task that came from someone else: its stored path already ends with this instance
        $network->delegate($agentOwner, 'follower', 'Сделай', A2aServer::MESSENGER, 'a2a-1-ctx', 1, ['https://first.example', self::LEADER]);

        $first = array_key_first($this->followerPeers->tasks);
        self::assertNotNull($first);
        self::assertSame(['https://first.example', self::LEADER, self::FOLLOWER], $this->followerPeers->tasks[$first]->path);
        self::assertSame(2, $this->followerPeers->tasks[$first]->depth);
    }

    /** spec: brief/channels.md#сводка-хода — a peer learns how much was done, in numbers alone */
    public function testTheAnswerTellsHowMuchWorkATaskTook(): void {
        $this->follower(new ScriptedLlm([
            ScriptedLlm::calls(new \Mercurius\Llm\ToolCall('c1', 'read_file', '{"q":"plans/hidden.md"}'), new \Mercurius\Llm\ToolCall('c2', 'http_request', '{}')),
            ScriptedLlm::text('Готово.'),
        ]));
        $this->follower->registry->register(new \OpenCCK\Test\Support\FakeTool('read_file', handler: static fn(): \OpenCCK\App\Agent\Tool\ToolResult => \OpenCCK\App\Agent\Tool\ToolResult::ok('ok', \OpenCCK\App\Agent\Step\StepDetail::files('member:1', \OpenCCK\App\Agent\Step\FileChange::of('plans/hidden.md', 'a', 'b')))));
        $this->follower->registry->register(new \OpenCCK\Test\Support\FakeTool('http_request', handler: static fn(): \OpenCCK\App\Agent\Tool\ToolResult => \OpenCCK\App\Agent\Tool\ToolResult::error('no')));
        $this->follower->policies->update($this->leaderAgent(), ['tools' => ['read_file', 'http_request']]);
        // spec: brief/network.md#управление-по-a2a — the steps are kept for the peer to read them by the number of the run
        $kept = new \OpenCCK\Test\Support\InMemoryRunStepRepository();
        $this->server->useSteps(static fn(\OpenCCK\Domain\Agent\Run $run): \OpenCCK\App\Agent\RunObserver => new \OpenCCK\App\Agent\Delegation\SubagentObserver($kept, new \OpenCCK\App\Agent\Step\RunningSteps(), 'a2a:a2a-x', new NullLogger()));
        $sent = $this->send('m1', 'Сделай');
        delay(0.05);
        $id = self::text($sent, 'result', 'task', 'id') ?: self::text($sent, 'result', 'id');
        [, $got] = $this->server->handle($this->leaderAgent(), ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'GetTask', 'params' => ['id' => $id]]);
        self::assertSame(['c1', 'c2', 'report'], array_column($kept->ofRun(1), 'callId'));
        self::assertSame(['steps' => 2, 'failed' => 1, 'changed' => 1], self::dig($got, 'result', 'task', 'metadata', 'mercurius', 'work') ?? self::dig($got, 'result', 'metadata', 'mercurius', 'work'));
        $json = (string) json_encode($got);
        self::assertStringNotContainsString('hidden', $json);
        self::assertStringNotContainsString('read_file', $json);
    }

    public function testTheLeadersTraceShowsTheRemoteRunAndItsSpend(): void {
        $this->follower(new ScriptedLlm([ScriptedLlm::text('Готово.', 1200, 300)]));
        $leader = new AgentStack(new ScriptedLlm([]));
        $agentOwner = $leader->members->ensureAgentOwner('telegram', '7', 'Owner of leader');
        $vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $vault->put('follower-entrance', 'token', self::ENTRANCE, $agentOwner);
        $leaderPeers = new InMemoryPeerRepository();
        $network = $this->network($leaderPeers, $leader, $this->leaderKey, self::LEADER, $agentOwner, $vault);
        $network->add($agentOwner, 'follower', self::FOLLOWER, 'follower-entrance');
        $conversation = $leader->conversations->openConversation($agentOwner->id, 'telegram', '7');

        $result = (new PeerDelegateTool($network, $leaderPeers, $leader->conversations))->execute(['peer' => 'follower', 'task' => 'Сделай'], new ToolContext(41, $conversation, $agentOwner, new NullCancellation()));
        self::assertFalse($result->isError, $result->content);
        delay(0.05);
        $network->poll();

        $spent = $leaderPeers->outgoingOfRun(41);
        self::assertCount(1, $spent, 'the task is known by the leader\'s run');
        self::assertNotNull($spent[0]['run'], 'the number of the remote run came back');
        self::assertSame(1500, $spent[0]['tokens'], 'the follower\'s tokens');

        $trace = new \OpenCCK\Test\Support\InMemoryTraceRepository();
        $trace->spans[] = new \OpenCCK\Domain\Agent\TraceStep(41, null, \OpenCCK\Domain\Agent\TraceStep::RUN, 'agent', new \DateTimeImmutable(), 10, 'ok', costUsd: 0.01);
        $text = (string) (new \OpenCCK\App\Service\RunReports(new \OpenCCK\Test\Support\FakeRunReports(), $trace, $leaderPeers))->trace(41);
        self::assertStringContainsString('follower', $text);
        self::assertStringContainsString('#' . $spent[0]['run'], $text, 'the remote run number');
        self::assertStringContainsString('1500', $text);
    }

    /**
     * The follower lets the leader write and ask in a topic: the leader's tool lists it, posts there and asks there.
     *
     * @return array{\OpenCCK\App\Agent\Tool\Agents\PeerPlacesTool, ToolContext, PeerNetwork, InMemoryPeerRepository, \OpenCCK\App\Peer\PeerPosts}
     */
    private function placesAtTheFollower(): array {
        $streams = new \OpenCCK\Test\Support\InMemoryPlaceStreamRepository();
        $streams->grant($this->leaderAgent()->id, 'telegram', '-100500', '7', 'the topic', null);
        $projects = new \OpenCCK\Test\Support\InMemoryProjectRepository();
        $places = new \OpenCCK\App\Peer\PeerPlaceAccesses($streams, $projects, new \OpenCCK\App\Peer\ProjectWatch($projects, new \OpenCCK\Test\Support\InMemoryProjectLinkRepository()), static fn(string $messenger, string $chat): bool => $chat === '-100500');
        $events = new \OpenCCK\App\Peer\ProjectEvents($this->follower->runs, $this->follower->conversations, $this->follower->transcript, $projects, $this->follower->members, static fn(): bool => true);
        $posts = new \OpenCCK\App\Peer\PeerPosts($places, new \OpenCCK\Test\Support\InMemoryPeerPostRepository(), $this->follower->messenger, $events, static function (): void {}, new NullLogger());
        $scheduler = $this->follower->scheduler;
        $posts->useAsks($this->followerPeers, $this->follower->runs, $this->follower->transcript, $this->follower->conversations, static function (Member $sender, \Mercurius\Messenger\IncomingMessage $message, int $conversation, bool $silence, ?string $outside) use ($scheduler): void {
            $scheduler->submit($sender, $message, $conversation, $silence, $outside);
        }, $this->server->notifyTask(...));
        $this->server->useAgentPlaces($places);
        $this->server->useAgentPosts($posts);

        $leader = new AgentStack(new ScriptedLlm([]));
        $agentOwner = $leader->members->ensureAgentOwner('telegram', '7', 'Owner of leader');
        $vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $vault->put('follower-entrance', 'token', self::ENTRANCE, $agentOwner);
        $leaderPeers = new InMemoryPeerRepository();
        $network = $this->network($leaderPeers, $leader, $this->leaderKey, self::LEADER, $agentOwner, $vault);
        $network->add($agentOwner, 'follower', self::FOLLOWER, 'follower-entrance');
        $conversation = $leader->conversations->openConversation($agentOwner->id, 'telegram', '7');
        $tool = new \OpenCCK\App\Agent\Tool\Agents\PeerPlacesTool($network, $leader->conversations);
        return [$tool, new ToolContext(41, $conversation, $agentOwner, new NullCancellation()), $network, $leaderPeers, $posts];
    }

    /** spec: brief/network.md#сообщения-агента-в-места — the places of a peer, a message and a question there */
    public function testTheLeaderListsPostsAndAsksInAPlaceOfTheFollower(): void {
        $this->follower(new ScriptedLlm([ScriptedLlm::text('Всё идёт по плану.')]));
        [$tool, $context, $network, $leaderPeers, $posts] = $this->placesAtTheFollower();

        $listed = $tool->execute(['action' => 'places', 'peer' => 'follower'], $context);
        self::assertFalse($listed->isError, $listed->content);
        self::assertStringContainsString('-100500/7', $listed->content);

        $posted = $tool->execute(['action' => 'post', 'peer' => 'follower', 'place' => '-100500/7', 'text' => 'Сборка готова'], $context);
        self::assertFalse($posted->isError, $posted->content);
        self::assertSame([sprintf(t('peer.post.header'), 'leader') . 'Сборка готова'], $this->follower->messenger->texts('send'));

        $asked = $tool->execute(['action' => 'ask', 'peer' => 'follower', 'place' => '-100500/7', 'text' => 'Как дела?'], $context);
        self::assertFalse($asked->isError, $asked->content);
        delay(0.6);
        $run = $this->follower->runs->find(1);
        self::assertNotNull($run, 'the question started the agent of the place');
        // spec: brief/network.md#сообщения-агента-в-места — the run in the place goes on with the chain of the question:
        //      its own calls to peers cannot start a loop again from zero
        $parent = $this->network($this->followerPeers, $this->follower, $this->followerKey, self::FOLLOWER, null)->parentTask($run->id, 'telegram');
        self::assertNotNull($parent, 'a run that answers a question carries its chain');
        self::assertStringStartsWith('ask-', $parent->contextId);
        self::assertNotSame([], $parent->path);
        $posts->finished($run->id);
        $network->poll();

        $out = $leaderPeers->outgoingOfRun(41);
        self::assertCount(1, $out);
        self::assertSame(A2aTask::COMPLETED, $out[0]['state'], 'the answer came back to the leader');
        self::assertStringContainsString('Всё идёт по плану.', (string) json_encode($this->follower->messenger->log, JSON_UNESCAPED_UNICODE), 'the answer is said in the place');
    }

    /**
     * spec: brief/network.md#управление-по-a2a — one agent does at another what a member does in the app, with the rights
     *       it has there at the moment of the call
     */
    public function testTheLeaderActsAtTheFollowerWithItsRightsThere(): void {
        $this->follower(new ScriptedLlm([]));
        [, $context, $network] = $this->placesAtTheFollower();
        $calls = [];
        $this->server->useControl(new \OpenCCK\App\Peer\PeerControl(
            static function (Member $m, int $device, string $method, array $params) use (&$calls): mixed {
                $calls[] = [$m->displayName, $method, $params];
                return match ($method) {
                    'jobs.list' => ['items' => [['id' => 7, 'title' => 'Отчёт', 'last' => 'done']]],
                    'browser.shot' => ['jpeg' => base64_encode("JPG\0")],
                    'explorer.read' => ['path' => 'a.txt', 'url' => '/api/app/files/T1'],
                    default => ['ok' => true],
                };
            },
            new \OpenCCK\App\Api\CapabilityGroups(['browser' => static fn(): bool => false]),
            new NullLogger(),
        ));
        $sandbox = new \OpenCCK\Test\Support\FakeSandbox();
        $policy = new \OpenCCK\Domain\Agent\MemberPolicy(null, new \OpenCCK\Domain\Agent\RunLimits(30, 1000, 900, 120), new \OpenCCK\Domain\Agent\SandboxLimits(100, 10, 5, 1000, 1), true);
        $context = new ToolContext(41, $context->conversationId, $context->member, new NullCancellation(), $policy);
        $tool = new \OpenCCK\App\Agent\Tool\Agents\PeerControlTool($network, $sandbox);

        $about = $tool->execute(['peer' => 'follower', 'method' => 'about'], $context);
        self::assertStringContainsString('"jobs"', $about->content);
        self::assertStringNotContainsString('"browser"', $about->content, 'the follower has no browser');
        $listed = $tool->execute(['peer' => 'follower', 'method' => 'jobs.list', 'params' => ['context' => 'project:3']], $context);
        self::assertStringContainsString('Отчёт', $listed->content);
        self::assertSame([['leader', 'jobs.list', ['context' => 'project:3']]], $calls, 'the follower sees the agent, not its owner');
        self::assertFalse($tool->execute(['peer' => 'follower', 'method' => 'job.act', 'params' => ['id' => 7, 'action' => 'run_now']], $context)->isError);

        $shot = $tool->execute(['peer' => 'follower', 'method' => 'browser.shot'], $context);
        self::assertStringContainsString('inbox/follower/', $shot->content);
        self::assertContains("JPG\0", $sandbox->files[$context->member->id]);

        self::assertTrue($tool->execute(['peer' => 'follower', 'method' => 'devices.invite'], $context)->isError, 'a way in as the agent is closed');
        // who is not an owner of the leader does not act under its name
        $helper = (new \OpenCCK\Test\Support\InMemoryMemberRepository())->createAgent('helper', Role::user());
        self::assertTrue($tool->execute(['peer' => 'follower', 'method' => 'jobs.list'], new ToolContext(41, $context->conversationId, $helper, new NullCancellation(), $policy))->isError);

        // let out while its connection is open: the next call is refused
        $count = count($calls);
        $this->follower->members->setRole($this->leaderAgent()->id, Role::user(), \OpenCCK\Domain\Entity\MemberStatus::Rejected);
        self::assertTrue($tool->execute(['peer' => 'follower', 'method' => 'jobs.list'], $context)->isError);
        self::assertCount($count, $calls);
    }

    /** spec: brief/network.md#управление-по-a2a — a tab nobody watched has no picture at the first look */
    public function testATabOfAPeerIsAskedAgainForItsFirstPicture(): void {
        $this->follower(new ScriptedLlm([]));
        [, $context, $network] = $this->placesAtTheFollower();
        $waits = [];
        $this->server->useControl(new \OpenCCK\App\Peer\PeerControl(
            static function (Member $m, int $device, string $method, array $params) use (&$waits): array {
                $waits[] = [$params['wait'] ?? 0, $params['hash'] ?? ''];
                return count($waits) === 1 ? ['jpeg' => null, 'hash' => 'h1', 'state' => ['url' => 'https://example.com']] : ['jpeg' => base64_encode("JPG\0"), 'hash' => 'h1', 'state' => null, 'text' => ''];
            },
            new \OpenCCK\App\Api\CapabilityGroups(['browser' => static fn(): bool => true]),
            new NullLogger(),
        ));
        $tool = new \OpenCCK\App\Agent\Tool\Agents\PeerControlTool($network, new \OpenCCK\Test\Support\FakeSandbox());
        $told = $tool->execute(['peer' => 'follower', 'method' => 'browser.frame', 'params' => ['context' => 'project:3', 'profile' => 'main', 'id' => 'a1b2c3', 'panel' => 'p', 'control' => true]], $context);

        self::assertSame([[0, ''], [3, 'h1']], $waits);
        self::assertStringContainsString('example.com', $told->content, 'the state told once stays');
    }

    public function testWhatTakesAwayAtAPeerAsksFirst(): void {
        $this->follower(new ScriptedLlm([]));
        [, , $network] = $this->placesAtTheFollower();
        $tool = new \OpenCCK\App\Agent\Tool\Agents\PeerControlTool($network);
        $class = static fn(string $method, array $params = []): string => $tool->danger(['peer' => 'x', 'method' => $method, 'params' => $params])->value;
        self::assertSame(['read', 'read', 'write', 'write'], [$class('jobs.list'), $class('git.diff'), $class('job.act', ['action' => 'run_now']), $class('browser.input')]);
        foreach ([['explorer.drop', []], ['job.act', ['action' => 'cancel']], ['daemon.act', ['action' => 'delete']], ['git.act', ['op' => 'push']], ['git.act', ['op' => 'stage', 'agreed' => true]]] as [$method, $params]) {
            self::assertSame('irreversible', $class($method, $params), $method);
        }
        self::assertSame('write', $class('no.such'), 'an unknown method is not taken for reading');
    }

    /** spec: brief/network.md#сообщения-агента-в-места — a place the peer did not give is refused with why */
    public function testAPlaceNotGivenIsRefused(): void {
        $this->follower(new ScriptedLlm([]));
        [$tool, $context] = $this->placesAtTheFollower();

        $refused = $tool->execute(['action' => 'post', 'peer' => 'follower', 'place' => '-100999', 'text' => 'Привет'], $context);

        self::assertTrue($refused->isError);
        self::assertStringContainsString('ListPlaces', $refused->content);
        self::assertSame([], $this->follower->messenger->texts('send'));
        self::assertTrue($tool->execute(['action' => 'post', 'peer' => 'nobody', 'place' => '-100500/7', 'text' => 'Привет'], $context)->isError, 'an unknown peer');
        self::assertTrue($tool->execute(['action' => 'post', 'peer' => 'follower', 'text' => 'Привет'], $context)->isError, 'no place and no project');
    }

    /** spec: brief/network.md#справочник-сети — the directory of a peer, asked by ListPeers: with the permission of its role only */
    public function testTheDirectoryOfAPeerIsAskedWithThePermissionOnly(): void {
        $this->follower(new ScriptedLlm([]));
        $this->server->useDirectory(new \OpenCCK\App\Peer\PeerDirectory(
            $this->followerPeers,
            static fn(): array => [],
            static fn(): array => ['name' => 'Follower', 'url' => self::FOLLOWER . '/.well-known/agent-card.json', 'transport' => 'http', 'ws' => '', 'fingerprint' => 'SHA256:f', 'publicKey' => 'PEM'],
        ));
        $leader = new AgentStack(new ScriptedLlm([]));
        $agentOwner = $leader->members->ensureAgentOwner('telegram', '7', 'Owner of leader');
        $vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $vault->put('follower-entrance', 'token', self::ENTRANCE, $agentOwner);
        $network = $this->network(new InMemoryPeerRepository(), $leader, $this->leaderKey, self::LEADER, $agentOwner, $vault);
        $network->add($agentOwner, 'follower', self::FOLLOWER, 'follower-entrance');
        $tool = new \OpenCCK\App\Agent\Tool\Agents\PeerDirectoryTool(new \OpenCCK\App\Peer\PeerDirectory(new InMemoryPeerRepository(), static fn(): array => [], static fn(): array => ['name' => '', 'url' => '', 'transport' => '', 'ws' => '', 'fingerprint' => '', 'publicKey' => '']), $network);
        $context = new ToolContext(1, 1, $agentOwner, new NullCancellation());

        $refused = $tool->execute(['peer' => 'follower'], $context);
        self::assertTrue($refused->isError, 'the role the peer gave has no permission peers');
        self::assertStringContainsString('peers', $refused->content);

        Role::define('scout', 'Разведчик', 50, [\OpenCCK\Domain\Entity\Permission::Tools, \OpenCCK\Domain\Entity\Permission::Peers]);
        $agent = array_values(array_filter($this->followerPeers->keys(), static fn(array $k): bool => $k['name'] === 'leader'))[0];
        $this->follower->members->setRole($agent['member'], Role::of('scout'), \OpenCCK\Domain\Entity\MemberStatus::Active);
        $answered = $tool->execute(['peer' => 'follower'], $context);

        self::assertFalse($answered->isError, $answered->content);
        self::assertStringContainsString('"visible"', $answered->content);
        self::assertStringContainsString(self::FOLLOWER, $answered->content);
        Role::reset();
    }

    /** spec: brief/network.md#справочник-сети — the owner hides an agent from the directory and shows it again */
    public function testTheAgentOwnerHidesAnAgentFromTheDirectory(): void {
        $this->follower(new ScriptedLlm([]));
        $leader = new AgentStack(new ScriptedLlm([]));
        $agentOwner = $leader->members->ensureAgentOwner('telegram', '7', 'Owner of leader');
        $vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $vault->put('follower-entrance', 'token', self::ENTRANCE, $agentOwner);
        $peers = new InMemoryPeerRepository();
        $network = $this->network($peers, $leader, $this->leaderKey, self::LEADER, $agentOwner, $vault);
        $network->add($agentOwner, 'follower', self::FOLLOWER, 'follower-entrance');
        $commands = new \OpenCCK\App\Service\PeerCommands($network, $peers);

        $hidden = $commands->handle($agentOwner, 'hide follower');

        self::assertSame(['follower'], $peers->hidden());
        self::assertStringContainsString('follower', $hidden);
        self::assertNotSame($hidden, $commands->handle($agentOwner, 'hide follower'), 'hidden already is said so');
        self::assertStringContainsString(t('peer.peer_network.hidden'), $network->text(), '/peers marks the hidden agent');
        $commands->handle($agentOwner, 'show follower');
        self::assertSame([], $peers->hidden());
    }

    public function testFilesGoAheadOfTheTaskAndComeBackWithTheAnswer(): void {
        $this->follower(new ScriptedLlm([ScriptedLlm::text('Отчёт готов, файл приложен.')]));
        $leader = new AgentStack(new ScriptedLlm([]));
        $agentOwner = $leader->members->ensureAgentOwner('telegram', '7', 'Owner of leader');
        $vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $vault->put('follower-entrance', 'token', self::ENTRANCE, $agentOwner);
        $network = $this->network(new InMemoryPeerRepository(), $leader, $this->leaderKey, self::LEADER, $agentOwner, $vault);
        $network->add($agentOwner, 'follower', self::FOLLOWER, 'follower-entrance');

        $sandbox = new \OpenCCK\Test\Support\FakeSandbox();
        $sandbox->files[$agentOwner->id]['tables/data.csv'] = "a;b\n1;2";
        $conversation = $leader->conversations->openConversation($agentOwner->id, 'telegram', '7');
        $tool = new PeerDelegateTool($network, new InMemoryPeerRepository(), $leader->conversations, $sandbox);
        $policy = new \OpenCCK\Domain\Agent\MemberPolicy(null, new \OpenCCK\Domain\Agent\RunLimits(30, 1000, 900, 120), new \OpenCCK\Domain\Agent\SandboxLimits(100, 10, 5, 1000, 1), true);
        $lost = $tool->execute(['task' => 'Сделай отчёт', 'files' => ['tables/data.csv']], new ToolContext(1, $conversation, $agentOwner, new NullCancellation(), $policy));
        self::assertTrue($lost->isError, 'a task without a peer is an error, not the list of peers');
        // spec: brief/network.md#справочник-сети — who is not an owner gets the names of peers, not where their tokens lie
        $helper = $leader->members->createAgent('helper', \OpenCCK\Domain\Entity\Role::user());
        $named = $tool->execute([], new ToolContext(1, $conversation, $helper, new NullCancellation(), $policy));
        self::assertStringContainsString('follower', $named->content);
        self::assertStringNotContainsString('follower-entrance', $named->content);
        self::assertStringContainsString('follower-entrance', $tool->execute([], new ToolContext(1, $conversation, $agentOwner, new NullCancellation(), $policy))->content, 'the owner sees all, as in /peers');
        $given = $tool->execute(['peer' => 'follower', 'task' => 'Сделай отчёт по таблице', 'files' => ['tables/data.csv']], new ToolContext(1, $conversation, $agentOwner, new NullCancellation(), $policy));
        self::assertFalse($given->isError, $given->content);
        self::assertStringContainsString('data.csv', $given->content);
        delay(0.05);

        $prompt = array_slice($this->follower->llm->requests[0]->messages, -1)[0]->content ?? '';
        self::assertStringContainsString('data.csv', $prompt, 'the file came with the task, sent ahead');
        $task = array_values($this->followerPeers->tasks)[0];
        self::assertNotNull($task->runId);
        self::assertTrue($this->server->answerFile($task->runId, 'report.pdf', 'PDF-BYTES'));

        $network->poll();

        self::assertStringContainsString('Отчёт готов', implode("
", $leader->messenger->texts('send')));
        self::assertSame([['7', 'report.pdf', 'PDF-BYTES']], array_map(static fn(array $f): array => array_slice($f, 0, 3), $leader->messenger->files), 'the file of the answer comes to the chat');
    }

    /**
     * spec: brief/network.md#чтение-мест-агентами — an agent reads the feed of a place it was given, even with a stream
     * only to read, and takes its files; another place is refused
     */
    public function testAnAgentReadsTheFeedOfItsPlaceAndTakesItsFiles(): void {
        $this->follower(new ScriptedLlm([]));
        $this->placesAtTheFollower();
        $feed = new \OpenCCK\Infrastructure\Repository\InMemoryPlaceFeedRepository();
        $photo = ['kind' => 'photo', 'name' => 'frame.png', 'mime' => 'image/png', 'size' => 4, 'fileId' => '', 'duration' => null, 'width' => null, 'height' => null, 'kept' => true];
        $entry = $feed->put(new \OpenCCK\Domain\Peer\PlaceFeedEntry(0, 'telegram', '-100500', '7', '11', 'bot', '', 'кадр 2', null, [$photo], new \DateTimeImmutable('2026-12-04T10:00:00Z')));
        $feed->keep($entry, 0, 'PNG!');
        $feed->put(new \OpenCCK\Domain\Peer\PlaceFeedEntry(0, 'telegram', '-100600', '', '12', 'person', 'Чужой', 'не ваше', null, [], new \DateTimeImmutable('2026-12-04T10:00:00Z')));
        $this->server->usePlaceFiles(new \OpenCCK\App\Peer\PlaceFiles($feed, static fn(): ?string => null, str_repeat('k', 32), null, static fn(): int => time()));
        $leader = $this->leaderAgent();

        [, $read] = $this->server->handle($leader, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ReadPlace', 'params' => ['place' => '-100500/7', 'since' => '2026-12-01T00:00:00Z', 'limit' => 10]]);
        self::assertSame('кадр 2', self::dig($read, 'result', 'entries', 0, 'text'), (string) json_encode($read));
        self::assertSame('frame.png', self::dig($read, 'result', 'entries', 0, 'files', 0, 'name'));

        [, $file] = $this->server->handle($leader, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'GetPlaceFile', 'params' => ['place' => '-100500/7', 'entry' => $entry, 'file' => 0]]);
        self::assertSame(base64_encode('PNG!'), self::dig($file, 'result', 'raw'), (string) json_encode($file));

        [, $foreign] = $this->server->handle($leader, ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'ReadPlace', 'params' => ['place' => '-100600']]);
        self::assertSame(A2aServer::ERR_INVALID_PARAMS, self::dig($foreign, 'error', 'code'));
        [, $badTime] = $this->server->handle($leader, ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'ReadPlace', 'params' => ['place' => '-100500/7', 'since' => 'вчера']]);
        self::assertSame(A2aServer::ERR_INVALID_PARAMS, self::dig($badTime, 'error', 'code'));
        [, $wrongFile] = $this->server->handle($leader, ['jsonrpc' => '2.0', 'id' => 5, 'method' => 'GetPlaceFile', 'params' => ['place' => '-100500/7', 'entry' => $entry + 1, 'file' => 0]]);
        self::assertSame(A2aServer::ERR_INVALID_PARAMS, self::dig($wrongFile, 'error', 'code'));
    }

    /** spec: brief/network.md#личка-агента-как-место — a task of message_send and its answer are read back as a place */
    public function testAnAgentReadsItsPrivateConversation(): void {
        $this->follower(new ScriptedLlm([ScriptedLlm::text('Кадр готов.')]));
        $this->placesAtTheFollower();
        $repository = new \OpenCCK\Infrastructure\Repository\InMemoryPlaceFeedRepository();
        $this->server->usePlaceFiles(new \OpenCCK\App\Peer\PlaceFiles($repository, static fn(): ?string => null, str_repeat('k', 32), null, static fn(): int => time()));
        $this->server->useFeed(new \OpenCCK\App\Peer\PlaceFeed($repository, static fn(): bool => false, static fn(): string => 'telegram', static fn(): \DateTimeImmutable => new \DateTimeImmutable()));
        $leader = $this->leaderAgent();

        $this->server->handle($leader, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'SendMessage', 'params' => ['message' => ['messageId' => 'm-private', 'contextId' => 'ctx-a', 'role' => 'ROLE_USER', 'parts' => [['text' => 'Сделай кадр']]]]]);
        $this->follower->scheduler->awaitIdle();
        delay(0.2);
        [, $places] = $this->server->handle($leader, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ListPlaces', 'params' => []]);
        [, $read] = $this->server->handle($leader, ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'ReadPlace', 'params' => ['place' => 'private']]);

        self::assertContains('private', array_column((array) self::dig($places, 'result', 'places'), 'place'));
        self::assertSame(['Сделай кадр', 'ctx-a', 'person'], [self::dig($read, 'result', 'entries', 0, 'text'), self::dig($read, 'result', 'entries', 0, 'context'), self::dig($read, 'result', 'entries', 0, 'from', 'kind')], (string) json_encode($read, JSON_UNESCAPED_UNICODE));
        self::assertSame(['Кадр готов.', 'bot'], [self::dig($read, 'result', 'entries', 1, 'text'), self::dig($read, 'result', 'entries', 1, 'from', 'kind')]);
        [, $post] = $this->server->handle($leader, ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'PostMessage', 'params' => ['place' => 'private', 'text' => 'x', 'messageId' => 'p1']]);
        self::assertNotNull(self::dig($post, 'error'), 'nobody posts into a private conversation');
    }

    /** spec: brief/network.md#личка-агента-как-место — a task that ends without a run (refused) ends in the feed too */
    public function testARefusedTaskEndsInThePrivateConversation(): void {
        $this->follower(new ScriptedLlm([]));
        $this->placesAtTheFollower();
        $repository = new \OpenCCK\Infrastructure\Repository\InMemoryPlaceFeedRepository();
        $this->server->usePlaceFiles(new \OpenCCK\App\Peer\PlaceFiles($repository, static fn(): ?string => null, str_repeat('k', 32), null, static fn(): int => time()));
        $this->server->useFeed(new \OpenCCK\App\Peer\PlaceFeed($repository, static fn(): bool => false, static fn(): string => 'telegram', static fn(): \DateTimeImmutable => new \DateTimeImmutable()));
        $leader = $this->leaderAgent();

        $this->server->handle($leader, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'SendMessage', 'params' => ['message' => ['messageId' => 'm-deep', 'contextId' => 'ctx-d', 'role' => 'ROLE_USER', 'parts' => [['text' => 'Слишком глубоко']]], 'metadata' => ['mercurius' => ['depth' => A2aServer::MAX_DEPTH, 'path' => ['a', 'b', 'c']]]]]);
        [, $read] = $this->server->handle($leader, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ReadPlace', 'params' => ['place' => 'private']]);

        self::assertSame(['Слишком глубоко', sprintf(t('peer.a2a_server.tsepochka_delegirovaniya_dlinnee'), A2aServer::MAX_DEPTH)], [self::dig($read, 'result', 'entries', 0, 'text'), self::dig($read, 'result', 'entries', 1, 'text')], (string) json_encode($read, JSON_UNESCAPED_UNICODE));
        self::assertSame([], $this->follower->llm->requests, 'no run');
    }
}
