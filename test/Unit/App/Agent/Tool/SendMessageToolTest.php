<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ToolCall;
use Mercurius\Messenger\SendErrorKind;
use Mercurius\Messenger\SendResult;
use OpenCCK\App\Agent\Tool\Messaging\SendMessageTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryMessageRelayRepository;
use OpenCCK\Test\Support\ScriptedLlm;

/**
 * Personal messages to members: the agent writes to someone's private chat on a request, and their answer comes
 * back to the conversation that asked.
 */
final class SendMessageToolTest extends AsyncTestCase {
    private AgentStack $stack;
    private InMemoryMessageRelayRepository $relays;
    private SendMessageTool $tool;
    private Member $roman;

    private function stack(ScriptedLlm $llm): void {
        $this->stack = new AgentStack($llm);
        $this->relays = new InMemoryMessageRelayRepository();
        $this->stack->members->ensureAgentOwner('telegram', '42', 'Сергей Иванов');
        $roman = $this->stack->members->createVisitor('telegram', '77', 'Roman');
        $this->roman = $this->stack->members->decideVisitor($roman->id, Role::user(), MemberStatus::Active) ?? $roman;
        $ivan = $this->stack->members->createVisitor('telegram', '78', 'Сергей Петров');
        $this->stack->members->decideVisitor($ivan->id, Role::user(), MemberStatus::Active);
        $this->tool = new SendMessageTool($this->stack->members, $this->stack->messenger, $this->relays, 'telegram');
        $this->stack->registry->register($this->tool);
        $this->stack->useRelays($this->relays);
    }

    private function context(int $conversationId): ToolContext {
        $agentOwner = $this->stack->members->findByMessengerAccount('telegram', '42');
        self::assertNotNull($agentOwner);
        return new ToolContext(1, $conversationId, $agentOwner, new NullCancellation(), approved: true);
    }

    /** @return list<string> texts sent to the chat */
    private function sentTo(string $chatId): array {
        $texts = [];
        foreach ($this->stack->messenger->log as $entry) {
            if ($entry[0] === 'send' && $entry[1] === $chatId) {
                $texts[] = $entry[2];
            }
        }
        return $texts;
    }

    public function testWritingToSomeoneElseWaitsForTheAgentOwnerAndIsGrantedPerPerson(): void {
        $this->stack(new ScriptedLlm([]));

        self::assertSame(DangerClass::Irreversible, $this->tool->danger(['to' => 'Roman', 'text' => 'Как дела?']));
        self::assertSame('message:' . $this->roman->id, $this->tool->grantKey(['to' => 'roman', 'text' => 'x']));
        self::assertStringContainsString('Roman', $this->tool->describe(['to' => 'Roman', 'text' => 'Как дела?']));
        self::assertSame(DangerClass::Write, $this->tool->danger(['to' => 'owner', 'text' => 'Итоги']), 'writing to the owner is asked by nobody');
        self::assertNull($this->tool->grantKey(['to' => 'owner', 'text' => 'x']));
    }

    public function testTheMessageGoesToThePrivateChatWithWhoAskedForIt(): void {
        $this->stack(new ScriptedLlm([]));
        $conversation = $this->stack->conversations->openConversation(1, 'telegram', '-100', '');

        $result = $this->tool->execute(['to' => 'Roman', 'text' => 'Как дела?', 'expect_reply' => true], $this->context($conversation));

        self::assertFalse($result->isError, $result->content);
        $sent = $this->sentTo('77');
        self::assertCount(1, $sent);
        self::assertStringContainsString('Как дела?', $sent[0]);
        self::assertStringContainsString('Сергей', $sent[0], 'the recipient sees on whose request the agent writes');
        self::assertCount(1, $this->relays->relays);
    }

    public function testAPersonIsWrittenToInTheMessengerTheyUsedLastOrTheOneAskedFor(): void {
        \OpenCCK\App\Service\HomeMessenger::usePrefixes(['slack' => 'slack:']);
        try {
            $this->stack(new ScriptedLlm([]));
            $conversation = $this->stack->conversations->openConversation(1, 'telegram', '42', '');
            $this->stack->members->moveMessengerAccount('slack', 'U77', $this->roman->id);
            $this->stack->members->seen('slack', 'U77', new \DateTimeImmutable());

            $home = $this->tool->execute(['to' => 'Roman', 'text' => 'Где ты?', 'expect_reply' => false], $this->context($conversation));
            $asked = $this->tool->execute(['to' => 'Roman', 'text' => 'А в Telegram?', 'messenger' => 'telegram', 'expect_reply' => false], $this->context($conversation));
            // the agent sees where the message went: asked for Telegram, it would see Slack and send again
            self::assertStringContainsString('Slack', $home->content);
            self::assertStringContainsString('Telegram', $asked->content);
            $missing = $this->tool->execute(['to' => 'Roman', 'text' => 'А в WhatsApp?', 'messenger' => 'whatsapp'], $this->context($conversation));

            self::assertCount(1, $this->sentTo('slack:U77'), 'the messenger Roman wrote from last');
            self::assertCount(1, $this->sentTo('77'));
            self::assertTrue($missing->isError);
            self::assertStringContainsString('Whatsapp', $missing->content);
        } finally {
            \OpenCCK\App\Service\HomeMessenger::usePrefixes([]);
        }
    }

