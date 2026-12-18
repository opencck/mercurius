<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use DomainException;
use OpenCCK\App\Agent\Model\ChatModels;
use OpenCCK\App\Agent\Model\ModelLists;
use OpenCCK\App\Service\ChatChoices;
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
 * spec: brief/models.md#команды-model-и-effort — the model and the effort of a chat are chosen by a command in any
 *       messenger, by who has the permission models
 */
final class ChatChoicesTest extends TestCase {
    private const MAIN = 'openrouter:acme/main';
    private const STRONG = 'openrouter:acme/strong';
    private const FLASH = 'gemini:flash-lite';

    private InMemoryChatModelRepository $models;
    private InMemoryChatEffortRepository $efforts;
    private ChatChoices $choices;
    private Member $agentOwner;
    private Member $chooser;
    private Member $plain;

    protected function setUp(): void {
        $this->models = new InMemoryChatModelRepository();
        $this->efforts = new InMemoryChatEffortRepository();
        $lists = new ModelLists([
            'cheap' => [ModelRef::parse(self::FLASH)],
            'main' => [ModelRef::parse(self::MAIN)],
            'strong' => [ModelRef::parse(self::STRONG)],
        ]);
        $main = static fn(): string => self::MAIN;
        $this->choices = new ChatChoices(new ChatModels($this->models, $lists, new InMemoryConversationRepository(), $main), $this->efforts, $main);
        $this->agentOwner = new Member(1, MemberType::Human, Role::admin(), 'Owner');
        $this->chooser = new Member(2, MemberType::Human, Role::define('chooser', '', 25, [Permission::Models]), 'Chooser');
        $this->plain = new Member(3, MemberType::Human, Role::define('plain', '', 30, [Permission::Tools]), 'Plain');
    }

    protected function tearDown(): void {
        Role::reset();
    }

    public function testThePermissionModelsOrTheAgentOwnerMayChoose(): void {
        self::assertTrue(ChatChoices::may($this->agentOwner), 'the permission owner gives every permission');
        self::assertTrue(ChatChoices::may($this->chooser));
        self::assertFalse(ChatChoices::may($this->plain));
    }

    public function testModelWithoutAnArgumentTellsTheModelNowAndWhatCanBeChosen(): void {
        $text = $this->choices->modelCommand($this->chooser, 'telegram', '42', '', '');

        self::assertStringContainsString(sprintf(t('chat_choice.model.auto'), self::MAIN), $text);
        self::assertStringContainsString(self::STRONG . ' (strong)', $text);
        self::assertStringContainsString(t('chat_choice.model.hint'), $text);
    }

    public function testModelIsChosenByItsNameOrAPartOfItAndAutoTakesItAway(): void {
        self::assertSame(sprintf(t('chat_choice.model.saved'), self::STRONG), $this->choices->modelCommand($this->chooser, 'telegram', '42', '', ' ' . self::STRONG));
        self::assertSame(self::STRONG, $this->models->find('telegram', '42'));

        self::assertSame(sprintf(t('chat_choice.model.saved'), self::FLASH), $this->choices->modelCommand($this->chooser, 'telegram', '42', '', 'Flash-Lite'), 'a part of the name that fits one model');
        self::assertStringContainsString(sprintf(t('chat_choice.model.chosen'), self::FLASH), $this->choices->modelCommand($this->chooser, 'telegram', '42', '', ''));

        self::assertSame(t('chat_choice.model.auto_saved'), $this->choices->modelCommand($this->chooser, 'telegram', '42', '', 'auto'));
        self::assertNull($this->models->find('telegram', '42'));
    }

    public function testAnUnknownOrAmbiguousModelIsRefusedWithAReason(): void {
        self::assertSame(t('model.chat.not_available'), $this->choices->modelCommand($this->chooser, 'telegram', '42', '', 'nothing-like-it'));
        self::assertSame(sprintf(t('chat_choice.model.ambiguous'), 'acme', self::MAIN . ', ' . self::STRONG), $this->choices->modelCommand($this->chooser, 'telegram', '42', '', 'acme'));
        self::assertNull($this->models->find('telegram', '42'));
    }

    public function testWithoutThePermissionNothingIsChosen(): void {
        self::assertSame(t('chat_choice.no_right'), $this->choices->modelCommand($this->plain, 'telegram', '42', '', self::STRONG));
        self::assertSame(t('chat_choice.no_right'), $this->choices->effortCommand($this->plain, 'telegram', '42', '', 'high'));
        self::assertSame(t('chat_choice.no_right'), $this->choices->modelCommand($this->plain, 'telegram', '42', '', ''));
        self::assertNull($this->models->find('telegram', '42'));
        self::assertNull($this->efforts->find('telegram', '42'));

        $this->expectException(DomainException::class);
        $this->choices->chooseEffort($this->plain, 'telegram', '42', '', 'high');
    }

