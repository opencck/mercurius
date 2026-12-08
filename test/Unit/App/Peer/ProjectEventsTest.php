<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Peer\ProjectEvents;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use OpenCCK\Test\Support\ScriptedLlm;

/**
 * spec: brief/network.md#события-проекта-для-агентов
 */
final class ProjectEventsTest extends AsyncTestCase {
    private AgentStack $stack;
    private InMemoryProjectRepository $projects;
    private Member $agentOwner;
    private Member $agent;
    /** @var list<array{int, string, array{project: mixed, place: mixed, run: int, from: string, text: string, answer: string, status: string, at: string}}> */
    private array $pushed = [];
    private ProjectEvents $events;

    protected function setUp(): void {
        parent::setUp();
        $this->stack = new AgentStack(new ScriptedLlm([]));
        $this->agentOwner = $this->stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->agent = $this->stack->members->createAgent('helper', Role::user());
        $this->projects = new InMemoryProjectRepository();
        $this->events = new ProjectEvents(
            $this->stack->runs,
            $this->stack->conversations,
            $this->stack->transcript,
            $this->projects,
            $this->stack->members,
            function (int $memberId, string $method, array $params): bool {
                /** @var array{project: mixed, place: mixed, run: int, from: string, text: string, answer: string, status: string, at: string} $params */
                $this->pushed[] = [$memberId, $method, $params];
                return true;
            },
        );
    }

    /** @return list<array{int, string, array<string, mixed>}> what went out so far */
    private function pushed(): array {
        return $this->pushed;
    }

    /** A finished run of $sender in a chat: what was asked and what was answered. */
    private function exchange(Member $sender, string $chat, string $thread, string $asked, string $answered): int {
        $conversation = $this->stack->conversations->openConversation($sender->id, 'telegram', $chat, $thread);
        $run = $this->stack->runs->start($conversation, $sender->id, 'test/model', new RunLimits(30, 100_000, 900, 120)) ?? self::fail('no run');
        $this->stack->transcript->appendUser($conversation, $run->id, $asked);
        $this->stack->transcript->appendAssistant($conversation, $run->id, $answered, []);
        $this->stack->runs->setStatus($run->id, \OpenCCK\Domain\Agent\RunStatus::Done);
        return $run->id;
    }

    public function testAnAgentOfAProjectLearnsWhatWasSaidInItsTopic(): void {
        $project = $this->projects->create('Поиск', 'работа');
        $this->projects->activate('telegram', '-100500', $project->id, '4');
        $this->projects->share($project->id, $this->agent->id, 'read', null);

        $this->events->finished($this->exchange($this->agentOwner, '-100500', '4', 'Что с откликами?', 'Отправлено три.'));

        self::assertCount(1, $this->pushed);
        [$to, $method, $params] = $this->pushed[0];
        self::assertSame([$this->agent->id, 'ProjectEvent'], [$to, $method]);
        self::assertSame(['id' => $project->id, 'name' => 'Поиск'], $params['project']);
        self::assertSame(['channel' => 'telegram', 'chat' => '-100500', 'thread' => '4'], $params['place']);
        self::assertSame('Что с откликами?', $params['text']);
        self::assertSame('Отправлено три.', $params['answer']);
        self::assertStringContainsString('Owner', $params['from']);
    }

    /** spec: brief/network.md#кто-пишет-в-ленте — an event names who wrote by the same steady sign the feed uses */
    public function testAnEventNamesWhoWroteByTheSignOfTheFeed(): void {
        $signs = new \OpenCCK\App\Peer\PeopleSigns(str_repeat('k', 32), fn(string $messenger, string $user): bool => $user === '42');
        $this->events->usePeople($signs);
        $project = $this->projects->create('Поиск', 'работа');
        $this->projects->activate('telegram', '-100500', $project->id, '4');
        $this->projects->share($project->id, $this->agent->id, 'read', null);
        $guest = $this->stack->members->createVisitor('telegram', '555', 'Гость');

        $this->events->finished($this->exchange($this->agentOwner, '-100500', '4', 'Что с откликами?', 'Три.'));
        $this->events->finished($this->exchange($guest, '-100500', '4', 'А у меня?', 'Нет.'));
        $this->events->posted($this->stack->members->createAgent('claude', Role::user()), 'Сборка готова', null, $project->id);

        $params = array_map(static fn(array $p): array => $p[2], $this->pushed());
        self::assertCount(3, $params);
        $agentOwner = $params[0] ?? [];
        $person = $params[1] ?? [];
        $agent = $params[2] ?? [];
        self::assertSame([$signs->of('telegram', '42'), 'telegram', true], [$agentOwner['fromId'] ?? null, $agentOwner['fromMessenger'] ?? null, $agentOwner['owner'] ?? null]);
        self::assertSame($signs->of('telegram', '555'), $person['fromId'] ?? null);
        self::assertArrayNotHasKey('owner', $person);
        self::assertArrayNotHasKey('fromMessenger', $agent, 'an agent of the network writes over the network, not a messenger');
        $agentSign = $agent['fromId'] ?? null;
        self::assertIsString($agentSign);
        self::assertMatchesRegularExpression('~^agent-\d+$~', $agentSign);
    }

    public function testNothingGoesOutOfAChatWithoutAProjectOrToAVisitor(): void {
        $project = $this->projects->create('Поиск', 'работа');
        $this->projects->activate('telegram', '-100500', $project->id, '4');

        $this->events->finished($this->exchange($this->agentOwner, '-100500', '4', 'вопрос', 'ответ'));
        self::assertSame([], $this->pushed, 'the agent has no access to the project');

        $this->projects->share($project->id, $this->agent->id, 'read', null);
        $this->events->finished($this->exchange($this->agentOwner, '42', '', 'личное', 'ответ'));
        self::assertSame([], $this->pushed, 'the owner\'s private chat is not a chat of the project');
    }

