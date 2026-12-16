<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Model;

use Amp\PHPUnit\AsyncTestCase;
use DomainException;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use OpenCCK\App\Agent\Model\ModelRoles;
use OpenCCK\App\Agent\Model\ModelRouter;
use OpenCCK\App\Agent\Model\RequestClassifier;
use OpenCCK\App\Agent\Model\RoleConversations;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Agent\ModelRole;
use OpenCCK\Domain\Agent\RoutingDecision;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryConversationRepository;
use OpenCCK\Test\Support\InMemoryModelStores;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

/**
 * A change of the model of a role reaches the open conversations of that role from their next run.
 *
 * spec: brief/agent-loop.md#модели
 */
final class RoleChangeTest extends AsyncTestCase {
    private const A = 'openrouter:x/a';
    private const B = 'openrouter:x/b';

    private InMemoryModelStores $stores;
    private InMemoryConversationRepository $conversations;
    private ModelRoles $roles;
    private Member $agentOwner;
    private Member $agent;

    protected function setUp(): void {
        parent::setUp();
        $this->stores = new InMemoryModelStores();
        $model = static fn(string $id): ModelInfo => new ModelInfo($id, $id, 100_000, 0.0000001, 0.0000004, ['text'], ['text'], ['tools']);
        $this->stores->replace('openrouter', [$model('x/a'), $model('x/b'), $model('z-ai/glm-5.3-flash'), $model('openai/gpt-5.6-luna')]);
        $this->conversations = new InMemoryConversationRepository();
        $this->roles = new ModelRoles($this->stores, $this->stores, conversations: new RoleConversations($this->conversations, $this->stores, new NullLogger()));
        $this->roles->seed();
        $this->agentOwner = new Member(1, MemberType::Human, Role::admin(), 'Владелец');
        $this->agent = new Member(2, MemberType::Human, Role::user(), 'Участник');
        $this->stores->set(ModelRole::STRONG, ModelRef::parse(self::A), 'начальное', ModelRole::SET_BY_AGENT);
    }

    /** An open conversation that got the role when it opened (null — no record of its role). */
    private function open(string $chat, string $model, ?string $role): int {
        $id = $this->conversations->openConversation(1, 'telegram', $chat);
        $this->conversations->setMeta($id, 'промпт', $model);
        if ($role !== null) {
            $this->stores->record(new RoutingDecision($id, $role === ModelRole::STRONG ? 'complex' : 'normal', 'heuristic', $role, $model, 'при открытии'));
        }
        return $id;
    }

