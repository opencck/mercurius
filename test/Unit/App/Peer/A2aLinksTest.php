<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer;

use Amp\Http\Client\HttpClient;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Peer\A2aClient;
use Mercurius\Peer\A2aLinks;
use OpenCCK\App\Peer\A2aServer;
use Mercurius\Peer\AgentIdentity;
use OpenCCK\App\Peer\PeerNetwork;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Peer\A2aTask;
use OpenCCK\Test\Support\A2aWire;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryPeerRepository;
use OpenCCK\Test\Support\InMemorySecretRepository;
use OpenCCK\Test\Support\InProcessA2aTransport;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

use function Amp\async;
use function Amp\delay;

/**
 * Connections between agents are listed on both sides and go both ways: an agent that connected here can be given a
 * task over its own connection, and a live connection is used instead of opening another.
 */
final class A2aLinksTest extends AsyncTestCase {
    /** @var array<string, array{stack: AgentStack, server: A2aServer, network: PeerNetwork, links: A2aLinks, key: AgentIdentity, owner: Member, peers: InMemoryPeerRepository, requests: \OpenCCK\App\Peer\AgentRequests}> */
    private array $agents = [];
    public int $connects = 0;

    /**
     * @param list<string> $script answers in turn instead of the same one
     * @param bool $addressless no address and no entrance: it only dials
     */
    private function agent(string $name, string $answer, array $script = [], bool $addressless = false, float $probe = 5.0): void {
        $stack = new AgentStack(new ScriptedLlm($script === [] ? array_fill(0, 6, ScriptedLlm::text($answer)) : array_map(static fn(string $t) => ScriptedLlm::text($t), $script)));
        $agentOwner = $stack->members->ensureAgentOwner('telegram', $name, 'Owner ' . $name);
        $vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $vault->put('entrance', 'token', 'entrance', $agentOwner);
        $key = AgentIdentity::generate();
        $peers = new InMemoryPeerRepository();
        $links = new A2aLinks();
        $url = $addressless ? '' : 'https://' . $name . '.example';
        $requests = new \OpenCCK\App\Peer\AgentRequests($peers, $stack->members, $stack->messenger, $name, retryDelays: []);
        $server = new A2aServer($peers, $stack->members, $stack->loop, $stack->runs, $stack->transcript, $stack->conversations, $stack->policies, 'test/model', $url, $name, 'test', new NullLogger(), $key, $addressless ? '' : 'entrance', transport: 'ws', links: $links, requests: $requests, probe: $probe);
        $stack->scheduler->useChatlessRuns($server);
        $test = $this;
        $connect = function (string $wsUrl, string $token) use ($test): InProcessA2aTransport {
            $test->connects++;
            if (parse_url($wsUrl, PHP_URL_HOST) === 'c.example') {
                throw new \RuntimeException('Сосед не ответил (down).');
            }
            $target = $test->agents[parse_url($wsUrl, PHP_URL_HOST) === 'b.example' ? 'b' : 'a']['server'];
            [$mine, $theirs] = InProcessA2aTransport::pair();
            async(static fn() => $target->serveSocket($theirs))->ignore();
            return $mine;
        };
        $client = new A2aClient(new HttpClient(new A2aWire($server), []), $key, null, $connect, $links, $server->handlerFor(...));
        $network = new PeerNetwork($peers, $stack->members, $vault, $client, $stack->conversations, $stack->transcript, $stack->messenger, $url, new NullLogger(), $key, static fn(): Member => $agentOwner, null, $links);
        $this->agents[$name] = ['stack' => $stack, 'server' => $server, 'network' => $network, 'links' => $links, 'key' => $key, 'owner' => $agentOwner, 'peers' => $peers, 'requests' => $requests];
    }

    /** Read anew each time: a connection is counted inside the event loop. */
    private function connects(): int {
        return $this->connects;
    }

    protected function setUp(): void {
        parent::setUp();
        $this->agent('a', 'A: готово');
        $this->agent('b', 'B: четыре');
        $this->connectAgents();
    }

    private function connectAgents(): void {
        // each owner lets the other agent in; only a knows b as a neighbour to connect to
        $this->agents['b']['network']->allow('agent-a', $this->agents['a']['key']->fingerprint(), Role::user());
        $this->agents['a']['network']->allow('agent-b', $this->agents['b']['key']->fingerprint(), Role::user());
        $cardOfB = $this->agents['b']['server']->card();
        $this->agents['a']['peers']->addPeer('b', 'https://b.example', 'entrance', $this->agents['b']['key']->publicKey, $cardOfB);
    }

