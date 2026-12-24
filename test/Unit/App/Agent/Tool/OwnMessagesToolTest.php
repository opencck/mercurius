<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use Mercurius\Messenger\ParseMode;
use OpenCCK\App\Agent\Tool\Messaging\OwnMessagesTool;
use OpenCCK\App\Agent\Tool\Messaging\Recipients;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Peer\PlaceFeedEntry;
use OpenCCK\Infrastructure\Repository\InMemoryPlaceFeedRepository;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryConversationRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;

/** spec: brief/channels.md#правка-и-удаление-своих-сообщений */
final class OwnMessagesToolTest extends AsyncTestCase {
    private FakeMessenger $messenger;
    private InMemoryConversationRepository $conversations;
    private InMemoryMemberRepository $members;
    private InMemoryPlaceFeedRepository $feed;
    private Recipients $recipients;
    private OwnMessagesTool $tool;
    private Member $agentOwner;
    private Member $kostya;
    private int $topic;

    protected function setUp(): void {
        parent::setUp();
        $this->messenger = new FakeMessenger();
        $this->conversations = new InMemoryConversationRepository();
        $this->members = new InMemoryMemberRepository();
        $this->feed = new InMemoryPlaceFeedRepository();
        $this->agentOwner = $this->members->ensureAgentOwner('telegram', '42', 'Сергей');
        $visitor = $this->members->createVisitor('telegram', '55', 'Konstantin');
        $this->kostya = $this->members->decideVisitor($visitor->id, Role::user(), MemberStatus::Active) ?? $visitor;
        $this->topic = $this->conversations->openConversation($this->agentOwner->id, 'telegram', '-100500', '119');
        $this->recipients = new Recipients($this->members, 'telegram');
        $this->recipients->usePlaces(static fn(): array => [
            ['chat' => '-100500', 'thread' => '119', 'label' => 'Проекты / Логи', 'names' => ['Логи']],
            ['chat' => '-100500', 'thread' => '7', 'label' => 'Проекты / Другое', 'names' => ['Другое']],
        ]);
        $this->tool = new OwnMessagesTool($this->messenger, $this->conversations, $this->recipients, $this->feed);
        $this->said('1', 'Лог 24 декабря');
        $this->said('2', 'слова человека', PlaceFeedEntry::PERSON);
        $this->said('3', 'карточка', fixed: true);
        $this->said('4', 'сказано из приложения', userId: 'ws:p9');
        $this->said('5', 'другая тема', thread: '7');
    }

    private function said(string $id, string $text, string $author = PlaceFeedEntry::BOT, bool $fixed = false, string $userId = '', string $thread = '119'): void {
        $this->feed->put(new PlaceFeedEntry(0, 'telegram', '-100500', $thread, $id, $author, '', $text, null, [], new DateTimeImmutable('2026-12-24 10:0' . $id . ' UTC'), $userId, $fixed));
    }

    /**
     * As the loop does it: the call is completed from the conversation, then runs.
     *
     * @param array<string, mixed> $args
     */
    private function call(array $args, ?Member $member = null): ToolResult|string {
        $member ??= $this->agentOwner;
        $prepared = $this->tool->prepareIn($args, $member, $this->topic, new NullCancellation());
        return is_string($prepared) ? $prepared : $this->tool->execute($prepared, new ToolContext(1, $this->topic, $member, new NullCancellation()));
    }

    /** @param array<string, mixed> $args */
    private function done(array $args): string {
        $result = $this->call($args);
        self::assertInstanceOf(ToolResult::class, $result, is_string($result) ? $result : '');
        self::assertFalse($result->isError, $result->content);
        return $result->content;
    }

