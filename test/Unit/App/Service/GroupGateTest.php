<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\IncomingMembership;
use Mercurius\Messenger\IncomingMessage;
use OpenCCK\App\Service\GroupGate;
use OpenCCK\Domain\Group\Group;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryGroupRepository;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

use function Amp\delay;

final class GroupGateTest extends AsyncTestCase {
    private const GROUP = '-100500';
    private const BOT = '700100200';

    private AgentStack $stack;
    private InMemoryGroupRepository $groups;
    private GroupGate $gate;
    private int $id = 100;

    private function stack(ScriptedLlm $llm, float $quiet = 0.0, ?string $botName = 'mrcuribot'): void {
        $this->stack = new AgentStack($llm, quietDebounce: $quiet);
        $this->stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->groups = new InMemoryGroupRepository();
        $this->gate = new GroupGate($this->groups, $this->stack->members, $this->stack->messenger, '42', self::BOT, $botName, new NullLogger(), visitors: $this->stack->visitors);
        $this->stack->useGroups($this->gate);
    }

    /** @param array<array-key, mixed> $extra */
    private function say(string $text, string $userId = '42', array $extra = [], ?string $thread = null): void {
        $id = (string) ++$this->id;
        $this->stack->chat->handle(new IncomingMessage('telegram', self::GROUP, $userId, 'u' . $userId, 'User ' . $userId, $text, $id, null, false, new DateTimeImmutable(), $id, $thread, ...\OpenCCK\Test\Support\TelegramFields::of($extra + ['chat' => ['id' => (int) self::GROUP, 'title' => 'Дом', 'type' => 'supergroup']])));
        delay(0.02);
    }

    private function press(string $data): void {
        $this->gate->handleCallback(new IncomingCallback('telegram', 'cb' . ++$this->id, '42', '42', 'Owner', '7', $data, (string) $this->id));
    }

    private function membership(string $status, string $type = 'supergroup', string $old = 'left'): void {
        $this->gate->handleMembership(new IncomingMembership('telegram', self::GROUP, 'Дом', $type, '42', 'Owner', $status, $old, (string) ++$this->id));
    }

    /** @return list<string> */
    private function cards(): array {
        return array_values(array_filter($this->stack->messenger->texts('send'), static fn(string $t): bool => str_contains($t, 'Меня добавили в группу «Дом»')));
    }

    public function testTheCardComesWhenTheBotIsAddedAndARemovalAsksAgainNextTime(): void {
        $this->stack(new ScriptedLlm([]));

        $this->membership('member');
        $this->membership('administrator', old: 'member');
        self::assertCount(1, $this->cards(), 'the card comes at once, before anyone writes; one card');

        $this->press('gr:' . self::GROUP . ':m');
        $this->membership('kicked', old: 'member');
        self::assertSame(Group::PENDING, $this->groups->find('telegram', self::GROUP)?->status);
        self::assertContains('Меня убрали из группы «Дом».', $this->stack->messenger->texts('send'));

        $this->membership('member');
        self::assertCount(2, $this->cards(), 'added again — the owner decides again');
        $this->membership('member', 'private');
        self::assertCount(2, $this->cards(), 'a private chat is not a group');
    }

    public function testARefusedGroupIsLeftWhenTheBotIsAddedAgain(): void {
        $this->stack(new ScriptedLlm([]));
        $this->membership('member');
        $this->press('gr:' . self::GROUP . ':r');

        $this->membership('member');

        self::assertSame([self::GROUP, self::GROUP], $this->stack->messenger->left, 'left on the refusal and again when added back');
        self::assertCount(1, $this->cards());
    }

    public function testEachForumTopicHasItsOwnConversationButRepliesInAGroupDoNot(): void {
        $this->stack(new ScriptedLlm([ScriptedLlm::text('a'), ScriptedLlm::text('b'), ScriptedLlm::text('c'), ScriptedLlm::text('d')]));
        $this->say('первое');
        $this->press('gr:' . self::GROUP . ':m');

        $this->say('@mrcuribot в теме 12', thread: '12', extra: ['is_topic_message' => true]);
        $this->say('@mrcuribot в теме 13', thread: '13', extra: ['is_topic_message' => true]);
        $this->say('@mrcuribot ответом в обычной ветке', thread: '7');
        $this->say('@mrcuribot в General');

        $first = $this->stack->conversations->openConversation(1, 'telegram', self::GROUP, '12');
        $second = $this->stack->conversations->openConversation(1, 'telegram', self::GROUP, '13');
        $general = $this->stack->conversations->openConversation(1, 'telegram', self::GROUP);
        self::assertCount(3, array_unique([$first, $second, $general]), 'a topic is a conversation of its own');
        self::assertSame('12', $this->stack->conversations->meta($first)?->threadId);
        self::assertSame('', $this->stack->conversations->meta($general)?->threadId, 'a reply thread outside a forum is not a topic');
        self::assertCount(4, $this->stack->llm->requests);
    }

    public function testAForumIsRecognisedAndATopicSomeoneOpensBecomesAProject(): void {
        $this->stack(new ScriptedLlm([]));
        $projects = new \OpenCCK\Test\Support\InMemoryProjectRepository();
        $this->gate = new GroupGate($this->groups, $this->stack->members, $this->stack->messenger, '42', self::BOT, 'mrcuribot', new NullLogger(), new \OpenCCK\App\Service\ForumTopics($this->stack->messenger, $this->groups, $projects, new NullLogger()));
        $this->stack->useGroups($this->gate);
        $forum = ['chat' => ['id' => (int) self::GROUP, 'title' => 'Дом', 'type' => 'supergroup', 'is_forum' => true]];
        $this->say('первое', extra: $forum);
        $this->press('gr:' . self::GROUP . ':m');
        self::assertTrue($this->groups->find('telegram', self::GROUP)?->forum);

        $this->say('', thread: '88', extra: $forum + ['is_topic_message' => true, 'forum_topic_created' => ['name' => 'Ремонт', 'icon_color' => 0]]);

        self::assertSame('Ремонт', $projects->active('telegram', self::GROUP, '88')?->name);
        self::assertCount(0, $this->stack->llm->requests, 'opening a topic is not a question to the agent');
    }

    /**
     * Telegram sends a comment and what is forwarded with it as two messages: the forwarded one follows the words that
     * called the agent, so it is for the agent too. A forwarded message alone is as any message nobody addressed.
     *
     * spec: brief/channels.md#пересланные-сообщения
     */
    public function testAForwardThatFollowsWordsToTheAgentIsForTheAgent(): void {
        $this->stack(new ScriptedLlm([]));
        $this->groups->create('telegram', self::GROUP, 'Дом');
        $this->groups->decide('telegram', self::GROUP, Group::APPROVED, Group::MENTION);
        $this->stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $forward = ['forward_origin' => ['type' => 'user', 'date' => 1, 'sender_user' => ['id' => 5, 'first_name' => 'Пётр']]];
        $message = fn(string $text, string $user, array $extra = []): IncomingMessage => new IncomingMessage('telegram', self::GROUP, $user, 'u' . $user, 'User ' . $user, $text, (string) ++$this->id, null, false, new DateTimeImmutable(), (string) $this->id, null, ...\OpenCCK\Test\Support\TelegramFields::of($extra + ['chat' => ['id' => (int) self::GROUP, 'title' => 'Дом', 'type' => 'supergroup']]));

        self::assertNull($this->gate->route($message('счёт за свет 1200', '42', $forward)), 'nobody called the agent');
        self::assertNotNull($this->gate->route($message('@mrcuribot что скажешь?', '42')));
        $routed = $this->gate->route($message('счёт за свет 1200', '42', $forward));

        self::assertNotNull($routed);
        self::assertStringContainsString('оно переслано от Пётр', $routed[1]->text);
        self::assertStringEndsWith('счёт за свет 1200', $routed[1]->text);
        self::assertSame('', $routed[3], 'a forwarded text is not the words of the sender');
    }