    public function testAConnectionIsListedOnBothSides(): void {
        $this->agents['a']['network']->open('b');

        $out = $this->agents['a']['links']->all();
        $in = $this->agents['b']['links']->all();
        self::assertSame([[A2aLinks::OUT, 'b']], array_map(static fn(array $l): array => [$l['direction'], $l['name']], $out));
        self::assertSame([[A2aLinks::IN, 'agent-a']], array_map(static fn(array $l): array => [$l['direction'], $l['name']], $in));
        self::assertStringContainsString('agent-a', $this->agents['b']['network']->text(), 'the owner of b sees who is connected');
    }

    public function testTheAgentThatConnectedIsGivenATaskOverItsOwnConnection(): void {
        $this->agents['a']['network']->open('b');
        $b = $this->agents['b'];

        $task = $b['network']->delegate($b['owner'], 'agent-a', 'Сделай', 'telegram', 'b', 0, []);
        for ($i = 0; $i < 20 && ($b['peers']->outgoing[$task->id]->state ?? '') !== A2aTask::COMPLETED; $i++) {
            delay(0.02);
            $b['network']->poll();
        }

        self::assertSame(A2aTask::COMPLETED, $b['peers']->outgoing[$task->id]->state ?? null, 'b knows no address of a: the connection a opened carries the task');
        self::assertStringContainsString('A: готово', implode("\n", $b['stack']->messenger->texts('send')));
        self::assertSame(1, $this->connects);
    }