    public function testTheListShowsOnlyWhatTheAgentMayChangeHere(): void {
        $list = $this->done(['action' => 'list']);

        self::assertStringContainsString('#1', $list);
        self::assertStringContainsString('Лог 24 декабря', $list);
        foreach (['слова человека', 'карточка', 'сказано из приложения', 'другая тема'] as $other) {
            self::assertStringNotContainsString($other, $list);
        }
        $this->said('7', str_repeat('слово ', 200) . 'конец');
        self::assertStringNotContainsString('конец', $this->done(['action' => 'list']));
        self::assertStringContainsString('конец', $this->done(['action' => 'list', 'message_id' => '7']), 'one message is read whole before it is edited');
        self::assertIsString($this->call(['action' => 'edit', 'message_id' => '2', 'text' => 'x']));
        self::assertSame(DangerClass::Read, $this->tool->danger(['action' => 'list']));
        self::assertTrue($this->tool->readsOutside(['action' => 'list']));
    }

    public function testAnOwnMessageIsEditedAndDeleted(): void {
        $this->done(['action' => 'edit', 'message_id' => '1', 'text' => '**Новый** заголовок']);
        self::assertSame([['edit', '**Новый** заголовок', ParseMode::Markdown]], $this->messenger->modes);

        $this->done(['action' => 'delete', 'message_id' => '#1']);
        self::assertSame([['-100500', '1']], $this->messenger->deleted);
    }

    public function testAChangeWaitsForTheCardThatShowsWhatIsChangedAndWhere(): void {
        $args = $this->tool->prepareIn(['action' => 'edit', 'message_id' => '1', 'text' => 'Новое'], $this->agentOwner, $this->topic, new NullCancellation());
        self::assertIsArray($args);

        self::assertSame(DangerClass::Irreversible, $this->tool->danger($args));
        self::assertSame('message:edit:-100500:119', $this->tool->grantKey($args));
        $card = $this->tool->describe($args);
        foreach (['Проекты / Логи', 'Лог 24 декабря', 'Новое'] as $shown) {
            self::assertStringContainsString($shown, $card);
        }
        self::assertSame('message:delete:-100500:119', $this->tool->grantKey(['action' => 'delete'] + $args), 'a grant to edit does not delete');
        self::assertNull($this->tool->grantKey(['action' => 'edit', 'message_id' => '1']), 'no place, no grant');
    }

    /** @dataProvider foreign */
    public function testNothingElseIsTouched(string $id): void {
        foreach (['edit', 'delete'] as $action) {
            self::assertIsString($this->call(['action' => $action, 'message_id' => $id, 'text' => 'x']));
        }
        self::assertSame([], $this->messenger->deleted);
        self::assertSame([], $this->messenger->modes);
    }

    /** @return array<string, array{string}> */
    public static function foreign(): array {
        return ['of a person' => ['2'], 'a card' => ['3'], 'said for a member' => ['4'], 'of another topic' => ['5'], 'unknown' => ['77'], 'none' => ['']];
    }

    public function testAnotherPlaceIsForTheAgentOwnerOnly(): void {
        self::assertStringContainsString('другая тема', $this->done(['action' => 'list', 'place' => 'Другое']));
        $this->done(['action' => 'delete', 'message_id' => '5', 'place' => 'Другое']);
        self::assertSame([['-100500', '5']], $this->messenger->deleted);

        self::assertIsString($this->call(['action' => 'list', 'place' => 'Другое'], $this->kostya));
        self::assertIsString($this->call(['action' => 'list', 'place' => 'Нет такого']));
        self::assertInstanceOf(ToolResult::class, $this->call(['action' => 'list'], $this->kostya), 'here is for whoever talks here');
    }

    /** @return array<string, mixed> the call as the card shows it */
    private function pinned(string $action, string $id, string $text = 'Новое'): array {
        $args = $this->tool->prepareIn(['action' => $action, 'message_id' => $id, 'text' => $text], $this->agentOwner, $this->topic, new NullCancellation());
        self::assertIsArray($args);
        return $args;
    }

    /** @param array<string, mixed> $args */
    private function execute(array $args, ?Member $member = null): ToolResult {
        return $this->tool->execute($args, new ToolContext(1, $this->topic, $member ?? $this->agentOwner, new NullCancellation()));
    }

