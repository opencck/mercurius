<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Mcp;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Messenger\IncomingCallback;
use OpenCCK\App\Mcp\McpElicitations;
use OpenCCK\Test\Support\FakeMessenger;

use function Amp\async;
use function Amp\delay;

/**
 * A server asks the owner of its entry: a card, a press, the answer of the protocol.
 *
 * spec: brief/skills-mcp.md#процессы-и-реестр-инструментов-по-контекстам — a request of the server for consent
 * ref: references/ssh-mcp/src/guard/elicitation.ts@e04ebf2:L43-L84 — the consent of ssh-mcp: confirm: boolean, action decides
 */
final class McpElicitationsTest extends AsyncTestCase {
    private FakeMessenger $messenger;

    protected function setUp(): void {
        parent::setUp();
        $this->messenger = new FakeMessenger();
    }

    /** member 7 answers in the private chat '700'; nobody in a project without a chat */
    private function elicitations(float $seconds = 5): McpElicitations {
        return new McpElicitations($this->messenger, static fn(string $context): ?array => match ($context) {
            'member:7' => ['700', 7],
            'owners' => ['owners', null],
            default => null,
        }, static fn(string $user): bool => $user === '100', $seconds);
    }

    /** @return array<string, mixed> */
    private static function consent(): array {
        return ['message' => "Confirm mutating command on \"prod\":\n\ntouch /tmp/x", 'requestedSchema' => ['type' => 'object', 'properties' => ['confirm' => ['type' => 'boolean', 'title' => 'Approve this command?']]]];
    }

    private function press(McpElicitations $e, string $action, string $user = '700', ?string $chat = null): void {
        $buttons = end($this->messenger->buttons);
        self::assertNotFalse($buttons, 'a card was sent');
        $data = $buttons[0][$action === 'a' ? 0 : 1]->data;
        $e->handleCallback(new IncomingCallback('telegram', 'c' . mt_rand(), $chat ?? $user, $user, null, '1', $data, 'u' . mt_rand()));
    }

    /** spec: brief/skills-mcp.md#процессы-и-реестр-инструментов-по-контекстам — the owners answer from their own chats */
    public function testAnAgentOwnerOfTheAgentAnswersTheCardOfTheSharedContext(): void {
        $e = $this->elicitations(0.3);
        $answer = async(fn(): array => $e->ask('owners', 'ssh', self::consent()));
        delay(0.01);

        $this->press($e, 'a', '800');
        $this->press($e, 'a', '100');

        self::assertSame(['action' => 'accept', 'content' => ['confirm' => true]], $answer->await(), 'a member who is not an owner decided nothing');
    }

    public function testAPressInAPrivateChatOfSlackIsTheMembersAndTheAgentOwners(): void {
        \OpenCCK\App\Service\HomeMessenger::usePrefixes(['slack' => 'slack:']);
        try {
            $e = new McpElicitations($this->messenger, static fn(string $context): ?array => match ($context) {
                'member:7' => ['slack:U7', 7],
                'owners' => ['owners', null],
                default => null,
            }, static fn(string $user): bool => $user === 'U100', 0.3);

            $member = async(fn(): array => $e->ask('member:7', 'ssh', self::consent()));
            delay(0.01);
            $data = end($this->messenger->buttons)[0][0]->data ?? '';
            $e->handleCallback(new IncomingCallback('slack', 'slack:1.1', 'slack:U7', 'U7', null, '1', $data, 'u1'));
            self::assertSame(['action' => 'accept', 'content' => ['confirm' => true]], $member->await());

            $agentOwners = async(fn(): array => $e->ask('owners', 'ssh', self::consent()));
            delay(0.01);
            $data = end($this->messenger->buttons)[0][0]->data ?? '';
            $e->handleCallback(new IncomingCallback('slack', 'slack:1.2', 'slack:U100', 'U100', null, '1', $data, 'u2'));
            self::assertSame(['action' => 'accept', 'content' => ['confirm' => true]], $agentOwners->await());
        } finally {
            \OpenCCK\App\Service\HomeMessenger::usePrefixes([]);
        }
    }

    public function testAPressInAGroupByTheMemberIsNotTaken(): void {
        $e = $this->elicitations(0.2);
        $answer = async(fn(): array => $e->ask('member:7', 'ssh', self::consent()));
        delay(0.01);
        $this->press($e, 'a', '700', '-100500');

        self::assertSame(['action' => 'cancel'], $answer->await(), 'the card is in the private chat');
    }

    /** the process ended: the card is closed, the server hears nothing more */
    public function testACardEndsWithItsSession(): void {
        $e = $this->elicitations();
        $session = new \Amp\DeferredCancellation();
        $answer = async(fn(): array => $e->ask('member:7', 'ssh', self::consent(), $session->getCancellation()));
        delay(0.01);
        $session->cancel();

        self::assertSame(['action' => 'cancel'], $answer->await());
        $this->press($e, 'a');
        self::assertContains(\Mercurius\I18n\t('mcp.elicit.decided'), array_column($this->messenger->answers, 1));
    }

    public function testAConsentIsACardAndAPressIsTheAnswer(): void {
        $e = $this->elicitations();
        $answer = async(fn(): array => $e->ask('member:7', 'ssh', self::consent()));
        delay(0.01);

        self::assertStringContainsString('touch /tmp/x', implode("\n", $this->messenger->texts('send')));
        $this->press($e, 'a');

        self::assertSame(['action' => 'accept', 'content' => ['confirm' => true]], $answer->await());
    }

    public function testARefusalIsDecline(): void {
        $e = $this->elicitations();
        $answer = async(fn(): array => $e->ask('member:7', 'ssh', self::consent()));
        delay(0.01);
        $this->press($e, 'd');

        self::assertSame(['action' => 'decline'], $answer->await());
    }

    public function testAnotherPersonsPressDecidesNothing(): void {
        $e = $this->elicitations(0.2);
        $answer = async(fn(): array => $e->ask('member:7', 'ssh', self::consent()));
        delay(0.01);
        $this->press($e, 'a', '800');

        self::assertSame(['action' => 'cancel'], $answer->await(), 'not answered: the time ran out');
    }

    public function testAFormBeyondAYesOrNoAndNobodyToAskAreDeclined(): void {
        $e = $this->elicitations();
        $form = ['message' => 'Your password', 'requestedSchema' => ['type' => 'object', 'properties' => ['password' => ['type' => 'string']]]];

        self::assertSame(['action' => 'decline'], $e->ask('member:7', 'ssh', $form), 'a secret is never typed into a card');
        self::assertSame(['action' => 'decline'], $e->ask('project:5', 'ssh', self::consent()), 'nobody to ask');
        self::assertSame([], $this->messenger->texts('send'));
    }

    public function testAnUnansweredCardIsCancel(): void {
        self::assertSame(['action' => 'cancel'], $this->elicitations(0.05)->ask('member:7', 'ssh', self::consent()));
    }
}