    public function testTheNeighbourTellsOverTheConnectionThatTheTaskEnded(): void {
        $a = $this->agents['a'];
        $a['network']->open('b');

        $task = $a['network']->delegate($a['owner'], 'b', 'Посчитай', 'telegram', 'a', 0, []);
        // no polling: b pushes the end of the task over the connection, a reads the answer at once
        for ($i = 0; $i < 25 && ($a['peers']->outgoing[$task->id]->state ?? '') !== A2aTask::COMPLETED; $i++) {
            delay(0.02);
        }

        self::assertSame(A2aTask::COMPLETED, $a['peers']->outgoing[$task->id]->state ?? null);
        self::assertStringContainsString('B: четыре', implode("
", $a['stack']->messenger->texts('send')));
    }

    public function testPeerCallWaitsForTheAnswerAndOrchestrateMergesTheParts(): void {
        // spec: brief/network.md#вызов-и-раздача-соседям — peer_call waits for one agent, peer_orchestrate gives parts to several and merges
        $a = $this->agents['a'];
        $a['network']->open('b');
        $conversation = $a['stack']->conversations->openConversation($a['owner']->id, 'telegram', 'a');
        $context = new \OpenCCK\App\Agent\Tool\ToolContext(1, $conversation, $a['owner'], new \Amp\NullCancellation());

        $called = (new \OpenCCK\App\Agent\Tool\Agents\PeerCallTool($a['network'], $a['peers'], $a['stack']->conversations))->execute(['peer' => 'b', 'task' => 'Посчитай', 'wait' => 5], $context);
        self::assertFalse($called->isError, $called->content);
        self::assertStringContainsString('B: четыре', $called->content, 'the answer comes back to the call');
        self::assertStringNotContainsString('B: четыре', implode("\n", $a['stack']->messenger->texts('send')), 'not to the chat');

        $merged = (new \OpenCCK\App\Agent\Tool\Agents\PeerOrchestrateTool($a['network'], $a['peers'], $a['stack']->conversations))->execute(['parts' => [['peer' => 'b', 'task' => 'Часть один'], ['peer' => 'b', 'task' => 'Часть два']], 'wait' => 5], $context);
        self::assertFalse($merged->isError, $merged->content);
        self::assertSame(2, substr_count($merged->content, 'B: четыре'), 'both parts answered and merged');
        self::assertStringContainsString('1.', $merged->content);
        self::assertStringContainsString('2.', $merged->content);
    }

    public function testAQuestionOfTheNeighbourIsAnsweredInTheSameContext(): void {
        // spec: brief/network.md#вызов-и-раздача-соседям — the leader answers the question of the neighbour in its context
        $this->agent('b', '', ['[INPUT_REQUIRED] Какой город?', 'Погода в Москве: ясно.']);
        $this->connectAgents();
        $a = $this->agents['a'];
        $a['network']->open('b');
        $conversation = $a['stack']->conversations->openConversation($a['owner']->id, 'telegram', 'a');
        $context = new \OpenCCK\App\Agent\Tool\ToolContext(1, $conversation, $a['owner'], new \Amp\NullCancellation());
        $call = new \OpenCCK\App\Agent\Tool\Agents\PeerCallTool($a['network'], $a['peers'], $a['stack']->conversations);

        $question = $call->execute(['peer' => 'b', 'task' => 'Какая погода?', 'wait' => 5], $context);
        self::assertStringContainsString('Какой город?', $question->content);
        $asked = array_key_last($a['peers']->outgoing);
        self::assertNotNull($asked);
        self::assertNotSame('', $a['peers']->outgoing[$asked]->contextId, 'the context of the neighbour is kept');

        $answer = $call->execute(['peer' => 'b', 'task' => 'Москва', 'reply_to' => $asked, 'wait' => 5], $context);
        self::assertStringContainsString('Погода в Москве', $answer->content);
        $second = $this->agents['b']['stack']->llm->requests[1]->messages ?? [];
        self::assertStringContainsString('Какой город?', implode("\n", array_map(static fn($m): string => $m->content, $second)), 'the neighbour sees its question: the same context');
    }

    public function testTheLeaderCancelsATaskAndAnOldTaskEndsByItsDeadline(): void {
        // spec: brief/network.md#вызов-и-раздача-соседям — CancelTask by the leader; a task without an answer ends after two hours
        $a = $this->agents['a'];
        $a['network']->open('b');
        $conversation = $a['stack']->conversations->openConversation($a['owner']->id, 'telegram', 'a');
        $context = new \OpenCCK\App\Agent\Tool\ToolContext(1, $conversation, $a['owner'], new \Amp\NullCancellation());

        $task = $a['network']->delegate($a['owner'], 'b', 'Долгая работа', 'telegram', 'a', 0, []);
        $canceled = (new \OpenCCK\App\Agent\Tool\Agents\PeerCancelTool($a['network']))->execute(['task' => $task->id], $context);
        self::assertFalse($canceled->isError, $canceled->content);
        self::assertSame(A2aTask::CANCELED, $a['peers']->outgoing[$task->id]->state ?? null);

        $old = $a['peers']->addOutgoing('b', 'gone-task', $a['owner']->id, 'telegram', 'a', 'старая задача', A2aTask::WORKING);
        $a['peers']->outgoingAt[$old->id] = time() - 3 * 3600;
        $fresh = $a['network']->delegate($a['owner'], 'b', 'Свежая', 'telegram', 'a', 0, []);
        for ($i = 0; $i < 20 && ($a['peers']->outgoing[$fresh->id]->state ?? '') !== A2aTask::COMPLETED; $i++) {
            delay(0.02);
            $a['network']->poll();
        }
        self::assertSame(A2aTask::FAILED, $a['peers']->outgoing[$old->id]->state ?? null, 'past its deadline');
        self::assertSame(A2aTask::COMPLETED, $a['peers']->outgoing[$fresh->id]->state ?? null, 'the others are still read');
    }

    public function testTheNeighbourKeepsTheLeadersRunAndTakesItsTokenCap(): void {
        // spec: brief/network.md#вызов-и-раздача-соседям — the leader's run and its token cap go in metadata.mercurius
        $a = $this->agents['a'];
        $a['network']->open('b');
        $conversation = $a['stack']->conversations->openConversation($a['owner']->id, 'telegram', 'a');
        $policy = new \OpenCCK\Domain\Agent\MemberPolicy(null, new \OpenCCK\Domain\Agent\RunLimits(30, 777, 900, 120), null, true);
        $context = new \OpenCCK\App\Agent\Tool\ToolContext(7, $conversation, $a['owner'], new \Amp\NullCancellation(), $policy);

        (new \OpenCCK\App\Agent\Tool\Agents\PeerCallTool($a['network'], $a['peers'], $a['stack']->conversations))->execute(['peer' => 'b', 'task' => 'Посчитай', 'wait' => 5], $context);

        $b = $this->agents['b'];
        $task = end($b['peers']->tasks);
        self::assertNotFalse($task);
        self::assertSame(7, $task->leaderRun, 'the run of the leader is kept for the trace');
        self::assertNotNull($task->runId);
        $run = $b['stack']->runs->find($task->runId);
        self::assertNotNull($run);
        self::assertLessThanOrEqual(777, $run->limits->tokenBudget, 'the neighbour takes the smaller budget');
    }

    public function testANoticeOfATaskThisAgentDidNotGiveChangesNothing(): void {
        $a = $this->agents['a'];
        $a['network']->noticed('b', 'TaskStatusUpdate', ['id' => 'task-unknown', 'state' => A2aTask::COMPLETED]);
        $a['network']->noticed('b', 'Whatever', []);
        self::assertSame([], $a['stack']->messenger->texts('send'));
    }

    public function testARevokedKeyStopsWorkingOnTheOpenConnectionAndTheConnectionCloses(): void {
        $a = $this->agents['a'];
        $b = $this->agents['b'];
        $a['network']->open('b');
        $a['network']->delegate($a['owner'], 'b', 'Посчитай', 'telegram', 'a', 0, []);

        // spec: brief/network.md#подпись-адреса-доказательство-ключа-и-маскирование — a revoked key does not work on a connection already open
        $b['peers']->revokeKey('agent-a');
        $refused = null;
        try {
            $a['network']->delegate($a['owner'], 'b', 'Ещё', 'telegram', 'a', 0, []);
        } catch (\RuntimeException|\DomainException $e) {
            $refused = $e->getMessage();
        }
        self::assertNotNull($refused, 'a revoked agent gave a task over its open connection');

        delay(0.02);
        self::assertSame([], $b['links']->all(), 'the connection of a revoked key is closed');

        $b['peers']->restoreKey($a['key']->fingerprint());
        $a['network']->open('b');
        self::assertNotSame([], $b['links']->all());
        $dropped = new \ArrayObject();
        $b['network']->onRevoked(static function (string $fingerprint) use ($dropped): void {
            $dropped->append($fingerprint);
        });
        self::assertTrue($b['network']->revoke('agent-a'));
        delay(0.02);
        self::assertSame([], $b['links']->all(), '/peer revoke closes the connections of that key');
        // spec: brief/network.md#как-устроен-вход-mcp — and the tokens of /mcp of that key go too
        self::assertSame([$a['key']->fingerprint()], $dropped->getArrayCopy());
    }

    public function testALiveConnectionIsUsedInsteadOfAnotherAndCanBeClosed(): void {
        $a = $this->agents['a'];
        $a['network']->open('b');
        $a['network']->delegate($a['owner'], 'b', 'Посчитай', 'telegram', 'a', 0, []);
        $a['network']->delegate($a['owner'], 'b', 'Ещё', 'telegram', 'a', 0, []);

        self::assertSame(1, $this->connects, 'one connection carries every task');
        delay(0.1); // the answers come back over the same connection before it is closed
        self::assertSame(1, $this->connects(), 'the answers came over it too');
        $all = $a['links']->all();
        $id = $all === [] ? 0 : $all[0]['id'];
        self::assertTrue($a['network']->closeLink($id));
        delay(0.02);
        self::assertSame([], $a['links']->all());
        self::assertSame([], $this->agents['b']['links']->all(), 'the other side sees it closed');
    }

    public function testAMemberTheAgentOwnerGaveTheToolOpensAConnectionToo(): void {
        $a = $this->agents['a'];
        $guest = $a['stack']->members->createAgent('rekryt', Role::user());
        $tool = new \OpenCCK\App\Agent\Tool\Agents\PeerLinksTool($a['network']);
        $context = new \OpenCCK\App\Agent\Tool\ToolContext(1, 1, $guest, new \Amp\NullCancellation());

        $result = $tool->execute(['action' => 'open', 'peer' => 'b'], $context);

        self::assertFalse($result->isError, 'the policy decides who has the tool, not the tool itself: ' . $result->content);
        self::assertCount(1, $a['links']->all());
    }

    public function testAConnectionTheAgentOpenedIsKeptAndOpenedAgainWhenItDrops(): void {
        $a = $this->agents['a'];
        $a['network']->open('b');
        self::assertTrue($a['peers']->peer('b')?->keep, 'kept, also after a restart');

        foreach ($this->agents['b']['links']->all() as $link) {
            $this->agents['b']['links']->close($link['id']);
        }
        delay(0.02);
        self::assertSame([], $a['links']->all(), 'the other side dropped it');
        $a['network']->keepAlive();

        self::assertSame(2, $this->connects(), 'opened again');
        $live = $a['links']->all();
        self::assertSame([[A2aLinks::OUT, 'b']], array_map(static fn(array $l): array => [$l['direction'], $l['name']], $live));
        $a['network']->keepAlive();
        self::assertSame(array_column($live, 'id'), array_column($a['links']->all(), 'id'), 'a live connection is left alone');
    }

    public function testClosingAConnectionStopsKeepingIt(): void {
        $a = $this->agents['a'];
        $a['network']->open('b');
        $all = $a['links']->all();
        $id = $all === [] ? 0 : $all[0]['id'];

        self::assertTrue($a['network']->closeLink($id));
        delay(0.02);
        $a['network']->keepAlive();

        self::assertFalse($a['peers']->peer('b')?->keep);
        self::assertSame(1, $this->connects);
    }

    public function testAnUnreachableNeighbourIsTriedAgainLater(): void {
        $a = $this->agents['a'];
        $a['peers']->addPeer('c', 'https://c.example', 'entrance', $this->agents['b']['key']->publicKey, ['mercurius' => ['transport' => 'ws', 'ws' => 'wss://c.example/a2a/ws']]);
        $a['peers']->setKeep('c', true);

        $a['network']->keepAlive();
        $a['network']->keepAlive();

        self::assertSame(1, $this->connects, 'one try, the next after a pause');
        self::assertTrue($a['peers']->peer('c')?->keep, 'still kept: it may come back');
    }

    public function testANeighbourNotLetInKnocksOverMyConnectionAndIsLetInWithoutReconnecting(): void {
        $a = $this->agents['a'];
        $b = $this->agents['b'];
        // a connects to b, but a's owner never let b give tasks
        $a['peers']->revokeKey('agent-b');
        $a['network']->open('b');

        try {
            $b['network']->delegate($b['owner'], 'agent-a', 'Как дела?', 'telegram', 'b', 0, []);
            self::fail('a took a task from b without its owner');
        } catch (\DomainException $e) {
            self::assertStringContainsString('waits for the decision', $e->getMessage());
        }
        $cards = array_values(array_filter($a['stack']->messenger->texts('send'), static fn(string $t): bool => str_contains($t, 'хочет ставить мне задачи')));
        self::assertCount(1, $cards, 'the owner of a is asked');
        self::assertStringContainsString('b', $cards[0]);

        $a['requests']->handleCallback(new \Mercurius\Messenger\IncomingCallback('telegram', 'cb', 'a', 'a', 'Owner', null, 'pa:1:u', 'u1'));
        $out = $b['network']->delegate($b['owner'], 'agent-a', 'Как дела?', 'telegram', 'b', 0, []);

        self::assertNotSame('', $out->remoteId, 'the same connection carries the task now');
        self::assertSame(1, $this->connects());
    }

    /** @return array{stack: AgentStack, server: A2aServer, network: PeerNetwork, links: A2aLinks, key: AgentIdentity, owner: Member, peers: InMemoryPeerRepository, requests: \OpenCCK\App\Peer\AgentRequests} */
    private function of(string $name): array {
        return $this->agents[$name] ?? throw new \LogicException('no agent ' . $name);
    }

    /** A value deep in an answer, or null. */
    private static function dig(mixed $value, string ...$keys): mixed {
        foreach ($keys as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }
            /** @var mixed $value */
            $value = $value[$key];
        }
        return $value;
    }

    /** The models of an agent given to a member, on its server. */
    private function giveModels(string $agent, int $to): void {
        $store = new \OpenCCK\Test\Support\InMemoryPeerModelShares();
        $catalog = new \OpenCCK\Test\Support\InMemoryModelStores();
        $catalog->replace('openrouter', [new \Mercurius\Llm\ModelCatalog\ModelInfo('a/opus', 'Opus', 200000, 0.000003, 0.000015, ['text'], ['text'], ['tools'], 4000)]);
        $shares = new \OpenCCK\App\Peer\Models\ModelShares($store, $catalog, static fn(): array => ['openrouter'], new \OpenCCK\App\Agent\Model\ProviderRegistry(), $this->agents[$agent]['stack']->members);
        $shares->give($to, null, 'openrouter', 1);
        $this->agents[$agent]['server']->useModels(new \OpenCCK\App\Peer\Models\PeerModelServer($shares, new \OpenCCK\App\Peer\Models\ModelLedger($store, $shares), new \OpenCCK\App\Peer\Models\ModelCalls(),
            new \OpenCCK\Infrastructure\Llm\ProviderRouter(['openrouter' => new \OpenCCK\Test\Support\GatedLlm()]), $store, $this->agents[$agent]['key']->fingerprint()));
    }

    /** An agent with no address of its own that dialed b; each side let the other in. */
    private function addressless(): void {
        $this->agent('n', 'N: готово', [], true);
        $n = $this->of('n');
        $b = $this->of('b');
        $b['network']->allow('agent-n', $n['key']->fingerprint(), Role::user());
        $n['network']->allow('agent-b', $b['key']->fingerprint(), Role::user());
        $n['peers']->addPeer('b', 'https://b.example', 'entrance', $b['key']->publicKey, $b['server']->card());
    }

    public function testAgentWithoutAddressServesItsOutgoingLink(): void {
        // spec: brief/network.md#одно-соединение-и-агент-без-адреса — the one who dialed is a full side
        $this->addressless();
        $n = $this->of('n');
        $b = $this->of('b');
        $idOfB = $n['peers']->memberByFingerprint($b['key']->fingerprint());
        $agentB = $idOfB === null ? null : $n['stack']->members->find($idOfB);
        self::assertNotNull($agentB);
        $this->giveModels('n', $agentB->id);
        $n['network']->open('b');

        $link = $b['links']->named('agent-n');
        self::assertNotNull($link);
        $models = A2aClient::over($link, 'ListModels', []);
        self::assertSame('openrouter:a/opus', self::dig($models, 'models', '0', 'id'));

        $task = $b['network']->delegate($b['owner'], 'agent-n', 'Сделай', 'telegram', 'b', 0, []);
        for ($i = 0; $i < 20 && ($b['peers']->outgoing[$task->id]->state ?? '') !== A2aTask::COMPLETED; $i++) {
            delay(0.02);
            $b['network']->poll();
        }
        self::assertSame(A2aTask::COMPLETED, $b['peers']->outgoing[$task->id]->state ?? null);
    }

    /**
     * spec: brief/network.md#методы-моделей-в-протоколе — a neighbour added before it served models keeps its old card
     *       here; over a live connection it is asked all the same, as an agent known only by its connection is
     */
    public function testNeighbourAddedByAnOldCardIsAskedOverItsConnection(): void {
        $a = $this->of('a');
        $b = $this->of('b');
        $old = $b['server']->card();
        $old['mercurius'] = ['publicKey' => $b['key']->publicKey, 'transport' => 'ws', 'ws' => 'wss://b.example/a2a/ws'];
        $a['peers']->addPeer('b', 'https://b.example', 'entrance', $b['key']->publicKey, $old);
        $network = $a['network'];
        $fpOfB = $b['key']->fingerprint();
        $before = $network->reach($fpOfB);
        self::assertNotNull($before);
        self::assertFalse($before['declares'], 'no connection: the card is all there is');

        $network->open('b');

        $after = $network->reach($fpOfB);
        self::assertNotNull($after);
        self::assertTrue($after['declares']);
    }

    /**
     * spec: brief/network.md#принимающая-сторона — the receiver reaches the neighbour that gives it models over the live
     *       connection, whichever side opened it, and calls a model as one of its own providers
     */
    public function testModelsOfANeighbourOverTheConnectionItOpened(): void {
        $this->addressless();
        $n = $this->of('n');
        $b = $this->of('b');
        $idOfB = $n['peers']->memberByFingerprint($b['key']->fingerprint());
        self::assertNotNull($idOfB);
        $this->giveModels('n', $idOfB);
        $n['network']->open('b');
        $fpOfN = $n['key']->fingerprint();

        $reach = $b['network']->reach($fpOfN);
        self::assertNotNull($reach);
        self::assertSame('agent-n', $reach['name']);
        self::assertInstanceOf(\Mercurius\Peer\A2aSocket::class, $reach['to']);
        self::assertTrue($reach['declares'], 'an agent known only by its connection is asked');
        self::assertSame([], $b['network']->modelNeighbours(), 'nothing to poll: the neighbour tells over its connection');
        self::assertNull($b['network']->reach(AgentIdentity::generate()->fingerprint()));

        $registry = new \OpenCCK\App\Agent\Model\ProviderRegistry();
        $network = $b['network'];
        $providers = new \OpenCCK\App\Peer\Models\PeerModelProviders(
            $registry,
            new \OpenCCK\Test\Support\InMemoryModelStores(),
            new \OpenCCK\Test\Support\InMemoryPeerModels(),
            static fn(string $fp): ?array => ($r = $network->reach($fp)) === null ? null : ['name' => $r['name'], 'declares' => $r['declares']],
            $network->modelList(...),
            $network->modelNeighbours(...),
            static fn(string $provider, string $fingerprint): \OpenCCK\Infrastructure\Llm\PeerChatClient => new \OpenCCK\Infrastructure\Llm\PeerChatClient(
                $provider,
                static fn(string $call, string $model, array $request, bool $stream, ?\Amp\Cancellation $c): \Mercurius\Peer\Models\ModelCallStream => $network->callModel($fingerprint, $call, $model, 'chat', $request, [], $stream, $c),
            ),
        );
        $providers->linked($fpOfN);
        $answer = (new \OpenCCK\Infrastructure\Llm\ProviderRouter([], null, null, $registry))
            ->complete(new \Mercurius\Llm\ChatRequest('peer-agent-n:openrouter:a/opus', [\Mercurius\Llm\Message::user('hi')]));

        self::assertSame('Hello', $answer->text);
        self::assertSame(0.0, $answer->usage->costUsd);

        // the neighbour took its models back and said so: the list is read anew
        $network->useModelProviders($providers);
        $this->giveModels('n', 0);
        $network->noticed('agent-n', \Mercurius\Peer\A2a::MODELS_CHANGED, []);
        delay(0.05);
        self::assertNull($registry->model('peer-agent-n', 'openrouter:a/opus'));

        // a revoked neighbour takes its provider with it
        self::assertTrue($network->revoke('agent-n'));
        self::assertNull($registry->source('peer-agent-n'));
    }

    /** spec: brief/network.md#виды-моделей-и-файлы-соседа — the end of a long call reaches the one who waits for it */
    public function testEndOfALongCallReachesItsWaiter(): void {
        $network = $this->of('b')['network'];
        $heard = [];
        $network->onModelCallUpdate(static function (string $call) use (&$heard): void {
            $heard[] = $call;
        });
        $network->noticed('agent-n', \Mercurius\Peer\A2a::MODEL_CALL_UPDATE, ['call' => 'f1', 'state' => 'done']);
        $network->noticed('agent-n', \Mercurius\Peer\A2a::MODEL_CALL_UPDATE, ['call' => ['not', 'a', 'key']]);
        self::assertSame(['f1'], $heard);
    }

    public function testLeavingNeighbourStopsItsCalls(): void {
        // spec: brief/network.md#пограничные-случаи-провайдер-и-отдающий — a revoked key or a removed neighbour stops
        //       the calls of models it runs here
        $a = $this->of('a');
        $b = $this->of('b');
        /** @var \ArrayObject<int, int> $left */
        $left = new \ArrayObject();
        $leaving = static function (int $member) use ($left): void {
            $left->append($member);
        };
        $a['network']->useLeaving($leaving);
        $b['network']->useLeaving($leaving);
        $bAtA = $a['peers']->memberByFingerprint($b['key']->fingerprint());
        $aAtB = $b['peers']->memberByFingerprint($a['key']->fingerprint());
        self::assertNotNull($bAtA);
        self::assertNotNull($aAtB);

        self::assertTrue($b['network']->revoke('agent-a'));
        self::assertSame([$aAtB], $left->getArrayCopy(), 'a revoked key');
        self::assertTrue($a['network']->removePeer('b'));
        self::assertSame([$aAtB, $bAtA], $left->getArrayCopy(), 'a removed neighbour');
    }

    public function testRemovedNeighbourTakesItsProvider(): void {
        $b = $this->of('b');
        $a = $this->of('a');
        self::assertNotNull($a['peers']->peer('b'));
        $registry = new \OpenCCK\App\Agent\Model\ProviderRegistry();
        $registry->add('peer-b', \OpenCCK\App\Agent\Model\ProviderRegistry::PEER, 'peer:' . $b['key']->fingerprint(), 'b', []);
        $a['network']->useModelProviders(new \OpenCCK\App\Peer\Models\PeerModelProviders(
            $registry,
            new \OpenCCK\Test\Support\InMemoryModelStores(),
            new \OpenCCK\Test\Support\InMemoryPeerModels(),
            static fn(): ?array => null,
            static fn(): \Mercurius\Peer\Models\PeerModelList => \Mercurius\Peer\Models\PeerModelList::parse([]),
            static fn(): array => [],
        ));

        self::assertTrue($a['network']->removePeer('b'));
        self::assertNull($a['peers']->peer('b'));
        self::assertNull($registry->source('peer-b'));
        self::assertFalse($a['network']->removePeer('b'));
    }

    public function testPathNamesAddresslessByFingerprint(): void {
        $this->addressless();
        $n = $this->of('n');
        $b = $this->of('b');
        $mine = 'key:' . $n['key']->fingerprint();
        self::assertSame($mine, $n['server']->chainName());
        $n['network']->open('b');

        $n['network']->delegate($n['owner'], 'b', 'Посчитай', 'telegram', 'n', 0, []);
        $paths = array_map(static fn(A2aTask $t): array => $t->path, array_values($b['peers']->tasks));
        self::assertContains($mine, $paths[0] ?? [], 'the task carries the key of the one without an address');
        self::assertSame('https://b.example', end($paths[0]));

        // a task that already went through n comes back to it: a loop
        $idOfB = $n['peers']->memberByFingerprint($b['key']->fingerprint());
        $agentB = $idOfB === null ? null : $n['stack']->members->find($idOfB);
        self::assertNotNull($agentB);
        $message = A2aClient::message('m-loop', 'Ещё раз', 1, [$mine, 'https://b.example']);
        $answer = $n['server']->handle($agentB, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'SendMessage', 'params' => $message])[1];
        self::assertSame(A2aTask::REJECTED, self::dig($answer, 'result', 'task', 'status', 'state'));
    }