    public function testAMessageChangedAfterTheCardIsNotTouched(): void {
        $args = $this->pinned('delete', '1');
        $this->feed->edit('telegram', '-100500', '1', 'уже другое');

        self::assertTrue($this->execute($args)->isError);
        self::assertSame([], $this->messenger->deleted);
    }

    public function testPinnedFieldsOfTheModelAreNotTaken(): void {
        $args = $this->tool->prepareIn(['action' => 'delete', 'message_id' => '1', 'chat' => '-100500', 'thread' => '7', 'was' => 'x', 'where' => 'x'], $this->agentOwner, $this->topic, new NullCancellation());
        self::assertIsArray($args);
        self::assertSame(['119', 'Лог 24 декабря', 'Проекты / Логи'], [$args['thread'], $args['was'], $args['where']]);

        self::assertTrue($this->execute(['action' => 'delete', 'message_id' => '1'])->isError, 'a call without a place does nothing');
        $other = ['chat' => '-100500', 'thread' => '7', 'message_id' => '5', 'was' => 'другая тема'] + $this->pinned('delete', '1');
        self::assertTrue($this->execute($other, $this->kostya)->isError, 'another place is checked again when the call runs');
        self::assertSame([], $this->messenger->deleted);
    }

    public function testASecretIsRefused(): void {
        self::assertIsString($this->call(['action' => 'edit', 'message_id' => '1', 'text' => 'ключ sk-ant-api03-' . str_repeat('a', 90)]));
    }

    public function testTheHeaderOfARequestStaysForEveryoneButTheAgentOwner(): void {
        $this->said('6', "✉️ По просьбе Кости:\n\nпривет");
        $this->call(['action' => 'edit', 'message_id' => '6', 'text' => 'пока'], $this->kostya);
        $this->said('6', "✉️ По просьбе Кости:\n\nпривет");
        $this->call(['action' => 'edit', 'message_id' => '6', 'text' => 'пока']);

        self::assertSame(["✉️ По просьбе Кости:\n\nпока", 'пока'], $this->messenger->texts('edit'));
    }

    public function testALongMessageGoesWithAllItsPartsAndIsNotEdited(): void {
        $this->feed->put(new PlaceFeedEntry(0, 'telegram', '-100500', '119', '10', PlaceFeedEntry::BOT, '', 'длинное', null, [], new DateTimeImmutable('2026-12-24'), parts: ['11', '12']));
        $this->feed->put(new PlaceFeedEntry(0, 'telegram', '-100500', '119', '20', PlaceFeedEntry::BOT, '', str_repeat('я', PlaceFeedEntry::TEXT_MAX), null, [], new DateTimeImmutable('2026-12-24')));

        self::assertIsString($this->call(['action' => 'edit', 'message_id' => '10', 'text' => 'x']));
        $this->done(['action' => 'delete', 'message_id' => '10']);
        self::assertSame(['12', '11', '10'], array_column($this->messenger->deleted, 1));
        self::assertIsString($this->call(['action' => 'delete', 'message_id' => '20']), 'whether it has more parts is not known');
    }

    public function testATextOverTheLimitIsRefusedNotCut(): void {
        self::assertIsString($this->call(['action' => 'edit', 'message_id' => '1', 'text' => str_repeat('😀', 2100)]));
        self::assertSame([], $this->messenger->modes);
    }

    public function testAnAgentOfTheNetworkDoesNotReadOrChangeThem(): void {
        $peer = $this->members->createAgent('Сосед', Role::user());

        self::assertIsString($this->call(['action' => 'list'], $peer));
        self::assertIsString($this->call(['action' => 'delete', 'message_id' => '1'], $peer));
    }

    public function testARefusalOfTheMessengerIsAnError(): void {
        $this->messenger->deleteFails = true;
        $result = $this->call(['action' => 'delete', 'message_id' => '1']);
        self::assertInstanceOf(ToolResult::class, $result);
        self::assertTrue($result->isError);
        self::assertIsString($this->call(['action' => 'edit', 'message_id' => '1', 'text' => ' ']), 'an empty text is no edit');
    }
}