    public function testAConversationWhoseModelLeftTheListsMovesAtItsNextRun(): void {
        // spec: brief/models.md#беседа-после-смены-списков — seen live: the owner replaced the lists, the open conversation
        //       went on with the model that was in none of them
        $classifier = new RequestClassifier(new ScriptedLlm(), fn(): string => (string) $this->roles->model(ModelRole::CHEAP), new NullLogger());
        $router = new ModelRouter($classifier, $this->roles, $this->stores, $this->stores, 131072, new NullLogger());
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('привет'), ScriptedLlm::text('дальше'), ScriptedLlm::text('ещё')]), router: $router);
        $listed = true;
        $stack->scheduler->useModelLists(static function (string $model) use (&$listed): bool {
            return $listed;
        });

        $stack->say('привет');
        $stack->scheduler->awaitIdle();
        $first = $stack->llm->requests[0]->model;
        $stack->say('как дела');
        $stack->scheduler->awaitIdle();
        self::assertSame($first, $stack->llm->requests[1]->model, 'a model of the lists stays with its conversation');

        $listed = false;
        $this->stores->set(ModelRole::MAIN, ModelRef::parse(self::B), 'список сменился', ModelRole::SET_BY_AGENT);
        $stack->say('продолжай');
        $stack->scheduler->awaitIdle();

        self::assertSame(self::B, $stack->llm->requests[2]->model, 'the next run is routed anew');
        // the model learns it is another one now: seen live, a model that had just replaced another named itself the old one
        $note = \OpenCCK\App\Agent\Model\ModelChangeNote::text($first, self::B, \Mercurius\I18n\t('agent.model_change.lists'));
        self::assertStringContainsString($note, self::requestText($stack->llm->requests[2]));
    }

    private static function requestText(\Mercurius\Llm\ChatRequest $request): string {
        return implode("\n", array_map(static fn(\Mercurius\Llm\Message $m): string => $m->content, $request->messages));
    }

    public function testTheNextRunOfAConversationOfTheRoleGoesOnTheNewModel(): void {
        $classifier = new RequestClassifier(new ScriptedLlm(), fn(): string => (string) $this->roles->model(ModelRole::CHEAP), new NullLogger());
        $router = new ModelRouter($classifier, $this->roles, $this->stores, $this->stores, 131072, new NullLogger());
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('план'), ScriptedLlm::text('дальше')]), router: $router);
        $roles = new ModelRoles($this->stores, $this->stores, conversations: new RoleConversations($stack->conversations, $this->stores, new NullLogger(), $stack->transcript));

        $stack->say('Спроектируй архитектуру сервиса уведомлений');
        $stack->scheduler->awaitIdle();
        $change = $roles->set(ModelRole::STRONG, self::B, 'владелец попросил убрать дорогую модель', $this->agentOwner, false);
        $stack->say('продолжай');
        $stack->scheduler->awaitIdle();

        self::assertSame([self::A, self::B], [$stack->llm->requests[0]->model, $stack->llm->requests[1]->model]);
        self::assertSame(1, $change->moved);
        $last = end($this->stores->decisions);
        self::assertNotFalse($last);
        self::assertSame([RoleConversations::METHOD, ModelRole::STRONG, self::B, 'роль strong: ' . self::A . ' → ' . self::B], [$last->method, $last->role, $last->model, $last->reason]);
        $note = \OpenCCK\App\Agent\Model\ModelChangeNote::text(self::A, self::B, sprintf(\Mercurius\I18n\t('agent.model_change.role'), ModelRole::STRONG));
        self::assertStringContainsString($note, self::requestText($stack->llm->requests[1]));
        self::assertStringNotContainsString($note, self::requestText($stack->llm->requests[0]));
    }

    /** spec: brief/models.md#модель-чата — the chosen model leads the conversations of its chat */
    public function testAChatWithAChosenModelOpensOnItAndAnOpenConversationMovesAtItsNextRun(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('привет'), ScriptedLlm::text('дальше'), ScriptedLlm::text('ещё')]));
        $chosen = null;
        $asked = [];
        $stack->scheduler->useChatModel(static function (string $messenger, string $chat, string $thread) use (&$chosen, &$asked): ?string {
            $asked[] = [$messenger, $chat, $thread];
            return $chosen;
        });

        $stack->say('привет');
        $stack->scheduler->awaitIdle();
        $default = $stack->llm->requests[0]->model;
        self::assertNotSame(self::B, $default);
        $id = $stack->conversations->openId($asked[0][0], $asked[0][1], $asked[0][2]);
        self::assertNotNull($id, 'the choice is asked by the place of the conversation');

        $chosen = self::B;
        $stack->say('как дела');
        $stack->scheduler->awaitIdle();
        self::assertSame(self::B, $stack->llm->requests[1]->model);
        self::assertSame(self::B, $stack->conversations->meta($id)?->model, 'the conversation is of the chosen model now');
        $note = \OpenCCK\App\Agent\Model\ModelChangeNote::text($default, self::B, \Mercurius\I18n\t('agent.model_change.chat'));
        self::assertStringContainsString($note, self::requestText($stack->llm->requests[1]));

        $stack->say('ещё');
        $stack->scheduler->awaitIdle();
        self::assertSame(self::B, $stack->llm->requests[2]->model);
        self::assertSame(1, substr_count(self::requestText($stack->llm->requests[2]), $note), 'one change — one note');
    }

    /** spec: brief/models.md#усилие-чата — the effort chosen for a chat is the effort its runs ask the model with */
    public function testTheRunsOfAChatWithAChosenEffortGoWithIt(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('привет'), ScriptedLlm::text('дальше')]));
        $overrides = new \OpenCCK\Test\Support\InMemoryReasoningEffortRepository();
        $stack->loop->useEfforts(new \OpenCCK\App\Agent\Model\ReasoningEfforts(static fn(string $key): ?string => $key === 'LLM_REASONING_EFFORT' ? 'low' : null, $overrides));
        $chosen = null;
        $stack->scheduler->useChatEffort(static function () use (&$chosen): ?string {
            return $chosen;
        });

        $stack->say('привет');
        $stack->scheduler->awaitIdle();
        $chosen = 'xhigh';
        $stack->say('подумай получше');
        $stack->scheduler->awaitIdle();

        self::assertSame(['low', 'xhigh'], [$stack->llm->requests[0]->reasoningEffort, $stack->llm->requests[1]->reasoningEffort]);
    }

    public function testANewConversationOfAChatWithAChosenModelIsNotRouted(): void {
        // the classifier would send this request to the strong role: a chosen model is taken as it is
        $classifier = new RequestClassifier(new ScriptedLlm(), fn(): string => (string) $this->roles->model(ModelRole::CHEAP), new NullLogger());
        $router = new ModelRouter($classifier, $this->roles, $this->stores, $this->stores, 131072, new NullLogger());
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('план')]), router: $router);
        $stack->scheduler->useChatModel(static fn(): string => self::B);
        $decisions = count($this->stores->decisions);

        $stack->say('Спроектируй архитектуру сервиса уведомлений');
        $stack->scheduler->awaitIdle();

        self::assertSame(self::B, $stack->llm->requests[0]->model);
        self::assertCount($decisions, $this->stores->decisions, 'no routing: the model was chosen by the owner');
    }

    public function testAChangeOfARoleDoesNotMoveAConversationOfAChatWithAChosenModel(): void {
        $kept = $this->open('1', self::A, ModelRole::STRONG);
        $moved = $this->open('2', self::A, ModelRole::STRONG);
        $roles = new ModelRoles($this->stores, $this->stores, conversations: new RoleConversations($this->conversations, $this->stores, new NullLogger(), chosen: static fn(int $id): bool => $id === $kept));

        $change = $roles->set(ModelRole::STRONG, self::B, 'другая сильная модель', $this->agentOwner, false);

        self::assertSame(1, $change->moved);
        self::assertSame(self::A, $this->conversations->meta($kept)?->model, 'the owner chose its model: the role is not asked');
        self::assertSame(self::B, $this->conversations->meta($moved)?->model);
    }

    public function testOnlyTheConversationsOfTheChangedRoleMoveWhenOneModelStandsInTwo(): void {
        $this->stores->set(ModelRole::MAIN, ModelRef::parse(self::A), 'одна модель на двух ролях', ModelRole::SET_BY_AGENT);
        $strong = $this->open('1', self::A, ModelRole::STRONG);
        $main = $this->open('2', self::A, ModelRole::MAIN);
        $unknown = $this->open('3', self::A, null);
        $closed = $this->open('4', self::A, ModelRole::STRONG);
        $this->conversations->close('telegram', '4');

        $change = $this->roles->set(ModelRole::STRONG, self::B, 'владелец попросил убрать дорогую модель', $this->agentOwner, false);

        self::assertSame(1, $change->moved);
        self::assertSame(self::B, $this->conversations->meta($strong)?->model);
        self::assertSame(self::A, $this->conversations->meta($main)?->model, 'main keeps the model it stood on');
        self::assertSame(self::A, $this->conversations->meta($unknown)?->model, 'no record and the model in two roles: not moved');
        self::assertSame(self::A, $this->conversations->meta($closed)?->model, 'a closed conversation is not touched');
    }

    public function testAConversationWithNoRecordMovesWhenTheOldModelStoodInThisRoleOnly(): void {
        $unknown = $this->open('5', 'x/a', null);

        $this->roles->set(ModelRole::STRONG, self::B, 'владелец попросил убрать дорогую модель', $this->agentOwner, false);

        self::assertSame(self::B, $this->conversations->meta($unknown)?->model, 'a model stored without its provider is the same model');
    }

    public function testARunAlreadyGoingKeepsItsModel(): void {
        $id = $this->open('6', self::A, ModelRole::STRONG);
        $runs = new \OpenCCK\Test\Support\InMemoryRunRepository();
        $run = $runs->start($id, 1, self::A, new RunLimits(30, 100_000, 900, 120));
        self::assertNotNull($run);

        $this->roles->set(ModelRole::STRONG, self::B, 'владелец попросил убрать дорогую модель', $this->agentOwner, false);

        self::assertSame(self::A, $runs->find($run->id)?->model, 'the run keeps the model it started with');
        self::assertSame(self::B, $this->conversations->meta($id)?->model, 'the next run takes the new one');
    }

    public function testARefusedChangeMovesNothing(): void {
        $id = $this->open('7', self::A, ModelRole::STRONG);
        $this->stores->set(ModelRole::STRONG, ModelRef::parse(self::A), 'зафиксировал владелец', ModelRole::SET_BY_OWNER);
        $before = count($this->stores->decisions);

        foreach ([
            fn(): mixed => $this->roles->set(ModelRole::STRONG, self::B, 'агент хочет дешевле на тех же задачах', $this->agent, false),
            fn(): mixed => $this->roles->set(ModelRole::STRONG, 'openrouter:x/nowhere', 'владелец хочет новую модель', $this->agentOwner, false),
        ] as $refused) {
            try {
                $refused();
                self::fail('the change went through');
            } catch (DomainException) {
            }
        }

        self::assertSame(self::A, $this->conversations->meta($id)?->model);
        self::assertCount($before, $this->stores->decisions, 'no move recorded');
    }
}