    public function testNoEntrancesWithoutAddress(): void {
        $this->addressless();
        self::assertFalse($this->of('n')['server']->entrances());
        self::assertFalse($this->of('n')['server']->entrance('Bearer '));
        self::assertTrue($this->of('b')['server']->entrances());
    }

    /** Dials b with the key of a by hand, as a second connection would. */
    private function dialB(): \Mercurius\Peer\A2aSocket {
        [$mine, $theirs] = InProcessA2aTransport::pair();
        async(fn() => $this->of('b')['server']->serveSocket($theirs))->ignore();
        return \Mercurius\Peer\A2aSocket::open($mine, $this->of('a')['key'], $this->of('b')['key']->publicKey, audience: 'https://b.example');
    }

    public function testSecondDialIsRefused(): void {
        $this->of('a')['network']->open('b');
        try {
            $this->dialB();
            self::fail('a second connection with the same agent is refused');
        } catch (\Mercurius\Peer\A2aAlreadyLinked) {
            // the first one stays
        }
        self::assertCount(1, $this->of('b')['links']->all());
        $this->of('a')['network']->open('b');
        self::assertSame(1, $this->connects, 'the live one is used, nothing is dialed');
    }

    public function testRefusalProbesTheOldLink(): void {
        $this->agents = [];
        $this->agent('a', 'A: готово');
        $this->agent('b', 'B: четыре', [], false, 0.1);
        $this->connectAgents();
        // a connection of a that went silent: the handshake passed, then nothing answers on it
        [$mine, $theirs] = InProcessA2aTransport::pair();
        async(fn() => $this->of('b')['server']->serveSocket($theirs))->ignore();
        $hello = ['type' => 'hello', 'version' => \Mercurius\Peer\A2aSocket::VERSION, 'key' => $this->of('a')['key']->publicKey, 'nonce' => 'client-nonce-0123456789'];
        $mine->send(json_encode($hello, JSON_THROW_ON_ERROR));
        $challenge = json_decode((string) $mine->receive(), true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($challenge);
        $serverNonce = isset($challenge['nonce']) && is_string($challenge['nonce']) ? $challenge['nonce'] : '';
        $mine->send(json_encode(['type' => 'auth', 'signature' => $this->of('a')['key']->sign(\Mercurius\Peer\AgentIdentity::wsClientData($serverNonce, 'client-nonce-0123456789', $this->of('b')['key']->fingerprint(), 'https://b.example'))], JSON_THROW_ON_ERROR));
        $mine->receive();
        self::assertCount(1, $this->of('b')['links']->all());

        try {
            $this->dialB();
            self::fail('refused while the old one is listed');
        } catch (\Mercurius\Peer\A2aAlreadyLinked) {
        }
        delay(0.3);
        self::assertSame([], $this->of('b')['links']->all(), 'the silent one did not answer the probe and was closed');
        $this->dialB();
        self::assertCount(1, $this->of('b')['links']->all());
    }

    public function testKeepAliveSkipsWhenIncomingIsAlive(): void {
        $a = $this->of('a');
        $b = $this->of('b');
        $b['peers']->addPeer('a', 'https://a.example', 'entrance', $a['key']->publicKey, $a['server']->card());
        $b['peers']->setKeep('a', true);
        $a['network']->open('b');

        $b['network']->keepAlive();

        self::assertSame(1, $this->connects, 'b keeps a, but the connection a opened is alive');
    }

    public function testHelloAddressIsOnlyShown(): void {
        $visitor = \Mercurius\Peer\AgentIdentity::generate();
        [$mine, $theirs] = InProcessA2aTransport::pair();
        async(fn() => $this->of('b')['server']->serveSocket($theirs))->ignore();
        try {
            \Mercurius\Peer\A2aSocket::open($mine, $visitor, $this->of('b')['key']->publicKey, about: ['name' => 'west', 'url' => 'https://west.example'], audience: 'https://b.example');
            self::fail('a visitor is not let in');
        } catch (\RuntimeException) {
        }
        self::assertStringContainsString('https://west.example', implode("\n", $this->of('b')['stack']->messenger->texts('send')), 'the owner sees the address');
        self::assertSame(0, $this->connects, 'nothing dials it');
    }
}