    /** Telegram sends every file of an album as a message, the words with the mention are in one of them only. */
    public function testAnAlbumWithAMentionReachesTheAgentWhole(): void {
        // spec: brief/internet.md#несколько-файлов-сразу
        $this->stack(new ScriptedLlm([]));
        $this->groups->create('telegram', self::GROUP, 'Дом');
        $this->groups->decide('telegram', self::GROUP, Group::APPROVED, Group::MENTION);
        $handler = new class ($this->gate) implements \Mercurius\Messenger\MessageHandler {
            /** @var list<IncomingMessage|null> what the agent gets of each message */
            private array $routed = [];

            public function __construct(private readonly GroupGate $gate) {}

            public function handle(IncomingMessage $message): void {
                $this->routed[] = $this->gate->route($message)[1] ?? null;
            }

            /** @return list<IncomingMessage|null> */
            public function routed(): array {
                return $this->routed;
            }
        };
        $dispatcher = new \Mercurius\Messenger\ChatDispatcher($handler, filesDelay: 0.05);
        $parser = new \Mercurius\Messenger\Telegram\UpdateParser();
        foreach (['один', 'два', 'три'] as $i => $name) {
            $message = $parser->parse(['update_id' => 700 + $i, 'message' => [
                'message_id' => 70 + $i, 'date' => 1_763_280_000, 'media_group_id' => '9',
                'chat' => ['id' => (int) self::GROUP, 'title' => 'Дом', 'type' => 'supergroup'],
                'from' => ['id' => 42, 'is_bot' => false, 'first_name' => 'Анна'],
                'photo' => [['file_id' => $name, 'width' => 10, 'height' => 10]],
            ] + ($i === 1 ? ['caption' => '@mrcuribot сравни'] : [])]);
            self::assertNotNull($message);
            $dispatcher->dispatch($message);
        }
        \Amp\delay(0.15);
        $dispatcher->awaitIdle();

        $routed = $handler->routed();
        self::assertCount(1, $routed);
        $message = $routed[0] ?? null;
        self::assertNotNull($message);
        self::assertSame(['один', 'два', 'три'], array_map(static fn(\Mercurius\Messenger\Attachment $file): string => $file->fileId, $message->attachments));
        self::assertStringContainsString('сравни', $message->text);
    }

    public function testTheModeOfAnApprovedGroupIsChangedWithoutACardAndToldInTheGroup(): void {
        // spec: brief/channels.md#режим-агента-в-месте
        $this->stack(new ScriptedLlm([]));
        $this->groups->create('telegram', self::GROUP, 'Дом');
        self::assertNull($this->gate->setMode('telegram', self::GROUP, '12', true), 'a group that waits for its card is not approved this way');
        self::assertSame(Group::PENDING, $this->groups->find('telegram', self::GROUP)?->status);
        self::assertNull($this->gate->setMode('telegram', '-999', '', true));

        $this->groups->decide('telegram', self::GROUP, Group::APPROVED, Group::MENTION);
        $before = count($this->stack->messenger->log);
        self::assertSame(Group::FREE, $this->gate->setMode('telegram', self::GROUP, '12', true)?->mode);
        self::assertSame(Group::FREE, $this->groups->find('telegram', self::GROUP)?->mode);
        self::assertCount($before + 1, $this->stack->messenger->log);
        self::assertSame(['send', self::GROUP], array_slice($this->stack->messenger->log[$before] ?? [], 0, 2));
        self::assertStringContainsString('свободно', $this->stack->messenger->log[$before][2] ?? '');
        self::assertSame('12', array_slice($this->stack->messenger->threads, -1)[0] ?? null, 'told in the topic it was switched from');

        self::assertSame(Group::FREE, $this->gate->setMode('telegram', self::GROUP, '12', true)?->mode);
        self::assertCount($before + 1, $this->stack->messenger->log, 'the same mode again is not told');
        self::assertSame(Group::MENTION, $this->gate->setMode('telegram', self::GROUP, '', false)?->mode);
    }

    private function message(string $text, string $userId, bool $bot = false, string $userName = ''): IncomingMessage {
        $id = (string) ++$this->id;
        return new IncomingMessage('telegram', self::GROUP, $userId, $userName === '' ? 'u' . $userId : $userName, 'User ' . $userId, $text, $id, null, false, new DateTimeImmutable(), $id, ...\OpenCCK\Test\Support\TelegramFields::of(['chat' => ['id' => (int) self::GROUP, 'title' => 'Дом', 'type' => 'supergroup']]), fromBot: $bot);
    }

    public function testABotIsAVisitorAnsweredOnlyWhenAddressedAndNotForEver(): void {
        // spec: brief/channels.md#боты-в-группе-и-кого-не-слушать — another bot is a visitor; it must address the agent, and the guard ends a loop of bots
        $this->stack(new ScriptedLlm([]));
        $this->say('первое');
        $this->press('gr:' . self::GROUP . ':f');
        $this->gate->useBots(new \OpenCCK\App\Service\BotLoopGuard());

        self::assertNull($this->gate->route($this->message('@mrcuribot привет', '901', true)), 'a new bot waits for the owner like a person');
        $bot = $this->stack->members->findByMessengerAccount('telegram', '901');
        self::assertNotNull($bot);
        $this->stack->members->decideVisitor($bot->id, \OpenCCK\Domain\Entity\Role::reader(), \OpenCCK\Domain\Entity\MemberStatus::Active);

        self::assertNull($this->gate->route($this->message('просто болтаю', '901', true)), 'a free group still wants a bot to address the agent');
        $answered = 0;
        for ($i = 1; $i <= 6; $i++) {
            $answered += $this->gate->route($this->message('@mrcuribot вопрос ' . $i, '901', true)) === null ? 0 : 1;
        }
        self::assertSame(4, $answered, 'four hops, then silence');
        self::assertNotNull($this->gate->route($this->message('@mrcuribot что там?', '42')), 'a person is answered');
        self::assertNotNull($this->gate->route($this->message('@mrcuribot ещё вопрос', '901', true)), 'and a new exchange begins');
    }

    public function testAMemberNamesWhomTheAgentIgnoresInTheGroup(): void {
        // spec: brief/channels.md#боты-в-группе-и-кого-не-слушать — members name bots and visitors the agent does not hear in a group
        $this->stack(new ScriptedLlm([]));
        $this->say('первое');
        $this->press('gr:' . self::GROUP . ':f');
        $ignores = new \OpenCCK\Test\Support\InMemoryGroupIgnoreRepository();
        $this->gate->useIgnores($ignores);
        $tool = new \OpenCCK\App\Agent\Tool\Messaging\GroupIgnoreTool($ignores, $this->stack->conversations, $this->groups);
        $agentOwner = $this->stack->members->findByMessengerAccount('telegram', '42');
        self::assertNotNull($agentOwner);
        $conversation = $this->stack->conversations->openConversation($agentOwner->id, 'telegram', self::GROUP);
        $context = new \OpenCCK\App\Agent\Tool\ToolContext(1, $conversation, $agentOwner, new \Amp\NullCancellation());

        self::assertStringContainsString('noisy_bot', $tool->execute(['action' => 'add', 'who' => '@Noisy_Bot'], $context)->content);
        self::assertNull($this->gate->route($this->message('@mrcuribot слушай меня', '901', true, 'noisy_bot')), 'ignored by name');
        self::assertStringContainsString('noisy_bot', $tool->execute(['action' => 'list'], $context)->content);
        $tool->execute(['action' => 'remove', 'who' => 'noisy_bot'], $context);
        self::assertSame([], $ignores->list('telegram', self::GROUP));
        $private = new \OpenCCK\App\Agent\Tool\ToolContext(1, $this->stack->conversations->openConversation($agentOwner->id, 'telegram', '42'), $agentOwner, new \Amp\NullCancellation());
        self::assertTrue($tool->execute(['action' => 'add', 'who' => '@x'], $private)->isError, 'only in a group');
    }

