<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use Mercurius\Messenger\ParseMode;
use OpenCCK\App\Service\ChatService;
use OpenCCK\App\Service\VisitorService;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\ScriptedLlm;

final class ChatServiceTest extends AsyncTestCase {
    public function testVisitorWaitsForTheAgentOwnerWithoutCallingTheModel(): void {
        $stack = new AgentStack();
        $stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $stack->say('привет', '99');
        $stack->scheduler->awaitIdle();

        self::assertContains(\Mercurius\I18n\t(VisitorService::WAITING), $stack->messenger->texts('send'));
        self::assertSame([], $stack->llm->requests);
    }

    public function testNonTextMessageGetsAHint(): void {
        $stack = new AgentStack();
        $stack->say('  ');

        self::assertSame([\Mercurius\I18n\t(ChatService::NOT_TEXT)], $stack->messenger->texts('send'));
    }

    /** spec: brief/channels.md#ответ-на-команду-в-теме — the answer to a command stays in the topic the command came from */
    public function testACommandIsAnsweredInItsTopic(): void {
        $stack = new AgentStack();
        $command = static fn(?string $thread, bool $own, bool $private = false): \Mercurius\Messenger\IncomingMessage => new \Mercurius\Messenger\IncomingMessage(
            'telegram', $private ? '42' : '-100500', '42', 'u42', 'Owner', '/start', '7', null, $private, new \DateTimeImmutable(), bin2hex(random_bytes(4)), $thread, threadIsConversation: $own,
        );

        $stack->chat->handle($command('189', true));
        $stack->chat->handle($command('55', false));
        $stack->chat->handle($command(null, false, true));

        self::assertSame(['189', null, null], $stack->messenger->threads);
    }

