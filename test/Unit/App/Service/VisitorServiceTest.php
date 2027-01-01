<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Service\ChatService;
use OpenCCK\App\Service\VisitorService;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\FakeTool;
use OpenCCK\Test\Support\ScriptedLlm;

/**
 * A visitor writes: they wait, the owner gets one card and decides; /permissions lists saved grants.
 */
final class VisitorServiceTest extends AsyncTestCase {
    private AgentStack $stack;

    protected function setUp(): void {
        parent::setUp();
        // roles are kept by the class: another test may have left its own
        \OpenCCK\Domain\Entity\Role::reset();
        $this->stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('Здравствуйте!')]));
        $this->stack->registry->register(new FakeTool('read'));
        // The owner exists before any visitor writes.
        $this->stack->members->ensureAgentOwner('telegram', '42', 'Owner');
    }

    /** @return list<string> */
    private function cards(): array {
        return array_values(array_filter($this->stack->messenger->texts('send'), static fn(string $t): bool => str_starts_with($t, 'Новый собеседник')));
    }

    /** @return list<string> data of the buttons on the last message that has any */
    private function lastButtons(): array {
        $data = [];
        foreach ($this->stack->messenger->buttons as $rows) {
            if ($rows === []) {
                continue;
            }
            $data = [];
            foreach ($rows as $row) {
                foreach ($row as $button) {
                    $data[] = $button->data;
                }
            }
        }
        self::assertNotSame([], $data);
        return $data;
    }

    public function testVisitorWaitsAndTheAgentOwnerGetsACard(): void {
        $this->stack->say('привет, я Вася', '99');
        $this->stack->scheduler->awaitIdle();

        self::assertCount(1, $this->cards());
        self::assertStringContainsString('привет, я Вася', $this->cards()[0]);
        self::assertTrue($this->stack->messenger->previewOff('привет, я Вася'), 'a link of a visitor is not opened by Telegram in the card');
        self::assertSame(['pv:2:u', 'pv:2:t', 'pv:2:r'], $this->lastButtons(), 'the roles in their order without an owner role, then refusal');
        self::assertContains(\Mercurius\I18n\t(VisitorService::WAITING), $this->stack->messenger->texts('send'));
        self::assertSame([], $this->stack->llm->requests);
        self::assertSame(MemberStatus::Pending, $this->stack->members->find(2)?->status);
    }

    public function testACardTheMessengerDidNotTakeIsSentAgain(): void {
        $this->stack->messenger->sendResults = [\Mercurius\Messenger\SendResult::failed(\Mercurius\Messenger\SendErrorKind::Transient, 'Allowed transfer timeout exceeded')];

        $this->stack->say('привет, я Роман', '99');
        $this->stack->scheduler->awaitIdle();

        self::assertCount(1, $this->cards(), 'a timeout of Telegram does not lose the card');
    }

    public function testSecondMessageBeforeTheDecisionSendsNoSecondCard(): void {
        $this->stack->say('привет', '99');
        $this->stack->say('ау?', '99');
        $this->stack->scheduler->awaitIdle();

        self::assertCount(1, $this->cards());
        self::assertSame([], $this->stack->llm->requests);
    }

    public function testTalkLetsTheVisitorChatWithoutTools(): void {
        $this->stack->say('привет', '99');
        $this->stack->press('pv:2:t');
        $this->stack->say('расскажи о себе', '99');
        $this->stack->scheduler->awaitIdle();

        $visitor = $this->stack->members->find(2);
        self::assertNotNull($visitor);
        self::assertSame(Role::reader(), $visitor->role);
        self::assertSame(MemberStatus::Active, $visitor->status);
        self::assertCount(1, $this->stack->llm->requests);
        self::assertSame([], $this->stack->llm->requests[0]->tools);
        self::assertSame('Разговор разрешён.', $this->stack->messenger->answers[0][1]);
        self::assertStringContainsString('Разговор разрешён', implode("\n", $this->stack->messenger->texts('edit')));
    }

    public function testAnOldAdminButtonMakesNobodyAnAgentOwner(): void {
        // spec: brief/members.md#свои-роли — an owner is added only by /owner; a card sent before still carries :a
        $this->stack->say('привет', '99');
        $this->stack->press('pv:2:a');
        $this->stack->press('pv:2=admin');

        self::assertFalse($this->stack->members->find(2)?->isAgentOwner());
        self::assertSame([MemberStatus::Pending], array_values(array_map(static fn(\OpenCCK\Domain\Entity\Member $m): MemberStatus => $m->status, array_filter($this->stack->members->all(), static fn(\OpenCCK\Domain\Entity\Member $m): bool => $m->id === 2))));
        $this->stack->press('pv:2:u');
        self::assertSame(Role::user(), $this->stack->members->find(2)?->role);
    }

    public function testTheCardOffersTheAgentOwnersOwnRolesAndThePressGivesOne(): void {
        // spec: brief/members.md#свои-роли
        Role::define('trader', 'Трейдер', 15, [\OpenCCK\Domain\Entity\Permission::Tools]);
        try {
            $this->stack->say('привет', '99');
            self::assertSame(['pv:2=trader', 'pv:2:u', 'pv:2:t', 'pv:2:r'], $this->lastButtons());
            $this->stack->press('pv:2=trader');
            self::assertSame(Role::of('trader'), $this->stack->members->find(2)?->role);
            $this->stack->press('pv:2=owner');
            self::assertSame(Role::of('trader'), $this->stack->members->find(2)?->role, 'decided once, and never the owner');
        } finally {
            Role::reset();
        }
    }

    public function testAHolderOfTheAdmitPowerGetsTheCardAndDecidesWithinTheirPowers(): void {
        // spec: brief/members.md#свои-роли
        Role::define('gate', 'Привратник', 15, [\OpenCCK\Domain\Entity\Permission::Pair, \OpenCCK\Domain\Entity\Permission::Tools]);
        try {
            $this->stack->members->put(new \OpenCCK\Domain\Entity\Member(7, \OpenCCK\Domain\Entity\MemberType::Human, Role::of('gate'), 'Привратник', MemberStatus::Active), 'telegram', '77');
            $this->stack->members->put(new \OpenCCK\Domain\Entity\Member(6, \OpenCCK\Domain\Entity\MemberType::Human, Role::user(), 'Пользователь', MemberStatus::Active), 'telegram', '66');
            $this->stack->say('привет', '99');
            $visitor = $this->stack->members->findByMessengerAccount('telegram', '99');
            self::assertNotNull($visitor);

            $toGate = array_filter($this->stack->messenger->log, static fn(array $e): bool => $e[0] === 'send' && $e[1] === '77' && str_starts_with($e[2], 'Новый собеседник'));
            self::assertCount(1, $toGate, 'the holder of the permission gets the card too');

            $this->stack->press(sprintf('pv:%d:a', $visitor->id), '77');
            $this->stack->press(sprintf('pv:%d:u', $visitor->id), '66');
            self::assertSame(MemberStatus::Pending, $this->stack->members->find($visitor->id)?->status, 'no role above their own, no press without the permission');

            $this->stack->press(sprintf('pv:%d:t', $visitor->id), '77');
            self::assertSame([Role::reader(), MemberStatus::Active], [$this->stack->members->find($visitor->id)?->role, $this->stack->members->find($visitor->id)?->status]);
        } finally {
            Role::reset();
        }
    }

    public function testRejectedVisitorIsRefusedWithoutTheModel(): void {
        $this->stack->say('привет', '99');
        $this->stack->press('pv:2:r');
        $this->stack->say('ну пожалуйста', '99');
        $this->stack->scheduler->awaitIdle();

        self::assertSame(MemberStatus::Rejected, $this->stack->members->find(2)?->status);
        self::assertContains(\Mercurius\I18n\t(ChatService::REFUSAL), $this->stack->messenger->texts('send'));
        self::assertSame([], $this->stack->llm->requests);
    }

    public function testSecondDecisionIsAlreadyDecided(): void {
        $this->stack->say('привет', '99');
        $this->stack->press('pv:2:r');
        $this->stack->press('pv:2:a');

        self::assertSame('Уже решено.', $this->stack->messenger->answers[1][1]);
        self::assertSame(MemberStatus::Rejected, $this->stack->members->find(2)?->status);
    }

    public function testPermissionsListsGrantsAndRevokes(): void {
        $this->stack->approvals->addGrant(1, 'git-push:origin');

        $this->stack->say('/permissions');
        self::assertStringContainsString('git-push:origin', implode("\n", $this->stack->messenger->texts('send')));
        self::assertSame(['pg:r:1::0'], $this->lastButtons());

        $this->stack->press('pg:r:1::0');
        self::assertFalse($this->stack->approvals->hasGrant(1, 'git-push:origin'));
        self::assertSame('Отозвано.', $this->stack->messenger->answers[0][1]);
        self::assertSame([], $this->stack->llm->requests);
        // spec: brief/agent-loop.md#список-разрешений — the list is updated after a revoke
        $edited = $this->stack->messenger->texts('edit');
        self::assertNotSame([], $edited, 'the message of the list changes');
        self::assertStringNotContainsString('git-push:origin', (string) end($edited));
    }

    public function testPermissionsWithNoGrantsSaysSo(): void {
        $this->stack->say('/permissions');

        self::assertSame([\Mercurius\I18n\t(ChatService::NO_GRANTS)], $this->stack->messenger->texts('send'));
    }

    public function testPermissionsIsForTheAgentOwnerOnly(): void {
        $this->stack->say('привет', '99');
        $this->stack->press('pv:2:u');
        $this->stack->say('/permissions', '99');

        self::assertContains(\Mercurius\I18n\t(ChatService::AGENT_OWNER_ONLY), $this->stack->messenger->texts('send'));
        self::assertSame([], $this->stack->llm->requests);
    }

    /** @return list<string> texts sent to one chat */
    private function sentTo(string $chatId): array {
        $texts = [];
        foreach ($this->stack->messenger->log as [$action, $chat, $text]) {
            if ($action === 'send' && $chat === $chatId) {
                $texts[] = $text;
            }
        }
        return $texts;
    }

    public function testVisitorIsToldWhenLetIn(): void {
        $this->stack->say('привет', '99');
        $this->stack->press('pv:2:u');

        self::assertContains(\Mercurius\I18n\t(VisitorService::LET_IN_USER), $this->sentTo('99'));
    }

    public function testVisitorIsToldWhenAllowedToTalk(): void {
        $this->stack->say('привет', '99');
        $this->stack->press('pv:2:t');

        self::assertContains(\Mercurius\I18n\t(VisitorService::LET_IN_TALK), $this->sentTo('99'));
    }

    public function testAVisitorOfAnotherMessengerIsToldInTheirOwnChat(): void {
        // spec: brief/members.md#новый-посетитель — the owner presses in Telegram, the visitor wrote from Slack
        \OpenCCK\App\Service\HomeMessenger::usePrefixes(['slack' => 'slack:']);
        try {
            $this->stack->chat->handle(new \Mercurius\Messenger\IncomingMessage('slack', 'slack:U99', 'U99', 'vasya', 'Вася', 'привет', '7', null, true, new \DateTimeImmutable(), '7'));
            $this->stack->press('pv:2:u');

            self::assertContains(\Mercurius\I18n\t(VisitorService::LET_IN_USER), $this->sentTo('slack:U99'));
        } finally {
            \OpenCCK\App\Service\HomeMessenger::usePrefixes([]);
        }
    }

    public function testAHolderOfTheAdmitPowerInSlackGetsTheCardInTheirSlackChat(): void {
        // spec: brief/members.md#свои-роли
        \OpenCCK\App\Service\HomeMessenger::usePrefixes(['slack' => 'slack:']);
        Role::define('gate', 'Привратник', 15, [\OpenCCK\Domain\Entity\Permission::Pair]);
        try {
            $this->stack->members->put(new \OpenCCK\Domain\Entity\Member(7, \OpenCCK\Domain\Entity\MemberType::Human, Role::of('gate'), 'Привратник', MemberStatus::Active), 'slack', 'U77');
            $this->stack->chat->handle(new \Mercurius\Messenger\IncomingMessage('slack', 'slack:U99', 'U99', 'vasya', 'Вася', 'привет', '7', null, true, new \DateTimeImmutable(), '7'));

            self::assertNotSame([], array_filter($this->sentTo('slack:U77'), static fn(string $t): bool => str_starts_with($t, 'Новый собеседник')));
        } finally {
            Role::reset();
            \OpenCCK\App\Service\HomeMessenger::usePrefixes([]);
        }
    }

    public function testRefusedVisitorIsNotToldAnything(): void {
        $this->stack->say('привет', '99');
        $before = count($this->stack->messenger->log);
        $this->stack->press('pv:2:r');

        self::assertSame([], array_filter(array_slice($this->stack->messenger->log, $before), static fn(array $e): bool => $e[0] === 'send'));
    }
}