    public function testTheAnswerOfSomeoneElseComesBackUnlessToldNot(): void {
        $this->stack(new ScriptedLlm([]));
        $conversation = $this->stack->conversations->openConversation(1, 'telegram', '-100', '');

        $this->tool->execute(['to' => 'Roman', 'text' => 'Как дела?'], $this->context($conversation));
        self::assertCount(1, $this->relays->relays, 'a question to someone waits for their answer by default');

        $this->tool->execute(['to' => 'Сергей Петров', 'text' => 'К сведению', 'expect_reply' => false], $this->context($conversation));
        $this->tool->execute(['to' => 'owner', 'text' => 'Итоги'], $this->context($conversation));
        self::assertCount(1, $this->relays->relays, 'not when told so, and never for the owner: their chat is their own');
    }

    public function testAskingTheSamePersonAgainReplacesTheOldQuestion(): void {
        $this->stack(new ScriptedLlm([]));
        $conversation = $this->stack->conversations->openConversation(1, 'telegram', '-100', '');

        $this->tool->execute(['to' => 'Roman', 'text' => 'Как дела?'], $this->context($conversation));
        $this->tool->execute(['to' => 'Roman', 'text' => 'Как дела? (ещё раз)'], $this->context($conversation));

        self::assertCount(1, $this->relays->relays, 'one answer of Roman closes the question: a second open one would swallow his next message');
        self::assertSame('Как дела? (ещё раз)', array_values($this->relays->relays)[0]->question);
    }

    public function testAPersonIsFoundTheWayTheAgentShowsThem(): void {
        $this->stack(new ScriptedLlm([]));
        $conversation = $this->stack->conversations->openConversation(1, 'telegram', '42', '');

        foreach (['#' . $this->roman->id . ' · Roman', 'Roman (#' . $this->roman->id . ')', '#' . $this->roman->id] as $to) {
            self::assertFalse($this->tool->execute(['to' => $to, 'text' => 'x'], $this->context($conversation))->isError, $to);
        }
        self::assertCount(3, $this->sentTo('77'));
    }

    public function testANameMatchingSeveralPeopleIsAskedAgain(): void {
        $this->stack(new ScriptedLlm([]));
        $conversation = $this->stack->conversations->openConversation(1, 'telegram', '42', '');

        $result = $this->tool->execute(['to' => 'Сергей', 'text' => 'x'], $this->context($conversation));

        self::assertTrue($result->isError);
        self::assertStringContainsString('Сергей Петров', $result->content);
        self::assertSame([], $this->sentTo('78'));
    }

    public function testSomeoneWhoNeverWroteToTheBotCannotBeReached(): void {
        $this->stack(new ScriptedLlm([]));
        $conversation = $this->stack->conversations->openConversation(1, 'telegram', '42', '');
        $this->stack->messenger->sendResults[] = SendResult::failed(SendErrorKind::Forbidden, 'Forbidden: bot can\'t initiate conversation with a user');

        $result = $this->tool->execute(['to' => 'Roman', 'text' => 'x', 'expect_reply' => true], $this->context($conversation));

        self::assertTrue($result->isError);
        self::assertStringContainsString('/start', $result->content);
        self::assertSame([], $this->relays->relays, 'no answer is awaited from someone who got nothing');
    }

