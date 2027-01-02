<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool\Self;

use Amp\NullCancellation;
use OpenCCK\App\Agent\Model\ChatModels;
use OpenCCK\App\Agent\Model\ModelLists;
use OpenCCK\App\Agent\Tool\Self\ChatModelTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Service\ChatChoices;
use OpenCCK\App\Service\PolicyService;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Permission;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemoryChatEffortRepository;
use OpenCCK\Test\Support\InMemoryChatModelRepository;
use OpenCCK\Test\Support\InMemoryConversationRepository;
use PHPUnit\Framework\TestCase;

use function Mercurius\I18n\t;

/**
 * spec: brief/models.md#команды-model-и-effort — the agent chooses the model and the effort of the chat when asked
 */
final class ChatModelToolTest extends TestCase {
    private const MAIN = 'openrouter:acme/main';
    private const STRONG = 'openrouter:acme/strong';

    private InMemoryChatModelRepository $models;
    private InMemoryChatEffortRepository $efforts;
    private InMemoryConversationRepository $conversations;
    private ChatModelTool $tool;

    protected function setUp(): void {
        $this->models = new InMemoryChatModelRepository();
        $this->efforts = new InMemoryChatEffortRepository();
        $this->conversations = new InMemoryConversationRepository();
        $lists = new ModelLists(['main' => [ModelRef::parse(self::MAIN)], 'strong' => [ModelRef::parse(self::STRONG)]]);
        $main = static fn(): string => self::MAIN;
        $this->tool = new ChatModelTool(new ChatChoices(new ChatModels($this->models, $lists, $this->conversations, $main), $this->efforts, $main), $this->conversations);
    }

    protected function tearDown(): void {
        Role::reset();
    }

    private function context(Member $member, string $thread = ''): ToolContext {
        return new ToolContext(1, $this->conversations->openConversation($member->id, 'telegram', '-10042', $thread), $member, new NullCancellation());
    }

    public function testTheAgentShowsAndChoosesTheModelAndTheEffortOfThisChat(): void {
        $context = $this->context(new Member(1, MemberType::Human, Role::admin(), 'Owner'), '7');

        self::assertSame(DangerClass::Read, $this->tool->danger(['action' => 'show']));
        self::assertSame(DangerClass::Write, $this->tool->danger(['action' => 'set', 'model' => 'auto']));
        $shown = $this->tool->execute(['action' => 'show'], $context);
        self::assertStringContainsString(sprintf(t('chat_choice.model.auto'), self::MAIN), $shown->content);
        self::assertStringContainsString(self::STRONG . ' (strong)', $shown->content);

        $set = $this->tool->execute(['action' => 'set', 'model' => 'strong', 'effort' => 'high'], $context);
        self::assertFalse($set->isError, $set->content);
        self::assertSame([self::STRONG, 'high'], [$this->models->find('telegram', '-10042', '7'), $this->efforts->find('telegram', '-10042', '7')], 'of the place of this conversation');
        self::assertStringContainsString(sprintf(t('chat_choice.effort.chosen'), 'high'), $set->content);

        $back = $this->tool->execute(['action' => 'set', 'model' => 'auto', 'effort' => 'auto'], $context);
        self::assertFalse($back->isError, $back->content);
        self::assertSame([null, null], [$this->models->find('telegram', '-10042', '7'), $this->efforts->find('telegram', '-10042', '7')]);
    }

    /** spec: brief/agent-loop.md#сдвиг-точки-агентом */
    public function testTheCompactionPointIsSetForAPersonAndMovedByTheAgent(): void {
        $points = new \OpenCCK\Test\Support\InMemoryChatCompactionPointRepository();
        $limits = new \OpenCCK\Test\Support\InMemoryContextLimitRepository();
        $nowhere = static fn(\OpenCCK\Domain\Agent\ConversationMeta $m): ?int => null;
        $report = new \OpenCCK\App\Agent\Context\PointReport(
            new \OpenCCK\App\Agent\Context\ContextPoints(new \OpenCCK\App\Agent\Context\ContextLimits($limits, $this->conversations, $nowhere, static fn(): array => [null, null]), $limits, $this->conversations, $nowhere, static fn(): array => [null, null], $points),
            static fn(int $c): string => 'a/big', static fn(string $m): int => 131_072, static fn(string $m): int => 1_000_000, static fn(string $m): bool => true, static fn(int $c): ?array => null,
        );
        $main = static fn(): string => self::MAIN;
        $tool = new ChatModelTool(new ChatChoices(new ChatModels($this->models, new ModelLists([]), $this->conversations, $main), $this->efforts, $main), $this->conversations, new \OpenCCK\App\Agent\Context\ChatCompactionPoints($points, $report));
        $agentOwner = $this->context(new Member(1, MemberType::Human, Role::admin(), 'Owner'));
        $move = ['action' => 'adjust', 'percent' => 60, 'reason' => 'большая работа с файлами'];
        self::assertSame(DangerClass::Write, $tool->danger($move));

        self::assertTrue($tool->execute($move, $agentOwner)->isError, 'auto does not hold');
        self::assertStringContainsString('400 000', $tool->execute(['action' => 'set', 'compaction' => 'auto'], $agentOwner)->content);
        self::assertTrue($tool->execute(['reason' => 'так'] + $move, $agentOwner)->isError, 'a reason is a phrase');
        self::assertStringContainsString('600 000', $tool->execute($move, $agentOwner)->content);
        self::assertTrue($tool->execute(['percent' => 50] + $move, $agentOwner)->isError, 'once a run');
        $tool->execute(['action' => 'set', 'compaction' => '40%'], $agentOwner);
        self::assertTrue($tool->execute($move, $agentOwner)->isError, 'a person set it');
        self::assertTrue($tool->execute(['action' => 'set', 'compaction' => 'много'], $agentOwner)->isError);
    }

    public function testAModelOutsideTheListsAndASetOfNothingAreErrors(): void {
        $context = $this->context(new Member(1, MemberType::Human, Role::admin(), 'Owner'));

        $unknown = $this->tool->execute(['action' => 'set', 'model' => 'nothing-like-it'], $context);
        self::assertTrue($unknown->isError);
        self::assertStringContainsString(self::STRONG, $unknown->content, 'the answer names what can be chosen');
        self::assertTrue($this->tool->execute(['action' => 'set'], $context)->isError);
        self::assertNull($this->models->find('telegram', '-10042'));
    }

    public function testWithoutThePermissionModelsTheToolChangesNothingAndIsNotGiven(): void {
        $plain = new Member(3, MemberType::Human, Role::define('plain', '', 30, [Permission::Tools]), 'Plain');

        $refused = $this->tool->execute(['action' => 'set', 'model' => self::STRONG], $this->context($plain));

        self::assertTrue($refused->isError);
        self::assertSame(t('chat_choice.no_right'), $refused->content);
        self::assertNull($this->models->find('telegram', '-10042'));
        self::assertSame(Permission::Models, PolicyService::permissionOf(ChatModelTool::NAME), 'the tool comes with the permission');
    }
}