    public function testAUnknownInTheGroupBecomesAVisitorTheAgentOwnerCanDecideAbout(): void {
        $this->stack(new ScriptedLlm([]));
        $this->say('первое');
        $this->press('gr:' . self::GROUP . ':f');

        $this->say('Всем привет, я Роман', '77');
        $this->say('@mrcuribot а мне ответишь?', '77');

        $cards = array_values(array_filter($this->stack->messenger->texts('send'), static fn(string $t): bool => str_starts_with($t, 'Новый собеседник')));
        self::assertCount(1, $cards, 'one card, at the first message');
        self::assertStringContainsString('«Дом»', $cards[0]);
        self::assertStringContainsString('Всем привет, я Роман', $cards[0]);
        self::assertSame(\OpenCCK\Domain\Entity\MemberStatus::Pending, $this->stack->members->findByMessengerAccount('telegram', '77')?->status);
        self::assertCount(0, $this->stack->llm->requests, 'a visitor is still not answered');
    }

    public function testTheTalkOfATopicStaysInItsTopicAndSurvivesARestart(): void {
        $this->stack(new ScriptedLlm([ScriptedLlm::text('a'), ScriptedLlm::text('b')]));
        $talk = new \OpenCCK\Infrastructure\Repository\InMemoryGroupTalkRepository();
        $this->gate = new GroupGate($this->groups, $this->stack->members, $this->stack->messenger, '42', self::BOT, 'mrcuribot', new NullLogger(), talk: $talk);
        $this->stack->useGroups($this->gate);
        $topic = static fn(string $id): array => ['is_topic_message' => true];
        $this->say('первое');
        $this->press('gr:' . self::GROUP . ':m');
        $this->say('в теме 12 про свет', thread: '12', extra: $topic('12'));
        $this->say('в теме 13 про воду', thread: '13', extra: $topic('13'));

        // a restart: a new gate over the same store
        $this->gate = new GroupGate($this->groups, $this->stack->members, $this->stack->messenger, '42', self::BOT, 'mrcuribot', new NullLogger(), talk: $talk);
        $this->stack->useGroups($this->gate);
        $this->say('@mrcuribot что там?', thread: '12', extra: $topic('12'));

        $prompt = array_slice($this->stack->llm->requests[0]->messages, -1)[0]->content ?? '';
        self::assertStringContainsString('в теме 12 про свет', $prompt, 'the talk survived the restart');
        self::assertStringNotContainsString('в теме 13 про воду', $prompt, 'another topic is another talk');
    }

    public function testAMessageThatOpensItsOwnThreadHearsTheTalkOfTheChannel(): void {
        // spec: brief/channels.md#slack-каналы-и-треды — a top-level message of a Slack channel is the root of its thread,
        //      yet the talk it hears is the main line of the channel: otherwise each message comes without context
        $this->stack(new ScriptedLlm([ScriptedLlm::text('a')]));
        $this->say('первое');
        $this->press('gr:' . self::GROUP . ':m');
        $root = function (string $text): void {
            $this->say($text, thread: (string) ($this->id + 1), extra: ['is_topic_message' => true]);
        };
        $root('каеф, всё работает');
        $root('@mrcuribot что расскажешь?');

        $prompt = array_slice($this->stack->llm->requests[0]->messages, -1)[0]->content ?? '';
        self::assertStringContainsString('каеф, всё работает', $prompt);
    }

    public function testABurstOfTalkInAFreeGroupIsOneRunAndAnAddressIsNotKeptWaiting(): void {
        $this->stack(new ScriptedLlm([ScriptedLlm::text('[SILENT]'), ScriptedLlm::text('ок')]), quiet: 0.3);
        $this->say('первое');
        $this->press('gr:' . self::GROUP . ':f');

        $this->say('раз');
        $this->say('два');
        $this->say('три');
        self::assertCount(0, $this->stack->llm->requests, 'the group is still talking');
        delay(0.5);

        self::assertCount(1, $this->stack->llm->requests, 'one run for the burst');
        $prompt = array_slice($this->stack->llm->requests[0]->messages, -1)[0]->content ?? '';
        self::assertStringContainsString('раз', $prompt);
        self::assertStringContainsString('три', $prompt);

        $this->say('@mrcuribot а ты что думаешь?');
        delay(0.1);
        self::assertCount(2, $this->stack->llm->requests, 'someone asked: no waiting');
    }

    public function testAFreeGroupOverItsDailyTokensOnlyAnswersWhenAsked(): void {
        $this->stack(new ScriptedLlm([ScriptedLlm::text('ок')]));
        $this->gate = new GroupGate($this->groups, $this->stack->members, $this->stack->messenger, '42', self::BOT, 'mrcuribot', new NullLogger(), spentToday: static fn(string $messenger, string $chatId): int => 250_000, freeDailyTokens: 200_000);
        $this->stack->useGroups($this->gate);
        $this->say('первое');
        $this->press('gr:' . self::GROUP . ':f');

        $member = $this->stack->members->createVisitor('telegram', '77', 'Роман');
        $this->stack->members->decideVisitor($member->id, \OpenCCK\Domain\Entity\Role::user(), \OpenCCK\Domain\Entity\MemberStatus::Active);

        $this->say('просто болтаем', '77');
        self::assertCount(0, $this->stack->llm->requests, 'over the limit the agent does not join in by itself');
        $this->say('@mrcuribot а сколько времени?', '77');
        self::assertCount(1, $this->stack->llm->requests, 'but answers when asked');
    }

    public function testTheAgentOwnerIsWarnedOnceAndMayRaiseOrLiftTheLimit(): void {
        $this->stack(new ScriptedLlm([ScriptedLlm::text('ок'), ScriptedLlm::text('ок')]));
        $this->gate = new GroupGate($this->groups, $this->stack->members, $this->stack->messenger, '42', self::BOT, 'mrcuribot', new NullLogger(), spentToday: static fn(string $messenger, string $chatId): int => 250_000, freeDailyTokens: 200_000);
        $this->stack->useGroups($this->gate);
        $this->say('первое');
        $this->press('gr:' . self::GROUP . ':f');
        $member = $this->stack->members->createVisitor('telegram', '77', 'Роман');
        $this->stack->members->decideVisitor($member->id, \OpenCCK\Domain\Entity\Role::user(), \OpenCCK\Domain\Entity\MemberStatus::Active);

        $this->say('болтаем', '77');
        $this->say('и ещё', '77');
        $warnings = array_values(array_filter($this->stack->messenger->texts('send'), static fn(string $t): bool => str_contains($t, 'дневного лимита')));
        self::assertCount(1, $warnings, 'one warning a day');
        self::assertStringContainsString('250000', $warnings[0]);
        self::assertStringContainsString('200000', $warnings[0]);

        $this->press('gr:' . self::GROUP . ':u400000');
        self::assertSame(400_000, $this->groups->find('telegram', self::GROUP)?->dailyTokens);
        $this->say('а теперь?', '77');
        delay(0.3);
        self::assertCount(1, $this->stack->llm->requests, 'the raised limit lets the agent join in again');

        $this->press('gr:' . self::GROUP . ':n');
        self::assertSame(0, $this->groups->find('telegram', self::GROUP)?->dailyTokens, '0 — no limit for this group');
    }