    public function testEffortOfTheChatIsALevelOrAuto(): void {
        self::assertSame(sprintf(t('chat_choice.effort.saved'), 'high'), $this->choices->effortCommand($this->chooser, 'telegram', '42', '7', ' HIGH '));
        self::assertSame('high', $this->choices->effort('telegram', '42', '7'));
        self::assertNull($this->choices->effort('telegram', '42'), 'the choice is of one thread');

        self::assertStringContainsString(sprintf(t('chat_choice.effort.chosen'), 'high'), (string) $this->choices->effortCommand($this->chooser, 'telegram', '42', '7', ''));

        self::assertSame(t('chat_choice.effort.auto_saved'), $this->choices->effortCommand($this->chooser, 'telegram', '42', '7', 'auto'));
        self::assertNull($this->choices->effort('telegram', '42', '7'));
        self::assertStringContainsString(t('chat_choice.effort.auto'), (string) $this->choices->effortCommand($this->chooser, 'telegram', '42', '7', ''));
    }

    /** spec: brief/models.md#модель-чата-по-категориям — /model <category> <model|auto> */
    public function testModelOfAnotherCategoryByTheCommand(): void {
        $lists = new ModelLists(['main' => [ModelRef::parse(self::MAIN)]]);
        $main = static fn(): string => self::MAIN;
        $chatModels = new ChatModels($this->models, $lists, new InMemoryConversationRepository(), $main);
        $chatModels->useCategories(static fn(string $category): array => $category === 'image' ? ['openrouter:acme/painter', 'openai:gpt-image'] : []);
        $choices = new ChatChoices($chatModels, $this->efforts, $main);

        self::assertSame(sprintf(t('chat_choice.category.saved'), 'image', 'openai:gpt-image'), $choices->modelCommand($this->chooser, 'telegram', '42', '', 'image gpt-image'));
        self::assertSame('openai:gpt-image', $this->models->find('telegram', '42', '', 'image'));
        self::assertNull($this->models->find('telegram', '42'), 'the text model stays as it was');
        $now = $choices->modelCommand($this->chooser, 'telegram', '42', '', '');
        self::assertStringContainsString(sprintf(t('chat_choice.category.line'), 'image', 'openai:gpt-image', 'openrouter:acme/painter, openai:gpt-image'), $now);
        self::assertSame(sprintf(t('chat_choice.category.auto_saved'), 'image'), $choices->modelCommand($this->chooser, 'telegram', '42', '', 'image auto'));
        self::assertNull($this->models->find('telegram', '42', '', 'image'));
        self::assertSame(sprintf(t('chat_choice.model.saved'), self::MAIN), $choices->modelCommand($this->chooser, 'telegram', '42', '', 'text main'), 'text names the text model');
        self::assertSame(t('chat_choice.no_right'), $choices->modelCommand($this->plain, 'telegram', '42', '', 'image painter'));
        self::assertNull($this->models->find('telegram', '42', '', 'image'));
    }

    public function testTheCommandsAreTypedInAChatOfAMessenger(): void {
        $stack = new \OpenCCK\Test\Support\AgentStack(new \OpenCCK\Test\Support\ScriptedLlm());
        $projects = new \OpenCCK\Test\Support\InMemoryProjectRepository();
        $places = new \OpenCCK\App\Service\ConversationContexts($stack->conversations, $projects);
        $store = new \OpenCCK\Test\Support\InMemoryReasoningEffortRepository();
        $stack->chat->useEffort(new \OpenCCK\App\Service\EffortCommands(new \OpenCCK\App\Agent\Model\ReasoningEfforts(static fn(string $key): ?string => null, $store), $store, $places), $stack->conversations);
        $stack->chat->useChatChoices($this->choices);
        $stack->members->ensureAgentOwner('telegram', '42', 'Owner');

        $stack->say('/model strong');
        $stack->say('/effort max');
        $stack->say('/effort');
        $stack->say('/effort main high');

        $sent = $stack->messenger->texts('send');
        self::assertSame(self::STRONG, $this->models->find('telegram', '42'));
        self::assertSame('max', $this->efforts->find('telegram', '42'));
        self::assertSame(sprintf(t('chat_choice.model.saved'), self::STRONG), $sent[0] ?? null);
        self::assertSame(sprintf(t('chat_choice.effort.saved'), 'max'), $sent[1] ?? null);
        self::assertStringContainsString(sprintf(t('chat_choice.effort.chosen'), 'max'), $sent[2] ?? '');
        self::assertStringContainsString(t('effort.hint'), $sent[2] ?? '', 'the agent owner sees the effort of the roles below');
        self::assertStringContainsString(sprintf(t('effort.saved'), 'main'), $sent[3] ?? '', 'the effort of a role in the context is still set');
        self::assertSame('max', $this->efforts->find('telegram', '42'));
    }

    public function testEffortOfARoleIsNotTheEffortOfTheChat(): void {
        self::assertNull($this->choices->effortCommand($this->agentOwner, 'telegram', '42', '', 'main high'), 'the effort of a role in the context is another command');
        self::assertNull($this->choices->effortCommand($this->agentOwner, 'telegram', '42', '', 'main reset'));
        self::assertSame(sprintf(t('chat_choice.effort.bad'), 'none, minimal, low, medium, high, xhigh, max'), $this->choices->effortCommand($this->agentOwner, 'telegram', '42', '', 'enormous'));
    }
}