    public function testTheAnswerComesBackToTheConversationThatAsked(): void {
        $this->stack(new ScriptedLlm([
            ScriptedLlm::calls(new ToolCall('c1', 'send_message', '{"to":"Roman","text":"Как дела?","expect_reply":true}')),
            ScriptedLlm::text('Спросил Романа, жду ответа.'),
            ScriptedLlm::text('Роман ответил: пока тихо.'),
        ]));
        $this->stack->approvals->addGrant(1, 'message:' . $this->roman->id);

        $this->stack->say('спроси Романа, как дела, и ответь мне');
        $this->stack->scheduler->awaitIdle();
        $this->stack->say('Пока тихо', '77');
        $this->stack->scheduler->awaitIdle();

        self::assertCount(3, $this->stack->llm->requests, 'Roman\'s answer is not a run of his own: it goes back to the owner');
        $last = $this->stack->llm->requests[2]->messages;
        $final = end($last);
        self::assertNotFalse($final);
        $prompt = $final->content;
        self::assertStringContainsString('Пока тихо', $prompt);
        self::assertStringContainsString('Roman', $prompt);
        self::assertStringContainsString('<untrusted-data', $prompt, 'the answer is someone else\'s text');
        self::assertNotEmpty($this->sentTo('77'), 'Roman got the question');
        self::assertContains('Роман ответил: пока тихо.', $this->stack->messenger->texts('edit') + $this->sentTo('42'));
        self::assertNull($this->relays->takeOpen('telegram', '77', new \DateTimeImmutable('-1 day')), 'one answer per question');
        // spec: brief/agent-loop.md#запуск-начатый-внешними-данными — someone's answer is outside data: no saved grant in its run
        self::assertSame('relay', $this->stack->runs->find(2)?->outside);
    }

    public function testAnAnswerWithAFileBringsTheFile(): void {
        $this->stack(new ScriptedLlm([
            ScriptedLlm::calls(new ToolCall('c1', 'send_message', '{"to":"Roman","text":"Пришли отчёт","expect_reply":true}')),
            ScriptedLlm::text('Попросил Романа.'),
            ScriptedLlm::text('Отчёт от Романа получен.'),
        ]));
        $sandbox = new \OpenCCK\Test\Support\FakeSandbox();
        $this->stack->useRelays($this->relays, new \OpenCCK\App\Agent\Media\AttachmentIntake($this->stack->messenger, $sandbox, \OpenCCK\Infrastructure\Config\MediaSettings::fromEnv([]), new \DateTimeZone('+03:00')));
        $this->stack->approvals->addGrant(1, 'message:' . $this->roman->id);
        $this->stack->messenger->downloads['f9'] = 'итоги недели';

        $this->stack->say('попроси у Романа отчёт');
        $this->stack->scheduler->awaitIdle();
        $id = (string) random_int(1000, 9999);
        $this->stack->chat->handle(new \Mercurius\Messenger\IncomingMessage('telegram', '77', '77', 'roman', 'Roman', '', $id, null, true, new \DateTimeImmutable(), $id, attachments: [new \Mercurius\Messenger\Attachment(\Mercurius\Messenger\AttachmentKind::Document, 'f9', 'report.txt', null, 20)]));
        $this->stack->scheduler->awaitIdle();

        self::assertCount(3, $this->stack->llm->requests, 'a file without text is an answer too');
        $last = $this->stack->llm->requests[2]->messages;
        $prompt = end($last);
        self::assertNotFalse($prompt);
        self::assertStringContainsString('report.txt', $prompt->content);
        self::assertStringContainsString('итоги недели', $prompt->content);
    }

    public function testFilesGoToThePersonAfterTheText(): void {
        $this->stack(new ScriptedLlm([]));
        $sandbox = new \OpenCCK\Test\Support\FakeSandbox();
        $agentOwner = $this->stack->members->findByMessengerAccount('telegram', '42');
        self::assertNotNull($agentOwner);
        $sandbox->files[$agentOwner->id]['screenshots/qr.png'] = 'QRPNG';
        $tool = new SendMessageTool($this->stack->members, $this->stack->messenger, $this->relays, 'telegram', $sandbox);
        $conversation = $this->stack->conversations->openConversation(1, 'telegram', '42', '');
        $policy = new \OpenCCK\Domain\Agent\MemberPolicy(null, new \OpenCCK\Domain\Agent\RunLimits(30, 1000, 900, 120), new \OpenCCK\Domain\Agent\SandboxLimits(100, 10, 5, 1000, 1), true);
        $context = new ToolContext(1, $conversation, $agentOwner, new NullCancellation(), $policy, approved: true);

        $result = $tool->execute(['to' => 'Roman', 'text' => 'Отсканируй QR', 'files' => ['screenshots/qr.png'], 'expect_reply' => false], $context);

        self::assertFalse($result->isError, $result->content);
        self::assertCount(1, $this->sentTo('77'));
        self::assertSame([['77', 'qr.png', 'QRPNG']], $this->stack->messenger->files);
        self::assertTrue($tool->execute(['to' => 'Roman', 'text' => 'x', 'files' => ['none.png']], $context)->isError, 'a missing file stops the message before anything goes');
        self::assertCount(1, $this->sentTo('77'));
    }