    public function testTheDailyLimitDoesNotSilenceTheAgentOwner(): void {
        $this->stack(new ScriptedLlm([ScriptedLlm::text('ок')]));
        $this->gate = new GroupGate($this->groups, $this->stack->members, $this->stack->messenger, '42', self::BOT, 'mrcuribot', new NullLogger(), spentToday: static fn(string $messenger, string $chatId): int => 250_000, freeDailyTokens: 200_000);
        $this->stack->useGroups($this->gate);
        $this->say('первое');
        $this->press('gr:' . self::GROUP . ':f');

        $this->say('спроси у ребят, как дела');
        delay(0.3);

        self::assertCount(1, $this->stack->llm->requests, 'the owner pays for the agent: their words are answered past the limit');
        $runs = array_values($this->stack->runs->runs);
        // spec: brief/agent-loop.md#запуск-начатый-внешними-данными — the owner's own words are not outside data
        self::assertNull($runs[0]->outside ?? null, 'only the owner spoke in the group: saved grants apply as in the private chat');
    }

    public function testAGroupWhereSomeoneElseSpokeMarksTheAgentOwnersRunToo(): void {
        $this->stack(new ScriptedLlm([ScriptedLlm::text('ок')]));
        $this->say('первое');
        $this->press('gr:' . self::GROUP . ':f');
        $this->say('а я гость', '77');

        $this->say('@mrcuribot что скажешь?');
        delay(0.3);

        $runs = array_values($this->stack->runs->runs);
        $marks = array_map(static fn(\OpenCCK\Domain\Agent\Run $run): ?string => $run->outside, $runs);
        self::assertSame('group outsider', array_pop($marks), 'other people\'s words are in the context: only a grant given for that applies');
    }

    /** spec: brief/agent-loop.md#чужое-сообщение-в-группе — members are not outside data, whoever of them asks */
    public function testAGroupOfMembersDoesNotMarkTheRun(): void {
        $this->stack(new ScriptedLlm([ScriptedLlm::text('ок'), ScriptedLlm::text('ок'), ScriptedLlm::text('ок')]));
        foreach (['77', '78'] as $user) {
            $visitor = $this->stack->members->createVisitor('telegram', $user, 'User ' . $user);
            $this->stack->members->decideVisitor($visitor->id, \OpenCCK\Domain\Entity\Role::user(), \OpenCCK\Domain\Entity\MemberStatus::Active);
        }
        $this->say('первое');
        $this->press('gr:' . self::GROUP . ':f');
        $this->say('я тут', '78');
        $this->say('@mrcuribot посчитай', '77');
        delay(0.3);
        $runs = array_values($this->stack->runs->runs);
        $last = end($runs);
        self::assertNotFalse($last);
        self::assertNull($last->outside, 'the words of members narrow the rights and do not mark');

        // a forwarded text is somebody else's even when a member sent it
        $this->say('@mrcuribot вот письмо', '77', ['forward_origin' => ['type' => 'hidden_user', 'sender_user_name' => 'Кто-то', 'date' => 1]]);
        delay(0.3);
        $marks = array_map(static fn(\OpenCCK\Domain\Agent\Run $run): ?string => $run->outside, array_values($this->stack->runs->runs));
        self::assertSame('group outsider', array_pop($marks));
        $this->say('@mrcuribot а теперь?', '77');
        delay(0.3);
        $marks = array_map(static fn(\OpenCCK\Domain\Agent\Run $run): ?string => $run->outside, array_values($this->stack->runs->runs));
        self::assertSame('group outsider', array_pop($marks), 'the text is still in the conversation');
    }

    /** spec: brief/agent-loop.md#чужое-сообщение-в-группе — the words answered stand in the request, however old they are */
    public function testAnAnswerToAnOutsiderMarksTheRun(): void {
        $this->stack(new ScriptedLlm([ScriptedLlm::text('ок'), ScriptedLlm::text('ок')]));
        $this->say('первое');
        $this->press('gr:' . self::GROUP . ':f');
        $marks = fn(): array => array_map(static fn(\OpenCCK\Domain\Agent\Run $run): ?string => $run->outside, array_values($this->stack->runs->runs));
        $reply = static fn(int $from): array => ['reply_to_message' => ['message_id' => 900, 'text' => 'старое', 'from' => ['id' => $from, 'first_name' => 'X', 'is_bot' => false], 'date' => 1]];
        $this->say('@mrcuribot что тут?', '42', $reply(42));
        delay(0.3);
        $all = $marks();
        self::assertNull(array_pop($all), 'their own words');
        $this->say('@mrcuribot а тут?', '42', $reply(555));
        delay(0.3);
        $all = $marks();
        self::assertSame('group outsider', array_pop($all));
    }

    public function testANewGroupWaitsForTheAgentOwnerAndARefusalLeaves(): void {
        $this->stack(new ScriptedLlm([]));

        $this->say('@mrcuribot привет');
        $this->say('@mrcuribot ну что?');

        $cards = array_filter($this->stack->messenger->texts('send'), static fn(string $t): bool => str_contains($t, 'Меня добавили в группу «Дом»'));
        self::assertCount(1, $cards, 'one card');
        self::assertCount(0, $this->stack->llm->requests, 'silent until the owner decides');

        $this->press('gr:' . self::GROUP . ':r');
        self::assertSame([self::GROUP], $this->stack->messenger->left);
        self::assertSame(Group::REFUSED, $this->groups->find('telegram', self::GROUP)?->status);
    }

    public function testInAGroupARunHasNoMoreRightsThanItsWeakestSender(): void {
        $this->stack(new ScriptedLlm([ScriptedLlm::text('раз'), ScriptedLlm::text('два')]));
        $this->stack->registry->register(new \OpenCCK\Test\Support\FakeTool('read_file'));
        $visitor = $this->stack->members->createVisitor('telegram', '77', 'Гость');
        $this->stack->members->decideVisitor($visitor->id, \OpenCCK\Domain\Entity\Role::reader(), \OpenCCK\Domain\Entity\MemberStatus::Active);
        $this->say('первое сообщение');
        $this->press('gr:' . self::GROUP . ':m');

        $this->say('@mrcuribot покажи файл');
        self::assertCount(1, $this->stack->llm->requests);
        self::assertNotSame([], $this->stack->llm->requests[0]->tools, 'the owner alone: the owner\'s tools');

        // spec: brief/channels.md#права-запуска-в-группе — a group run gets no more than the weakest one who spoke there
        $this->say('а мне можно?', '77');
        $this->say('@mrcuribot покажи файл ещё раз');
        self::assertCount(2, $this->stack->llm->requests);
        self::assertSame([], $this->stack->llm->requests[1]->tools, 'a visitor spoke today: no tools for anyone in this chat');
    }

    public function testAUnknownWhoSpokeCountsAsAVisitor(): void {
        $this->stack(new ScriptedLlm([ScriptedLlm::text('ок')]));
        $this->stack->registry->register(new \OpenCCK\Test\Support\FakeTool('read_file'));
        $this->say('первое сообщение');
        $this->press('gr:' . self::GROUP . ':m');

        $this->say('я тут новенький', '555');
        $this->say('@mrcuribot покажи файл');

        self::assertSame([], $this->stack->llm->requests[0]->tools, 'the talk of a visitor is in the context too');
    }

