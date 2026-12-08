<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Messenger\IncomingCallback;
use OpenCCK\App\Agent\ContextMemory;
use OpenCCK\App\Agent\ConversationAudience;
use OpenCCK\App\Agent\MemoryRulesNotice;
use OpenCCK\App\Service\AgentOwnerDirectory;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryConversationRepository;
use OpenCCK\Test\Support\InMemoryMemoryRuleRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use Psr\Log\NullLogger;

/**
 * The notice of a change of the rules of a MEMORY.md: off — silent, nothing kept; on — the first look is the starting
 * point, a change is told with «Убрать», which puts the section back unless it changed again.
 *
 * spec: brief/memory.md#сообщение-об-изменении-правил
 */
final class MemoryRulesNoticeTest extends AsyncTestCase {
    private FakeSandbox $sandbox;
    private FakeMessenger $messenger;
    private InMemoryMemoryRuleRepository $rules;
    private InMemoryConversationRepository $conversations;
    private InMemoryMemberRepository $members;
    private Member $agentOwner;
    private bool $on = true;
    private MemoryRulesNotice $notice;

    protected function setUp(): void {
        parent::setUp();
        $this->sandbox = new FakeSandbox();
        $this->messenger = new FakeMessenger();
        $this->rules = new InMemoryMemoryRuleRepository();
        $this->conversations = new InMemoryConversationRepository();
        $this->members = new InMemoryMemberRepository();
        $this->agentOwner = $this->members->ensureAgentOwner('telegram', '100', 'Owner');
        $this->notice = new MemoryRulesNotice(
            new ContextMemory($this->sandbox, static fn(int $id): SandboxLimits => new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4), new InMemoryProjectRepository(), fn(): int => $this->agentOwner->id),
            $this->rules,
            $this->conversations,
            new ConversationAudience($this->conversations),
            $this->messenger,
            $this->members,
            new AgentOwnerDirectory($this->members, 'telegram', '100'),
            fn(): bool => $this->on,
            new NullLogger(),
        );
    }

    private function finished(int $conversationId): Run {
        return new Run(1, $conversationId, $this->agentOwner->id, null, 'm', \OpenCCK\Domain\Agent\RunStatus::Done, \OpenCCK\Domain\Agent\StopReason::Answered, new \OpenCCK\Domain\Agent\RunLimits(10, 1000, 60, 30));
    }

    private function write(string $text): void {
        $this->sandbox->files[$this->agentOwner->id]['MEMORY.md'] = $text;
    }

    public function testOffNothingIsToldNorKept(): void {
        $this->on = false;
        $chat = $this->conversations->openConversation($this->agentOwner->id, 'telegram', '100');
        $this->conversations->setPrivateChat($chat, true);
        $this->rules->keep('x', 'old');
        $this->write("## Правила\nкоротко");

        $this->notice->afterRun($this->finished($chat), $this->agentOwner);

        self::assertSame([], $this->messenger->texts('send'));
        self::assertSame([], $this->rules->snapshots, 'with the notice off nothing is kept');
    }

    public function testAChangeIsToldAndTakenBack(): void {
        $chat = $this->conversations->openConversation($this->agentOwner->id, 'telegram', '100');
        $this->conversations->setPrivateChat($chat, true);
        $this->write("## Правила\n- Отвечай коротко\n## Заметки\nдочь Аня");
        $this->notice->afterRun($this->finished($chat), $this->agentOwner);
        self::assertSame([], $this->messenger->texts('send'), 'the first look is the starting point');

        $this->write("## Правила\n- Отвечай коротко\n- Всегда по-английски\n## Заметки\nдочь Аня, сын Петя");
        $this->notice->afterRun($this->finished($chat), $this->agentOwner);

        $told = $this->messenger->texts('send');
        self::assertCount(1, $told);
        self::assertStringContainsString('+ - Всегда по-английски', $told[0]);
        $button = end($this->messenger->buttons)[0][0] ?? null;
        self::assertNotNull($button);

        $this->notice->handleCallback(new IncomingCallback('telegram', 'cb1', '100', '100', 'Owner', '1', $button->data, '7'));

        $file = $this->sandbox->files[$this->agentOwner->id]['MEMORY.md'] ?? '';
        self::assertStringContainsString('- Отвечай коротко', $file);
        self::assertStringNotContainsString('по-английски', $file, 'the rule is taken back');
        self::assertStringContainsString('сын Петя', $file, 'the notes stay as they are now');
    }

    public function testAnOldButtonDoesNotOverwriteANewerChange(): void {
        $chat = $this->conversations->openConversation($this->agentOwner->id, 'telegram', '100');
        $this->conversations->setPrivateChat($chat, true);
        $this->write("## Правила\n- Отвечай коротко");
        $this->notice->afterRun($this->finished($chat), $this->agentOwner);
        $this->write("## Правила\n- Отвечай подробно");
        $this->notice->afterRun($this->finished($chat), $this->agentOwner);
        $button = end($this->messenger->buttons)[0][0] ?? null;
        self::assertNotNull($button);
        $this->write("## Правила\n- Отвечай подробно\n- И с примерами");

        $this->notice->handleCallback(new IncomingCallback('telegram', 'cb1', '100', '100', 'Owner', '1', $button->data, '7'));

        self::assertStringContainsString('И с примерами', $this->sandbox->files[$this->agentOwner->id]['MEMORY.md'] ?? '');
        self::assertTrue(end($this->messenger->answers)[2] ?? false, 'told why, as an alert');
    }
}