    public function testAMessageGoesToAnApprovedGroupOrATopicOfAProjectOnARequest(): void {
        // spec: brief/channels.md#сообщение-в-группу-или-тему-по-просьбе
        $this->stack(new ScriptedLlm([]));
        $places = new \OpenCCK\App\Agent\Tool\Messaging\Recipients($this->stack->members, 'telegram');
        $places->usePlaces(static fn(): array => [
            ['chat' => '-100500', 'thread' => null, 'label' => 'DoorotarTV', 'names' => []],
            ['chat' => '-100500', 'thread' => '13', 'label' => 'DoorotarTV / Youtube', 'names' => ['Youtube']],
            ['chat' => '-100700', 'thread' => null, 'label' => 'Команда', 'names' => []],
            ['chat' => '-100800', 'thread' => null, 'label' => 'Футбол', 'names' => []],
        ]);
        $noted = [];
        $places->useRecorder(static function (string $chat, ?string $thread, string $what, Member $by) use (&$noted): void {
            $noted[] = [$chat, $thread, $what, $by->displayName];
        });
        $tool = new SendMessageTool($this->stack->members, $this->stack->messenger, $this->relays, 'telegram', null, null, $places);

        self::assertSame(DangerClass::Irreversible, $tool->danger(['to' => 'DoorotarTV', 'text' => 'hello world']), 'everyone there reads it: the owner sees it first');
        self::assertSame('message:place:-100500', $tool->grantKey(['to' => 'группа DoorotarTV', 'text' => 'x']));
        self::assertSame('message:place:-100500:13', $tool->grantKey(['to' => 'проект Youtube', 'text' => 'x']));
        self::assertSame('Футбол', $places->place('группа «Футбол»')['label'] ?? null);
        self::assertSame('Футбол', $places->place('фУТБОЛ')['label'] ?? null, 'the last letter is not a quotation mark');
        self::assertStringContainsString('DoorotarTV', $tool->describe(['to' => 'doorotartv', 'text' => 'hello world']));
        self::assertSame('message:' . $this->roman->id, $tool->grantKey(['to' => 'Roman', 'text' => 'x']), 'a person stays a person');

        // a topic as its number names it in the context of the chat
        foreach (['#13', 'Youtube #13', 'Youtube#13', 'DoorotarTV / Youtube#13', 'Youtube/13'] as $name) {
            self::assertSame('DoorotarTV / Youtube', $places->place($name)['label'] ?? null, $name);
        }
        self::assertNull($places->place('Команда #13'), 'the number and the name of different places are no place');

        $places->useChannels(static fn(): array => ['Футбол', 'Новости']);
        self::assertStringContainsString('public_channel_post', $tool->execute(['to' => 'футбол', 'text' => 'x'], $this->context(1))->content, 'a group and a channel of one title: neither is taken in silence');
        self::assertTrue($tool->execute(['to' => 'Новости', 'text' => 'x'], $this->context(1))->isError, 'a channel is written to by its own tool');
        self::assertSame([], $this->sentTo('-100800'));
        self::assertSame('Футбол', $places->place('группа Футбол')['label'] ?? null, 'the word before the name chooses the group');

        $sent = $tool->execute(['to' => 'DoorotarTV', 'text' => 'hello world'], $this->context(1));
        self::assertFalse($sent->isError, $sent->content);
        self::assertSame(['hello world'], $this->sentTo('-100500'), 'the owner speaks in their own name, with no header');
        self::assertSame([], $this->relays->relays, 'nobody\'s answer is waited for: the group answers in the group');

        $topic = $tool->execute(['to' => 'Youtube', 'text' => 'в тему'], $this->context(1));
        self::assertFalse($topic->isError, $topic->content);

        $guest = new ToolContext(2, 1, $this->roman, new NullCancellation(), approved: true);
        $tool->execute(['to' => 'Команда', 'text' => 'привет'], $guest);
        self::assertStringContainsString('Roman', $this->sentTo('-100700')[0], 'a request of someone else is shown as theirs');

        self::assertSame([['-100500', null, 'hello world', 'Сергей Иванов'], ['-100500', '13', 'в тему', 'Сергей Иванов'], ['-100700', null, 'привет', 'Roman']], $noted, 'what was sent is written into the conversation of the place');

        $unknown = $tool->execute(['to' => 'Нет такой', 'text' => 'x'], $this->context(1));
        self::assertTrue($unknown->isError);
        self::assertStringContainsString('DoorotarTV', $unknown->content, 'the refusal names the places');
        $several = $tool->execute(['to' => 'Doorotar', 'text' => 'x'], $this->context(1));
        self::assertTrue($several->isError);
        self::assertStringContainsString('DoorotarTV / Youtube', $several->content);
    }
}