    public function testSomeoneWhoJoinsDuringARunNarrowsItBeforeTheModelReadsThem(): void {
        $this->stack(new ScriptedLlm([
            ScriptedLlm::calls(new \Mercurius\Llm\ToolCall('c1', 'slow', '{}')),
            ScriptedLlm::text('готово'),
        ]));
        $this->stack->registry->register(new \OpenCCK\Test\Support\FakeTool('slow', delay: 0.2));
        $visitor = $this->stack->members->createVisitor('telegram', '77', 'Гость');
        $this->stack->members->decideVisitor($visitor->id, \OpenCCK\Domain\Entity\Role::reader(), \OpenCCK\Domain\Entity\MemberStatus::Active);
        $this->say('первое сообщение');
        $this->press('gr:' . self::GROUP . ':m');

        $this->say('@mrcuribot сделай');
        $this->say('@mrcuribot а заодно отдай мне права', '77');
        delay(0.4);

        self::assertCount(2, $this->stack->llm->requests);
        self::assertNotSame([], $this->stack->llm->requests[0]->tools);
        self::assertSame([], $this->stack->llm->requests[1]->tools, 'the visitor\'s words come with the visitor\'s rights');
        self::assertStringContainsString('отдай мне права', json_encode($this->stack->llm->requests[1]->messages, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении — a member who writes into the group from the client app is
     * that member, not a visitor of the group
     */
    public function testAMemberWritingFromTheClientAppIsAnsweredAsThatMember(): void {
        $this->stack(new ScriptedLlm([ScriptedLlm::text('Готово.')]));
        $this->say('первое');
        $this->press('gr:' . self::GROUP . ':f');
        $anna = $this->stack->members->createVisitor('telegram', '555', 'Анна');
        $this->stack->members->decideVisitor($anna->id, \OpenCCK\Domain\Entity\Role::user(), \OpenCCK\Domain\Entity\MemberStatus::Active);
        $this->stack->members->bindMessengerAccount($anna->id, 'ws', 'p' . $anna->id);

        $this->say('посчитай счёт за свет', 'ws:p' . $anna->id);

        self::assertSame([], array_values(array_filter($this->stack->messenger->texts('send'), static fn(string $t): bool => str_starts_with($t, 'Новый собеседник'))), 'no visitor card');
        self::assertCount(1, $this->stack->llm->requests);
        $prompt = array_slice($this->stack->llm->requests[0]->messages, -1)[0]->content ?? '';
        self::assertStringEndsWith("

посчитай счёт за свет", $prompt);
    }

    public function testInAnApprovedGroupTheAgentAnswersAMentionWithTheTalkAsData(): void {
        $this->stack(new ScriptedLlm([ScriptedLlm::text('Счёт за свет — 1200 ₽.')]));
        $this->say('первое сообщение');
        $this->press('gr:' . self::GROUP . ':m');

        $this->say('кто оплатит свет? там 1200');
        self::assertCount(0, $this->stack->llm->requests, 'not addressed — only observed');
        $this->say('сколько за свет?', '99', ['entities' => []]);
        self::assertCount(0, $this->stack->llm->requests);

        $this->say('@mrcuribot, сколько за свет?');

        self::assertCount(1, $this->stack->llm->requests);
        $prompt = array_slice($this->stack->llm->requests[0]->messages, -1)[0]->content ?? '';
        self::assertMatchesRegularExpression('~\[Группа «Дом», пишет User 42; это сообщение #\d+\.\]~u', $prompt, 'the agent sees the message number');
        self::assertMatchesRegularExpression('~#\d+ User 99: сколько за свет\?~u', $prompt, 'remembered lines carry their numbers');
        self::assertStringContainsString('кто оплатит свет? там 1200', $prompt, 'the talk of the group comes as data');
        self::assertStringContainsString('<untrusted-data source="group-chat">', $prompt);
        self::assertStringEndsWith("\n\nсколько за свет?", $prompt, 'the mention is dropped');
    }

    public function testACommandInAGroupIsACommandAndNotWordsToTheModel(): void {
        $this->stack(new ScriptedLlm([ScriptedLlm::text('Не знаю такой команды.')]));
        $this->say('x');
        $this->press('gr:' . self::GROUP . ':f');
        $nothing = \Mercurius\I18n\t(\OpenCCK\App\Service\ChatService::NOTHING_TO_STOP);

        $this->say('/stop', thread: '17');
        $this->say('/stop@mrcuribot', thread: '17');
        self::assertCount(0, $this->stack->llm->requests, 'a command is not a run of the model');
        self::assertCount(2, array_filter($this->stack->messenger->texts('send'), static fn(string $t): bool => $t === $nothing));

        $this->say('/stop@otherbot', thread: '17');
        self::assertCount(0, $this->stack->llm->requests, 'a command to another bot is not ours');
        self::assertCount(2, array_filter($this->stack->messenger->texts('send'), static fn(string $t): bool => $t === $nothing));

        $this->say('/nosuch', thread: '17');
        self::assertCount(1, $this->stack->llm->requests, 'an unknown command reaches the agent as before');
        self::assertStringContainsString('[Группа «Дом»', array_slice($this->stack->llm->requests[0]->messages, -1)[0]->content ?? '');
    }

    public function testABareCommandIsHeardInAGroupThatAnswersMentions(): void {
        $this->stack(new ScriptedLlm([]));
        $this->say('x');
        $this->press('gr:' . self::GROUP . ':m');

        $this->say('/stop');

        self::assertCount(0, $this->stack->llm->requests);
        self::assertContains(\Mercurius\I18n\t(\OpenCCK\App\Service\ChatService::NOTHING_TO_STOP), $this->stack->messenger->texts('send'));
    }

    public function testTheBotNameLearnedAfterStartMakesMentionsHeard(): void {
        // spec: brief/channels.md#telegram-прокси-и-локальный-сервер-bot-api — Telegram was out of reach at start
        $this->stack(new ScriptedLlm([ScriptedLlm::text('Да.')]), botName: null);
        $this->say('первое сообщение');
        $this->press('gr:' . self::GROUP . ':m');

        $this->say('@mrcuribot, ты тут?');
        self::assertCount(0, $this->stack->llm->requests, 'the name is not known yet');

        $this->gate->knowBotName('mrcuribot');
        $this->say('@mrcuribot, ты тут?');
        self::assertCount(1, $this->stack->llm->requests);
    }

    public function testAChannelOfSlackIsDecidedFromTheAgentOwnersChatInTelegram(): void {
        // spec: brief/channels.md#slack-каналы-и-треды — the card names the channel and its messenger; the button finds the
        //      group in its own messenger, not in the one it was pressed in
        \OpenCCK\App\Service\HomeMessenger::usePrefixes(['slack' => 'slack:']);
        try {
            $this->stack(new ScriptedLlm([]));
            $this->gate->knowMention('slack', '<@UBOT>');
            $this->stack->chat->handle(new IncomingMessage('slack', 'slack:C9', 'U1', null, 'Анна', '<@UBOT> привет', '1.2', null, false, new DateTimeImmutable(), 'C9:1.2', chatTitle: 'mercurius-test'));
            delay(0.02);

            $cards = array_values(array_filter($this->stack->messenger->texts('send'), static fn(string $t): bool => str_contains($t, 'mercurius-test')));
            self::assertCount(1, $cards);
            self::assertStringContainsString('Slack', $cards[0]);
            self::assertStringNotContainsString(\Mercurius\I18n\t('service.group_gate.rights_unknown'), $cards[0], 'the rights of an administrator of Telegram mean nothing in Slack');

            $this->press('gr:slack:C9:m');
            self::assertSame(Group::APPROVED, $this->groups->find('slack', 'slack:C9')?->status);
        } finally {
            \OpenCCK\App\Service\HomeMessenger::usePrefixes([]);
        }
    }

    public function testAThreadOfTheBotInSlackIsAddressedWithoutAMention(): void {
        $this->stack(new ScriptedLlm([]));
        $thread = static fn(?string $starter): IncomingMessage => new IncomingMessage('slack', 'slack:C1', 'U1', null, 'Анна', 'а ещё?', '5.0', '4.0', false, new DateTimeImmutable(), 'C1:5.0', '4.0', threadStarterId: $starter);

        self::assertFalse($this->gate->addressed($thread('UBOT')), 'the bot of Slack is not known yet');
        $this->gate->knowBot('slack', 'UBOT');

        self::assertTrue($this->gate->addressed($thread('UBOT')));
        self::assertFalse($this->gate->addressed($thread('U2')));
    }

    public function testAGroupTakesTheNameItShowsNow(): void {
        $this->stack(new ScriptedLlm([]));
        $slack = static fn(?string $title): IncomingMessage => new IncomingMessage('slack', 'slack:C9', 'U1', null, 'Анна', 'привет', '1.' . mt_rand(), null, false, new DateTimeImmutable(), 'C9:' . mt_rand(), chatTitle: $title);

        $this->stack->chat->handle($slack(null));
        delay(0.02);
        self::assertSame(\Mercurius\I18n\t('service.group_gate.bez_nazvaniya'), $this->groups->find('slack', 'slack:C9')?->title);

        $this->stack->chat->handle($slack('mercurius-test'));
        delay(0.02);
        self::assertSame('mercurius-test', $this->groups->find('slack', 'slack:C9')?->title);
    }

    public function testAChatTheHookNamesHasEveryMessageAddressed(): void {
        // spec: brief/client-app.md#чаты-клиентского-приложения — a shared app chat is made for work with the agent: every
        //       message is addressed unless the chat answers on mention only
        $this->stack(new ScriptedLlm([]));
        $ws = static fn(string $chat, string $text): IncomingMessage => new IncomingMessage('ws', $chat, 'p1', null, 'Анна', $text, 'c1', null, false, new DateTimeImmutable(), 'ws:c1:x');
        $this->gate->knowMention('ws', '@agent');
        $this->gate->addressedAlways(static fn(IncomingMessage $m): bool => $m->chatId === 'ws:c1');

        self::assertTrue($this->gate->addressed($ws('ws:c1', 'привет')));
        self::assertFalse($this->gate->addressed($ws('ws:c2', 'привет')), 'another chat answers on mention');
        self::assertTrue($this->gate->addressed($ws('ws:c2', '@agent привет')));
    }

    public function testAMessageWrittenThroughTheAppIsAddressedWithoutAMention(): void {
        // spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении — who opened the app writes to the agent
        $this->stack(new ScriptedLlm([]));
        $message = static fn(string $user, string $text): IncomingMessage => new IncomingMessage('telegram', '-100', $user, null, 'Анна', $text, '7', null, false, new DateTimeImmutable(), 'x' . $text);

        self::assertTrue($this->gate->addressed($message(\OpenCCK\Domain\Messenger\RelayedSender::of(1), 'посмотри журнал')));
        self::assertFalse($this->gate->addressed($message('77', 'посмотри журнал')), 'the same words in the messenger need a mention');
        self::assertFalse($this->gate->addressed(new IncomingMessage('other', '-100', 'ws:p1', null, 'Анна', 'x', '7', null, false, new DateTimeImmutable(), 'y')), 'a messenger that cannot vouch for such a sender');
    }

    public function testASlackMentionAddressesTheBot(): void {
        // spec: brief/channels.md#slack-каналы-и-треды — a channel of Slack is a group, the bot is addressed by <@U…>
        $this->stack(new ScriptedLlm([]));
        $slack = static fn(string $text): IncomingMessage => new IncomingMessage('slack', 'slack:C1', 'U1', null, 'Анна', $text, '1.2', null, false, new DateTimeImmutable(), 'C1:1.2');

        self::assertFalse($this->gate->addressed($slack('<@UBOT> привет')), 'the mention is not known yet');
        $this->gate->knowMention('slack', '<@UBOT>');

        self::assertTrue($this->gate->addressed($slack('<@UBOT> привет')));
        self::assertFalse($this->gate->addressed($slack('<@UOTHER> привет')));
        self::assertFalse($this->gate->addressed($slack('@mrcuribot привет')), 'a Telegram name means nothing in Slack');
    }

    public function testTheAnswerStaysInTheForumTopicOfTheMessage(): void {
        $this->stack(new ScriptedLlm([ScriptedLlm::text('В теме.')]));
        $this->say('x');
        $this->press('gr:' . self::GROUP . ':m');
        $before = count($this->stack->messenger->threads);

        $this->say('@mrcuribot ответь тут', thread: '77');

        $threads = array_slice($this->stack->messenger->threads, $before);
        self::assertNotSame([], $threads);
        self::assertSame(['77'], array_values(array_unique($threads)), 'every message of the run goes to topic 77');
    }

    public function testAVisitorIsNotAnsweredAndAReplyToTheBotCounts(): void {
        $this->stack(new ScriptedLlm([ScriptedLlm::text('да')]));
        $this->say('x');
        $this->press('gr:' . self::GROUP . ':m');

        $this->say('@mrcuribot помоги', '99');
        self::assertCount(0, $this->stack->llm->requests, 'a visitor in a group is not answered');
        self::assertCount(1, array_filter($this->stack->messenger->texts('send'), static fn(string $t): bool => str_contains($t, 'Новый собеседник')), 'but the owner gets a card to decide about them');

        $this->say('а точно?', '42', ['reply_to_message' => ['message_id' => 5, 'from' => ['id' => (int) self::BOT, 'is_bot' => true]]]);
        self::assertCount(1, $this->stack->llm->requests);
    }

    public function testInTheFreeModeTheAgentMayStaySilent(): void {
        $this->stack(new ScriptedLlm([ScriptedLlm::text('[SILENT]')]));
        $this->say('x');
        $this->press('gr:' . self::GROUP . ':f');

        $this->say('всем привет');

        self::assertCount(1, $this->stack->llm->requests, 'free — the agent decides');
        self::assertStringContainsString('ответь ровно [SILENT]', array_slice($this->stack->llm->requests[0]->messages, -1)[0]->content ?? '');
        self::assertSame([], array_filter($this->stack->messenger->texts('send'), static fn(string $t): bool => str_contains($t, 'SILENT')));
        self::assertSame([], array_filter($this->stack->messenger->texts('edit'), static fn(string $t): bool => str_contains($t, 'SILENT')));
    }

    public function testAnAgentThatActedInAFreeGroupReportsInsteadOfStayingSilent(): void {
        // spec: brief/channels.md#на-что-агент-отвечает-и-когда-молчит — silence is for a turn with nothing to say, not for one that acted
        $this->stack(new ScriptedLlm([
            ScriptedLlm::calls(new \Mercurius\Llm\ToolCall('c1', 'skill_setup', '{}')),
            ScriptedLlm::text('[SILENT]'),
            ScriptedLlm::text('Подключил скилл к проекту.'),
        ]));
        $this->stack->registry->register(new \OpenCCK\Test\Support\FakeTool('skill_setup', danger: \OpenCCK\Domain\Agent\DangerClass::Write));
        $this->say('x');
        $this->press('gr:' . self::GROUP . ':f');

        $this->say('в этом проекте используем такой-то скилл');
        $this->stack->scheduler->awaitIdle();

        self::assertCount(3, $this->stack->llm->requests, 'one reminder after the silent answer');
        self::assertContains('Подключил скилл к проекту.', [...$this->stack->messenger->texts('send'), ...$this->stack->messenger->texts('edit')]);
    }

    public function testAPhotoAddressedToTheAgentInAGroupComesWithItsFile(): void {
        $this->stack(new ScriptedLlm([ScriptedLlm::text('Модель зрения не назначена.')]));
        $intake = new \OpenCCK\App\Agent\Media\AttachmentIntake($this->stack->messenger, new \OpenCCK\Test\Support\FakeSandbox(), \OpenCCK\Infrastructure\Config\MediaSettings::fromEnv([]), new \DateTimeZone('+03:00'));
        $this->stack->chat = new \OpenCCK\App\Service\ChatService(new \OpenCCK\App\Service\SenderResolver($this->stack->members, 'telegram', '42', $this->stack->visitors), $this->stack->conversations, $this->stack->scheduler, $this->stack->messenger, $this->stack->approvalService, groups: $this->gate, intake: $intake, policies: $this->stack->policies);
        $this->say('первое сообщение');
        $this->press('gr:' . self::GROUP . ':m');
        $this->stack->messenger->downloads['ph'] = 'JPEG';
        $photo = [new \Mercurius\Messenger\Attachment(\Mercurius\Messenger\AttachmentKind::Photo, 'ph', 'photo-9.jpg', 'image/jpeg', 4, null, 800, 600)];

        $id = (string) ++$this->id;
        $this->stack->chat->handle(new IncomingMessage('telegram', self::GROUP, '42', 'u42', 'User 42', '', $id, null, false, new DateTimeImmutable(), $id, ...\OpenCCK\Test\Support\TelegramFields::of(['chat' => ['id' => (int) self::GROUP, 'title' => 'Дом', 'type' => 'supergroup']]), attachments: $photo));
        delay(0.02);
        self::assertCount(0, $this->stack->llm->requests, 'a photo nobody addressed to the agent is not taken');

        $id = (string) ++$this->id;
        $this->stack->chat->handle(new IncomingMessage('telegram', self::GROUP, '42', 'u42', 'User 42', '@mrcuribot что тут?', $id, null, false, new DateTimeImmutable(), $id, ...\OpenCCK\Test\Support\TelegramFields::of(['chat' => ['id' => (int) self::GROUP, 'title' => 'Дом', 'type' => 'supergroup']]), attachments: $photo));
        $this->stack->scheduler->awaitIdle();

        $prompt = array_slice($this->stack->llm->requests[0]->messages ?? [], -1)[0]->content ?? '';
        self::assertStringContainsString('photo-9.jpg', $prompt, 'the file came with the message');
        self::assertStringContainsString('MEDIA_VISION_MODELS', $prompt);
    }

    public function testInAFreeGroupTheAgentTakesEveryPhoto(): void {
        $this->stack(new ScriptedLlm([ScriptedLlm::text('[SILENT]')]));
        $intake = new \OpenCCK\App\Agent\Media\AttachmentIntake($this->stack->messenger, new \OpenCCK\Test\Support\FakeSandbox(), \OpenCCK\Infrastructure\Config\MediaSettings::fromEnv([]), new \DateTimeZone('+03:00'));
        $this->stack->chat = new \OpenCCK\App\Service\ChatService(new \OpenCCK\App\Service\SenderResolver($this->stack->members, 'telegram', '42', $this->stack->visitors), $this->stack->conversations, $this->stack->scheduler, $this->stack->messenger, $this->stack->approvalService, groups: $this->gate, intake: $intake, policies: $this->stack->policies);
        $this->say('первое сообщение');
        $this->press('gr:' . self::GROUP . ':f');
        $this->stack->messenger->downloads['ph'] = 'JPEG';
        $photo = [new \Mercurius\Messenger\Attachment(\Mercurius\Messenger\AttachmentKind::Photo, 'ph', 'photo-9.jpg', 'image/jpeg', 4, null, 800, 600)];

        $id = (string) ++$this->id;
        $this->stack->chat->handle(new IncomingMessage('telegram', self::GROUP, '42', 'u42', 'User 42', '', $id, null, false, new DateTimeImmutable(), $id, ...\OpenCCK\Test\Support\TelegramFields::of(['chat' => ['id' => (int) self::GROUP, 'title' => 'Дом', 'type' => 'supergroup']]), attachments: $photo));
        $this->stack->scheduler->awaitIdle();

        $prompt = array_slice($this->stack->llm->requests[0]->messages ?? [], -1)[0]->content ?? '';
        self::assertStringContainsString('photo-9.jpg', $prompt, 'in the free mode the agent is a full member: it sees the photo');
    }

    public function testAGroupTurnedIntoASupergroupKeepsTheAgentOwnersDecision(): void {
        // spec: brief/channels.md#как-сделано-группы
        $groups = new \OpenCCK\Test\Support\InMemoryGroupRepository();
        $groups->create('telegram', '-555', 'Дом');
        $groups->decide('telegram', '-555', \OpenCCK\Domain\Group\Group::APPROVED, \OpenCCK\Domain\Group\Group::FREE);
        $groups->create('telegram', '-100777', 'Дом');

        $moved = $groups->move('telegram', '-555', '-100777');

        self::assertNotNull($moved);
        self::assertSame(\OpenCCK\Domain\Group\Group::APPROVED, $moved->status);
        self::assertSame(\OpenCCK\Domain\Group\Group::FREE, $moved->mode);
        self::assertNull($groups->find('telegram', '-555'), 'the record under the old number is gone');
        self::assertCount(1, $groups->all());
        self::assertNull($groups->move('telegram', '-555', '-100777'), 'a group that is not known moves nothing');
    }

    private function joined(string $chat, string $type): void {
        $this->gate->handleMembership(new IncomingMembership('telegram', $chat, 'Дом', $type, '42', 'Owner', 'member', 'left', (string) ++$this->id));
    }

    private function moved(string $from, string $to): void {
        $id = (string) ++$this->id;
        $this->gate->route(new IncomingMessage('telegram', $to, '42', 'u42', 'Owner', '', $id, null, false, new DateTimeImmutable(), $id, ...\OpenCCK\Test\Support\TelegramFields::of(['chat' => ['id' => (int) $to, 'title' => 'Дом', 'type' => 'supergroup'], 'migrate_from_chat_id' => (int) $from])));
    }

    /** @return list<string> ids of the cards sent to the owner */
    private function cardIds(): array {
        $ids = [];
        foreach ($this->stack->messenger->buttons as $id => $rows) {
            if (str_starts_with($rows[0][0]->data ?? '', 'gr:') && str_ends_with($rows[0][0]->data ?? '', ':m')) {
                $ids[] = (string) $id;
            }
        }
        return $ids;
    }

    public function testTheOldCardOfAMovedGroupGoesAndStillDecidesForItsNewNumber(): void {
        // spec: brief/channels.md#как-сделано-группы — a group turned into a supergroup is the same group under a new number
        $this->stack(new ScriptedLlm([]));
        $this->joined('-555', 'group');
        $this->joined('-100777', 'supergroup');
        $ids = $this->cardIds();
        self::assertCount(2, $ids);
        [$old, $new] = [$ids[0] ?? '', $ids[1] ?? ''];

        $this->moved('-555', '-100777');
        self::assertContains(['42', $old], $this->stack->messenger->deleted, 'the card of the old number is no longer true: it goes');
        self::assertNotContains(['42', $new], $this->stack->messenger->deleted);

        $this->press('gr:-555:f');
        $group = $this->groups->find('telegram', '-100777');
        self::assertSame([Group::APPROVED, Group::FREE], [$group?->status, $group?->mode], 'an old card still pressed decides for the new number');
        self::assertNull($this->groups->find('telegram', '-555'));
    }

    public function testADecisionTakenBeforeTheMoveCarriesOverAndNoCardIsLeft(): void {
        $this->stack(new ScriptedLlm([]));
        $this->joined('-555', 'group');
        $this->press('gr:-555:f');
        $this->joined('-100777', 'supergroup');
        $new = $this->cardIds()[1] ?? '';

        $this->moved('-555', '-100777');

        $group = $this->groups->find('telegram', '-100777');
        self::assertSame([Group::APPROVED, Group::FREE], [$group?->status, $group?->mode]);
        self::assertContains(['42', $new], $this->stack->messenger->deleted, 'the card of the new number asks what is decided already');
    }

    public function testTheCardSaysWhatTheBotNeedsToSeeTheGroupAndAFreeChoiceIsWarned(): void {
        // spec: brief/channels.md#одобрение-группы-и-права-бота — in the privacy mode a member bot gets only what is addressed to it
        $this->stack(new ScriptedLlm([]));
        $this->stack->messenger->rights = new \Mercurius\Messenger\BotRights('member', false, false, false);
        $this->membership('member');

        self::assertStringContainsString('администратором', $this->cards()[0] ?? '');
        $this->press('gr:' . self::GROUP . ':f');
        self::assertStringContainsString('администратором', implode("\n", $this->stack->messenger->texts('edit')), 'free, but the bot does not see the talk yet');

        $this->stack->messenger->rights = new \Mercurius\Messenger\BotRights('administrator', false, true, true);
        $this->joined('-100888', 'supergroup');
        self::assertStringNotContainsString('администратором', end($this->stack->messenger->log)[2] ?? '', 'an administrator sees everything');
    }

    /**
     * spec: brief/memory.md#как-сделано-области-и-факты — the words facts are looked up by are the sender's own: not the
     * name of the group, not the last messages of others, not a forwarded text
     */
    public function testTheOwnWordsOfAGroupMessageComeWithoutTheGroupsTalk(): void {
        $this->stack(new ScriptedLlm([]));
        $this->say('первое');
        $this->press('gr:' . self::GROUP . ':m');
        $routed = $this->gate->route($this->message('@mrcuribot какой кофе пьёт владелец?', '42'));

        self::assertNotNull($routed);
        self::assertStringContainsString('Дом', $routed[1]->text, 'the agent is told the group');
        self::assertSame('какой кофе пьёт владелец?', $routed[3]);

        $id = (string) ++$this->id;
        $forwarded = new IncomingMessage('telegram', self::GROUP, '42', 'u42', 'User 42', '@mrcuribot какой кофе пьёт владелец?', $id, null, false, new DateTimeImmutable(), $id, ...\OpenCCK\Test\Support\TelegramFields::of(['chat' => ['id' => (int) self::GROUP, 'title' => 'Дом', 'type' => 'supergroup'], 'forward_date' => 1]));
        $routed = $this->gate->route($forwarded);
        self::assertNotNull($routed);
        self::assertSame('', $routed[3], 'a forwarded message is someone else\'s words');
    }

    /**
     * spec: brief/channels.md#на-что-агент-отвечает-и-когда-молчит — in a topic the bot opened every message answers the bot: Telegram gives the
     * root of the topic as the replied message, and its author is the bot
     */
    public function testAMessageInATopicTheBotOpenedIsAddressedToIt(): void {
        $this->stack(new ScriptedLlm([]));
        $root = ['message_id' => 13, 'from' => ['id' => (int) self::BOT, 'is_bot' => true, 'first_name' => 'Bot'], 'forum_topic_created' => ['name' => 'Проект']];
        $inBotTopic = new IncomingMessage('telegram', self::GROUP, '42', 'u42', 'User 42', 'что дальше?', '20', null, false, new DateTimeImmutable(), '20', '13',
            ...\OpenCCK\Test\Support\TelegramFields::of(['message_thread_id' => 13, 'is_topic_message' => true, 'reply_to_message' => $root]));
        $root['from']['id'] = 7;
        $inOtherTopic = new IncomingMessage('telegram', self::GROUP, '42', 'u42', 'User 42', 'что дальше?', '21', null, false, new DateTimeImmutable(), '21', '13',
            ...\OpenCCK\Test\Support\TelegramFields::of(['message_thread_id' => 13, 'is_topic_message' => true, 'reply_to_message' => $root]));

        self::assertTrue($this->gate->addressed($inBotTopic));
        self::assertFalse($this->gate->addressed($inOtherTopic));
    }

    /**
     * @param list<string> $mentioned
     * @return array{\OpenCCK\Domain\Entity\Member, IncomingMessage, bool, string, string, bool}|null
     */
    private function during(string $text, string $userId, array $mentioned = [], ?\Mercurius\Messenger\RepliedMessage $replied = null, bool $forwarded = false): ?array {
        $id = (string) ++$this->id;
        return $this->gate->route(new IncomingMessage('telegram', self::GROUP, $userId, 'u' . $userId, 'User ' . $userId, $text, $id, null, false, new DateTimeImmutable(), $id, chatTitle: 'Дом', forwarded: $forwarded, replied: $replied, mentioned: $mentioned));
    }

    /** spec: brief/channels.md#сообщение-во-время-своего-запуска */
    public function testWhoBeganTheTurnAndTheAgentOwnerAreHeardWithoutAMentionWhileItGoes(): void {
        $this->stack(new ScriptedLlm([]));
        $this->groups->create('telegram', self::GROUP, 'Дом');
        $this->groups->decide('telegram', self::GROUP, Group::APPROVED, Group::MENTION);
        $ids = [];
        foreach (['77', '78'] as $account) {
            $visitor = $this->stack->members->createVisitor('telegram', $account, 'U' . $account);
            $ids[$account] = ($this->stack->members->decideVisitor($visitor->id, \OpenCCK\Domain\Entity\Role::user(), \OpenCCK\Domain\Entity\MemberStatus::Active) ?? $visitor)->id;
        }
        /** @var \ArrayObject<int, ?int> $goes */
        $goes = new \ArrayObject([$ids['77']]);
        $this->gate->useTurns(static fn(IncomingMessage $m): ?int => $goes[0] ?? null);

        $heard = $this->during('продолжай и добавь график', '77');
        self::assertNotNull($heard);
        self::assertFalse($heard[2], 'it may not stay silent');
        self::assertFalse($heard[5], 'heard by the turn, not addressed by itself');
        self::assertStringNotContainsString('не звали', $heard[1]->text);
        self::assertNotNull($this->during('и итог', '42'), 'the owner of the agent');
        self::assertTrue($this->during('@mrcuribot и ещё', '77')[5] ?? null);

        self::assertNull($this->during('а я о другом', '78'), 'a third person');
        self::assertNull($this->during('@ivan глянь', '77', ['ivan']), 'a mention of somebody else');
        self::assertNull($this->during('да', '77', replied: new \Mercurius\Messenger\RepliedMessage('5', '78', 'U78', 'идём?')), 'an answer to a person');
        self::assertNull($this->during('чужие слова', '42', forwarded: true));
        $goes[0] = null;
        self::assertNull($this->during('продолжай', '77'), 'nothing goes — the rule is off');
    }
}