    public function testAnAgentIsNotToldItsOwnWordsAndAnAgentOwnerAgentIsTold(): void {
        $mine = $this->projects->create('Поиск', 'работа', $this->agent->id);
        $this->projects->activate('telegram', '-100500', $mine->id, '4');

        $this->events->finished($this->exchange($this->agent, '-100500', '4', 'сам спросил', 'ответ'));
        self::assertSame([], $this->pushed, 'whoever wrote knows it already');

        $this->events->finished($this->exchange($this->agentOwner, '-100500', '4', 'вопрос владельца', 'ответ'));
        self::assertSame([$this->agent->id], array_column($this->pushed, 0), 'the agent that owns the project is told too');
    }

    public function testASecretIsNotCarriedInAnEvent(): void {
        $project = $this->projects->create('Поиск', 'работа');
        $this->projects->activate('telegram', '-100500', $project->id, '4');
        $this->projects->share($project->id, $this->agent->id, 'write', null);

        $this->events->finished($this->exchange($this->agentOwner, '-100500', '4', 'пароль: hunter2secret', 'Записал.'));

        self::assertStringNotContainsString('hunter2secret', json_encode($this->pushed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function testANeighbourSubscribedToATopicHearsItAndNothingOfOtherPlaces(): void {
        // spec: brief/network.md#потоки-мест-для-агентов
        $streams = new \OpenCCK\Test\Support\InMemoryPlaceStreamRepository();
        $this->events->useStreams($streams);
        $commands = new \OpenCCK\App\Peer\StreamCommands($streams, $this->stack->members, new \Psr\Log\NullLogger(), $this->projects);
        $inTopic = new \Mercurius\Messenger\IncomingMessage('telegram', '-100500', '42', 'owner', 'Owner', '/stream give helper', '1', null, false, new \DateTimeImmutable(), '1', '4', ...\OpenCCK\Test\Support\TelegramFields::of(['is_topic_message' => true]));
        self::assertStringContainsString('дан поток', $commands->handle($this->agentOwner, $inTopic, '/stream', 'give helper'));
        $stream = $streams->of($this->agent->id)[0];

        $this->events->finished($this->exchange($this->agentOwner, '-100500', '4', 'до подписки', 'ответ'));
        self::assertSame([], $this->pushed, 'given but not subscribed yet');
        $streams->setSubscribed($stream->id, true);

        $this->events->finished($this->exchange($this->agentOwner, '-100500', '4', 'в теме', 'ответ в теме'));
        $this->events->finished($this->exchange($this->agentOwner, '-100500', '9', 'в другой теме', 'ответ'));
        $this->events->finished($this->exchange($this->agentOwner, '-100777', '', 'в другом чате', 'ответ'));

        $pushed = $this->pushed();
        self::assertCount(1, $pushed);
        [$to, $method, $params] = $pushed[0];
        self::assertSame([$this->agent->id, 'PlaceEvent'], [$to, $method]);
        self::assertSame('в теме', $params['text']);
        self::assertSame($stream->id, $params['stream'] ?? null);

        self::assertStringContainsString('отозван', $commands->handle($this->agentOwner, $inTopic, '/stream', 'take helper'));
        $this->events->finished($this->exchange($this->agentOwner, '-100500', '4', 'после отзыва', 'ответ'));
        self::assertCount(1, $this->pushed(), 'taken back: the subscription ended at once');
    }

    public function testTheAgentOwnerGivesANeighbourTheStreamOfThePrivateChat(): void {
        // spec: brief/network.md#потоки-мест-для-агентов
        $streams = new \OpenCCK\Test\Support\InMemoryPlaceStreamRepository();
        $this->events->useStreams($streams);
        $commands = new \OpenCCK\App\Peer\StreamCommands($streams, $this->stack->members, new \Psr\Log\NullLogger(), $this->projects);
        $private = new \Mercurius\Messenger\IncomingMessage('telegram', '42', '42', 'owner', 'Owner', '/stream give helper', '2', null, true, new \DateTimeImmutable(), '2');
        self::assertStringContainsString('личка владельца', $commands->handle($this->agentOwner, $private, '/stream', 'give helper'));
        $streams->setSubscribed($streams->of($this->agent->id)[0]->id, true);

        $this->events->finished($this->exchange($this->agentOwner, '42', '', 'в личке', 'ответ в личке'));
        $this->events->finished($this->exchange($this->agentOwner, '-100500', '', 'в группе', 'ответ'));
        $pushed = $this->pushed();
        self::assertCount(1, $pushed);
        self::assertSame(['PlaceEvent', 'в личке'], [$pushed[0][1], $pushed[0][2]['text']]);

        // spec: brief/network.md#потоки-мест-для-агентов — a message that carried a secret, kept in the vault, does not go out
        $stashed = 'подключи сервер, пароль [скрыто]' . sprintf(\Mercurius\I18n\t('service.chat.soobschenie_soderzhalo_sekret_ono_udalen'), 'msg-77');
        $this->events->finished($this->exchange($this->agentOwner, '42', '', $stashed, 'Запись обновлена, пароль из секрета msg-77'));
        self::assertCount(1, $this->pushed(), 'the saving of a secret is not seen in the stream');

        self::assertStringContainsString('отозван',$commands->handle($this->agentOwner, $private, '/stream', 'take helper'));
        self::assertSame([], $streams->of($this->agent->id));
    }
}
