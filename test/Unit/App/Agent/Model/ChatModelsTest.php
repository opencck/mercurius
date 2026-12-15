<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Model;

use DomainException;
use OpenCCK\App\Agent\Model\ChatModels;
use OpenCCK\App\Agent\Model\ModelLists;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemoryChatModelRepository;
use OpenCCK\Test\Support\InMemoryConversationRepository;
use OpenCCK\Test\Support\InMemoryTranscriptRepository;
use PHPUnit\Framework\TestCase;

use function Mercurius\I18n\t;

/**
 * spec: brief/models.md#модель-чата — an owner of the agent picks the model of a chat out of the lists, or leaves the
 *       choice to the roles
 */
final class ChatModelsTest extends TestCase {
    private const MAIN = 'openrouter:acme/main';
    private const STRONG = 'openrouter:acme/strong';
    private const CHEAP = 'gemini:flash';
    private const MUTE = 'openrouter:acme/no-tools';

    private InMemoryChatModelRepository $store;
    private InMemoryConversationRepository $conversations;
    private InMemoryTranscriptRepository $transcript;
    private ModelLists $lists;
    private Member $agentOwner;

    protected function setUp(): void {
        $this->store = new InMemoryChatModelRepository();
        $this->conversations = new InMemoryConversationRepository();
        $this->transcript = new InMemoryTranscriptRepository();
        $this->lists = new ModelLists([
            'cheap' => [ModelRef::parse(self::CHEAP)],
            'main' => [ModelRef::parse(self::MAIN), ModelRef::parse(self::STRONG)],
            'strong' => [ModelRef::parse(self::STRONG), ModelRef::parse(self::MUTE)],
        ]);
        $this->agentOwner = new Member(1, MemberType::Human, Role::admin(), 'Owner');
    }

    private function models(): ChatModels {
        return new ChatModels(
            $this->store,
            $this->lists,
            $this->conversations,
            static fn(): string => self::MAIN,
            static fn(ModelRef $model): bool => (string) $model !== self::MUTE,
            $this->transcript,
        );
    }

    /** @return list<string> the notes written into a conversation */
    private function notes(int $conversation): array {
        $notes = [];
        foreach ($this->transcript->messages as $row) {
            if ($row['conversation'] === $conversation) {
                $notes[] = $row['message']->content;
            }
        }
        return $notes;
    }

    public function testTheModelsOfTheTextListsThatCanWorkAreOffered(): void {
        self::assertSame([
            ['model' => self::CHEAP, 'roles' => ['cheap']],
            ['model' => self::MAIN, 'roles' => ['main']],
            ['model' => self::STRONG, 'roles' => ['main', 'strong']],
        ], $this->models()->available(), 'each model once, with the roles it is listed for; one that calls no tools is left out');
    }

    public function testAChosenModelIsKeptForTheChatAndAutoTakesItAway(): void {
        $models = $this->models();
        self::assertNull($models->choice('websocket', 'c1'));

        self::assertSame(self::STRONG, $models->choose($this->agentOwner, 'websocket', 'c1', '', self::STRONG));
        self::assertSame(self::STRONG, $models->choice('websocket', 'c1'));
        self::assertNull($models->choice('websocket', 'c2'), 'the choice is of one chat');
        self::assertNull($models->choice('websocket', 'c1', 't'), 'and of one thread of it');

        self::assertNull($models->choose($this->agentOwner, 'websocket', 'c1', '', null));
        self::assertNull($models->choice('websocket', 'c1'));
    }

    public function testAModelOutsideTheListsOrOneThatCannotWorkIsRefused(): void {
        foreach (['openrouter:acme/other', self::MUTE, '', 'nonsense'] as $model) {
            try {
                $this->models()->choose($this->agentOwner, 'websocket', 'c1', '', $model);
                self::fail('refused: ' . $model);
            } catch (DomainException $e) {
                self::assertSame(t('model.chat.not_available'), $e->getMessage());
            }
        }
        self::assertSame([], $this->store->models);
    }

    public function testAChoiceThatLeftTheListsIsDropped(): void {
        $this->store->set('websocket', 'c1', '', 'openrouter:acme/gone', 1);

        self::assertNull($this->models()->choice('websocket', 'c1'));
        self::assertSame([], $this->store->models, 'the chat is back to the roles');
    }

    public function testBackToAutoMovesTheOpenConversationToTheMainModelWithANote(): void {
        $models = $this->models();
        $id = $this->conversations->openConversation(1, 'websocket', 'c1');
        $this->conversations->setMeta($id, 'prompt', self::STRONG);
        $models->choose($this->agentOwner, 'websocket', 'c1', '', self::STRONG);
        self::assertTrue($models->chosen($id));
        self::assertSame([], $this->notes($id), 'a choice alone writes nothing: the next run moves the conversation');

        $models->choose($this->agentOwner, 'websocket', 'c1', '', null);

        self::assertFalse($models->chosen($id));
        self::assertSame(self::MAIN, $this->conversations->meta($id)?->model);
        $notes = $this->notes($id);
        self::assertCount(1, $notes);
        self::assertStringContainsString(self::STRONG . ' → ' . self::MAIN, $notes[0]);
        self::assertStringContainsString(t('agent.model_change.chat_auto'), $notes[0]);
    }

    public function testAutoOverAutoTouchesNothing(): void {
        $id = $this->conversations->openConversation(1, 'websocket', 'c1');
        $this->conversations->setMeta($id, 'prompt', self::STRONG);

        $this->models()->choose($this->agentOwner, 'websocket', 'c1', '', null);

        self::assertSame(self::STRONG, $this->conversations->meta($id)?->model, 'the roles opened it on the strong model: no choice was taken away');
        self::assertSame([], $this->notes($id));
    }
}