    /** spec: brief/channels.md#ответ-на-сообщение-агента — the agent reads what a reply answers, found by its message */
    public function testAReplyToWhatTheBotSentOnARequestBringsItsText(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('ок')]));
        $sent = new \OpenCCK\Test\Support\InMemorySentTextRepository();
        $sent->put('telegram', '42', '50', 'Иван просил передать: встреча в пять');
        $stack->chat->useReplied(new \OpenCCK\App\Service\RepliedLookup($sent, new \OpenCCK\Test\Support\InMemoryAppMessageRepository(), '', new \Psr\Log\NullLogger()));

        $stack->chat->handle(new \Mercurius\Messenger\IncomingMessage(
            'telegram', '42', '42', 'u42', 'Owner', 'ответь ему тоже', '55', '50', true, new \DateTimeImmutable(), 'u55',
            replied: new \Mercurius\Messenger\RepliedMessage('50', '', 'Bot', null),
        ));
        $stack->scheduler->awaitIdle();

        $asked = implode("\n", array_map(static fn($m) => $m->content, $stack->llm->requests[0]->messages));
        self::assertStringContainsString('«Иван просил передать: встреча в пять»', $asked);
        self::assertStringEndsWith('ответь ему тоже', $asked);
    }

    public function testStartGreets(): void {
        $stack = new AgentStack();
        $stack->say('/start');

        self::assertSame([\Mercurius\I18n\t(ChatService::GREETING)], $stack->messenger->texts('send'));
        self::assertSame([], $stack->llm->requests);
    }

    public function testACommandAddressedToTheBotIsTheCommand(): void {
        $stack = new AgentStack();
        $stack->say('/start@mercurius_bot');

        self::assertSame([\Mercurius\I18n\t(ChatService::GREETING)], $stack->messenger->texts('send'));
        self::assertSame([], $stack->llm->requests);
    }

    public function testEveryMessageOfAPersonMarksTheAccountItCameFrom(): void {
        $stack = new AgentStack();
        $seen = [];
        $stack->chat->useSeen(static function (string $messenger, string $user) use (&$seen): void {
            $seen[] = $messenger . ':' . $user;
        });

        $stack->say('/start');
        $stack->sayInGroup('привет всем', '77');

        self::assertSame(['telegram:42', 'telegram:77'], $seen);
    }

    public function testStartInSlackSaysHowToTypeACommand(): void {
        $stack = new AgentStack();
        $stack->say('/start');
        $agentOwner = $stack->members->findByMessengerAccount('telegram', '42');
        self::assertNotNull($agentOwner);
        $stack->members->bindMessengerAccount($agentOwner->id, 'slack', 'U42');

        $stack->chat->handle(new \Mercurius\Messenger\IncomingMessage('slack', 'slack:D1', 'U42', 'owner', 'Owner', '/start', '1', null, true, new \DateTimeImmutable(), '1'));

        $texts = $stack->messenger->texts('send');
        self::assertSame(\Mercurius\I18n\t(ChatService::GREETING), $texts[0]);
        self::assertSame(\Mercurius\I18n\t(ChatService::GREETING) . "\n\n" . \Mercurius\I18n\t('chat.slack_commands'), end($texts));
    }

    public function testACodeForClaudeNeverReachesTheModelWhereTheModuleIsOff(): void {
        $stack = new AgentStack();
        $stack->say('/claude code secret-sign-in-code');
        $stack->scheduler->awaitIdle();

        self::assertSame([\Mercurius\I18n\t('claude.module_off')], $stack->messenger->texts('send'));
        self::assertSame([], $stack->llm->requests);
        self::assertCount(1, $stack->messenger->deleted, 'the message with the code leaves the chat');
    }

    /** spec: brief/models.md#команда-gemini — the key leaves the chat and never reaches the model or the history */
    public function testAGeminiKeyIsTakenFromTheAgentOwnerInAPrivateChatAndLeavesTheChat(): void {
        $key = 'AQ.test-key-0123456789abcdefghij';
        $stack = new AgentStack();
        $stack->say('/gemini ' . $key);
        $stack->scheduler->awaitIdle();
        self::assertSame([], $stack->llm->requests, 'a key never reaches the model, also where the command is not set up');
        self::assertCount(1, $stack->messenger->deleted);

        /** @var \ArrayObject<int, string> $taken */
        $taken = new \ArrayObject();
        $stack->chat->useGemini(new \OpenCCK\App\Service\GeminiCommands(
            static fn(string $k): int => 3,
            static function (\OpenCCK\Domain\Entity\Member $by, string $k) use ($taken): void {
                $taken->append($by->id . ':' . $k);
            },
            static fn(\OpenCCK\Domain\Entity\Member $by, string $k): null => null,
            null,
            static fn(): array => ['connected' => false, 'stored' => false, 'mcp' => null],
        ));
        $agentOwner = $stack->members->findByMessengerAccount('telegram', '42');
        self::assertNotNull($agentOwner);

        $stack->chat->handle(new \Mercurius\Messenger\IncomingMessage('telegram', '-100500', '42', 'owner', 'Owner', '/gemini ' . $key, '7', null, false, new \DateTimeImmutable(), '7'));
        self::assertSame([], $taken->getArrayCopy(), 'not in a group');
        self::assertCount(2, $stack->messenger->deleted, 'and the key leaves the group too');

        $stack->say('/gemini ' . $key);
        $stack->scheduler->awaitIdle();
        self::assertSame([$agentOwner->id . ':' . $key], $taken->getArrayCopy());
        self::assertSame([], $stack->llm->requests);
        foreach ($stack->messenger->texts('send') as $text) {
            self::assertStringNotContainsString($key, $text);
        }
    }

    public function testACodeOnTheNextLineOrAfterATabStaysWithTheCommand(): void {
        foreach (["/claude code\nsecret-sign-in-code", "/claude\tcode secret-sign-in-code", "/claude@SomeBot code secret-sign-in-code", "/new\n/claude code\n  secret-sign-in-code"] as $text) {
            $stack = new AgentStack();
            $stack->say($text);
            $stack->scheduler->awaitIdle();

            self::assertContains(\Mercurius\I18n\t('claude.module_off'), $stack->messenger->texts('send'), $text);
            self::assertSame([], $stack->llm->requests, 'the code never reaches the model: ' . $text);
            self::assertNotSame([], $stack->messenger->deleted, $text);
        }
    }

    public function testNewCommandStartsAFreshConversation(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('один'), ScriptedLlm::text('два')]));
        // spec: brief/client-app.md#расход-беседы — the header of the chat is told to be read again
        $renewed = new \ArrayObject();
        $stack->chat->useRenewed(static function (string ...$where) use ($renewed): void {
            $renewed->append($where);
        });
        $stack->say('первый');
        $stack->scheduler->awaitIdle();
        self::assertCount(0, $renewed);
        $stack->say('/new');
        $stack->say('второй');
        self::assertSame([['telegram', '42', '']], $renewed->getArrayCopy());
        $stack->scheduler->awaitIdle();

        self::assertContains(\Mercurius\I18n\t(ChatService::NEW_CONVERSATION), $stack->messenger->texts('send'));
        $messages = $stack->llm->requests[1]->messages;
        self::assertCount(2, $messages);
        self::assertSame('второй', $messages[1]->content);
    }

    public function testHistoryOfEarlierRunsIsSent(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('ответ 1'), ScriptedLlm::text('ответ 2')]));
        $stack->say('вопрос 1');
        $stack->scheduler->awaitIdle();
        $stack->say('вопрос 2');
        $stack->scheduler->awaitIdle();

        self::assertSame(['вопрос 1', 'ответ 1', 'вопрос 2'], array_map(static fn($m) => $m->content, array_slice($stack->llm->requests[1]->messages, 1)));
    }

    public function testAnEnglishAgentAnswersInEnglish(): void {
        \Mercurius\I18n\Lang::use(new \Mercurius\I18n\CatalogTranslator('en', \Mercurius\I18n\Catalogs::bundled()));
        try {
            $stack = new AgentStack();
            $stack->say('/stop');

            self::assertSame(['Nothing is running right now.'], $stack->messenger->texts('send'));
        } finally {
            \Mercurius\I18n\Lang::reset();
        }
    }

    public function testTheLanguageSettingTakesOnlyKnownLanguages(): void {
        self::assertNull(\OpenCCK\App\Settings\SettingsCatalog::problem('AGENT_LANGUAGE', 'en'));
        self::assertNotNull(\OpenCCK\App\Settings\SettingsCatalog::problem('AGENT_LANGUAGE', 'de'));
    }

    /** spec: brief/client-app.md#вход-в-клиентское-приложение — a line to sign in to the client app, in a private chat */
    public function testAppGivesTheSenderASignInLineInAPrivateChatOnly(): void {
        $stack = new AgentStack();
        $asked = [];
        $stack->chat->useAppInvite(static function (\OpenCCK\Domain\Entity\Member $m) use (&$asked): string {
            $asked[] = $m->id;
            return 'mdc1.line';
        });

        $stack->say('/app');
        $stack->sayInGroup('/app');

        $sent = $stack->messenger->texts('send');
        self::assertCount(1, $asked, 'a group gets no line');
        self::assertStringContainsString('mdc1.line', $sent[0] ?? '');
        self::assertStringNotContainsString('mdc1.line', (string) end($sent));
    }

    public function testStopWhenIdle(): void {
        $stack = new AgentStack();
        $stack->say('/stop');

        self::assertSame([\Mercurius\I18n\t(ChatService::NOTHING_TO_STOP)], $stack->messenger->texts('send'));
    }

    public function testModelFailureIsReported(): void {
        $stack = new AgentStack(new ScriptedLlm([new LlmException(ErrorKind::Network, 'down'), new LlmException(ErrorKind::Network, 'down')]));
        $stack->say('привет');
        $stack->scheduler->awaitIdle();

        $edits = $stack->messenger->texts('edit');
        self::assertStringContainsString('Остановлено: модель недоступна.', (string) end($edits));
        self::assertSame('network', $stack->calls->calls[0]->errorKind);
    }

    public function testModelAnswerIsMarkdownAndServiceTextsArePlain(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('**жирный**')]));
        $stack->say('/start');
        $stack->say('привет');
        $stack->scheduler->awaitIdle();

        self::assertContains(['send', \Mercurius\I18n\t(ChatService::GREETING), ParseMode::Plain], $stack->messenger->modes);
        self::assertContains(['edit', '**жирный**', ParseMode::Markdown], $stack->messenger->modes);
    }
    /** spec: brief/client-app.md#вход-в-клиентское-приложение — a link to the bot opened in a private chat */
    public function testASignInLinkShowsTheCardToAMemberAndTheVisitorPathToAnUnknownPerson(): void {
        $stack = new AgentStack();
        $stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $login = new \OpenCCK\App\Api\BotLogin('mercurius_bot', $stack->members, new \OpenCCK\App\Machine\EnrollCode(new \OpenCCK\Test\Support\InMemoryMachineRepository()), $stack->messenger, 'SHA256:' . str_repeat('5', 64), static fn(): int => time());
        $stack->chat->useBotLogin($login);
        $started = $login->start(json_encode(['key' => \Mercurius\Device\DeviceKey::generate()->publicKey, 'device' => 'Phone'], JSON_THROW_ON_ERROR), '203.0.113.1')[1];
        $link = $started['link'];
        self::assertIsString($link);
        self::assertIsInt($started['digits']);
        $payload = substr($link, (int) strpos($link, '?start=') + 7);

        $stack->say('/start ' . $payload, '99');
        $texts = $stack->messenger->texts('send');
        self::assertContains(\Mercurius\I18n\t(VisitorService::WAITING) . "\n\n" . \Mercurius\I18n\t('login.after_admission'), $texts);
        self::assertNotNull($stack->members->findByMessengerAccount('telegram', '99'), 'the unknown person became a visitor waiting for the agent owner');
        foreach ($texts as $text) {
            self::assertStringNotContainsString($payload, $text, 'the token never reaches the visitor card');
        }

        $stack->say('/start ' . $payload);
        $texts = $stack->messenger->texts('send');
        self::assertStringContainsString('Phone', (string) end($texts));
        self::assertNotContains(\Mercurius\I18n\t(ChatService::GREETING), $texts);

        // the agent owner answers the card by typing the number; the digits do not reach the agent
        $stack->say((string) $started['digits']);
        $stack->scheduler->awaitIdle();
        self::assertContains(\Mercurius\I18n\t('login.approved'), $stack->messenger->texts('send'));
        self::assertSame([], $stack->llm->requests);
    }
}
