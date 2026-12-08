<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Mercurius\Messenger\IncomingCallback;
use OpenCCK\App\Service\AccountLinks;
use OpenCCK\App\Service\HomeMessenger;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryAccountLinkRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryMemberMerge;
use PHPUnit\Framework\TestCase;

use function Mercurius\I18n\t;

/**
 * spec: brief/participants.md#связь-аккаунтов
 */
final class AccountLinksTest extends TestCase {
    private InMemoryMemberRepository $members;
    private InMemoryAccountLinkRepository $store;
    private InMemoryMemberMerge $merge;
    private FakeMessenger $messenger;
    private AccountLinks $links;
    /** @var array<int, string> */
    private array $memory = [];

    protected function setUp(): void {
        HomeMessenger::usePrefixes(['ws' => 'ws:']);
        $this->members = new InMemoryMemberRepository();
        $this->store = new InMemoryAccountLinkRepository();
        $this->merge = new InMemoryMemberMerge($this->members);
        $this->messenger = new FakeMessenger();
        $this->links = new AccountLinks(
            $this->members, $this->store, $this->merge, $this->messenger, 'owners',
            fn(int $id): string => $this->memory[$id] ?? '',
            function (int $id, string $text): void {
                $this->memory[$id] = ($this->memory[$id] ?? '') . $text;
            },
        );
    }

    protected function tearDown(): void {
        HomeMessenger::usePrefixes([]);
    }

    private function person(string $messenger, string $id, string $name, ?Role $role = null): Member {
        $visitor = $this->members->createVisitor($messenger, $id, $name);
        return $this->members->setRole($visitor->id, $role ?? Role::user(), MemberStatus::Active) ?? $visitor;
    }

    private function code(Member $sender): string {
        $text = $this->links->issue($sender);
        self::assertSame(1, preg_match('/[' . AccountLinks::ALPHABET . ']{8}/', $text, $m), $text);
        return $m[0] ?? '';
    }

    public function testACodeLinksANewMessengerAccount(): void {
        $anna = $this->person('telegram', '10', 'Анна');

        $answer = $this->links->redeem('ws', 'w1', 'Анна', strtolower($this->code($anna)));

        self::assertSame(sprintf(t('link.linked'), 'WebSocket API'), $answer);
        self::assertSame(['telegram' => '10', 'ws' => 'w1'], $this->members->messengerAccounts($anna->id));
        self::assertContains(['send', '10', $answer], $this->messenger->log, 'told in the other messenger');
        self::assertSame('link', $this->store->journal[0][1]);
    }

    public function testACodeMergesAnotherMember(): void {
        $anna = $this->person('telegram', '10', 'Анна', Role::reader());
        $other = $this->person('ws', 'w1', 'Анна в WS', Role::user());
        $this->memory[$other->id] = 'любит чай';

        $answer = $this->links->redeem('ws', 'w1', null, $this->code($anna));

        self::assertSame(sprintf(t('link.merged'), 'WebSocket API', 'Анна в WS'), $answer);
        self::assertSame([[$other->id, $anna->id]], $this->merge->merged);
        self::assertNull($this->members->find($other->id));
        self::assertSame('user', $this->members->find($anna->id)?->role->value, 'the higher role stays');
        self::assertStringContainsString('любит чай', $this->memory[$anna->id] ?? '');
    }

    public function testACodeIsUsedOnce(): void {
        $anna = $this->person('telegram', '10', 'Анна');
        $code = $this->code($anna);
        $this->links->redeem('ws', 'w1', null, $code);

        self::assertSame(t('link.bad_code'), $this->links->redeem('ws', 'w2', null, $code));
    }

    public function testANewCodeCancelsTheOld(): void {
        $anna = $this->person('telegram', '10', 'Анна');
        $old = $this->code($anna);
        $this->code($anna);

        self::assertSame(t('link.bad_code'), $this->links->redeem('ws', 'w1', null, $old));
    }

    public function testAnExpiredCodeDoesNotWork(): void {
        $anna = $this->person('telegram', '10', 'Анна');
        $code = $this->code($anna);
        $this->store->now = time() + AccountLinks::TTL + 1;

        self::assertSame(t('link.bad_code'), $this->links->redeem('ws', 'w1', null, $code));
    }

    public function testFiveAttemptsAnHour(): void {
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(t('link.bad_code'), $this->links->redeem('ws', 'w1', null, 'AAAAAAAA'));
        }
        $anna = $this->person('telegram', '10', 'Анна');

        self::assertSame(t('link.too_many'), $this->links->redeem('ws', 'w1', null, $this->code($anna)));
        self::assertNull($this->members->findByMessengerAccount('ws', 'w1'));
    }

    public function testOwnMessengerAccountIsAlreadyLinked(): void {
        $anna = $this->person('telegram', '10', 'Анна');

        self::assertSame(t('link.already'), $this->links->redeem('telegram', '10', null, $this->code($anna)));
        self::assertSame([], $this->merge->merged);
    }

    public function testAnAgentOwnersCodeWaitsForTheCard(): void {
        $agentOwner = $this->members->ensureAgentOwner('telegram', '1', 'Владелец');

        $answer = $this->links->redeem('ws', 'w9', null, $this->code($agentOwner));

        self::assertSame(t('link.wait_owner'), $answer);
        self::assertNull($this->members->findByMessengerAccount('ws', 'w9'), 'nothing linked before the press');
        $card = array_values(array_filter($this->messenger->log, static fn(array $e): bool => $e[1] === 'owners'));
        self::assertCount(1, $card);

        $this->links->handleCallback(new IncomingCallback('telegram', 'cb', 'owners', '1', null, '5', AccountLinks::PREFIX . ':1:y', 'u1'));

        self::assertSame($agentOwner->id, $this->members->findByMessengerAccount('ws', 'w9')?->id);
        self::assertContains(['send', 'ws:w9', sprintf(t('link.linked'), 'WebSocket API')], $this->messenger->log);
        // the card says what was decided; the result itself comes once, as a message, not twice in one chat
        self::assertSame([t('link.card_approved')], $this->messenger->texts('edit'));
        $chats = array_map(static fn(array $e): string => $e[1], array_filter($this->messenger->log, static fn(array $e): bool => $e[0] === 'send' && $e[2] === sprintf(t('link.linked'), 'WebSocket API')));
        self::assertSame(array_values(array_unique($chats)), array_values($chats), 'once in each chat of the person');
    }

    public function testADeclinedCardBurnsTheCode(): void {
        $agentOwner = $this->members->ensureAgentOwner('telegram', '1', 'Владелец');
        $code = $this->code($agentOwner);
        $this->links->redeem('ws', 'w9', null, $code);

        $this->links->handleCallback(new IncomingCallback('telegram', 'cb', 'owners', '1', null, '5', AccountLinks::PREFIX . ':1:n', 'u1'));

        self::assertNull($this->members->findByMessengerAccount('ws', 'w9'));
        self::assertContains(['send', 'ws:w9', t('link.owner_declined')], $this->messenger->log);
        self::assertSame(t('link.bad_code'), $this->links->redeem('ws', 'w9', null, $code));
        $this->links->handleCallback(new IncomingCallback('telegram', 'cb2', 'owners', '1', null, '5', AccountLinks::PREFIX . ':1:y', 'u2'));
        self::assertNull($this->members->findByMessengerAccount('ws', 'w9'), 'a decided card is not pressed twice');
    }

    public function testTheAgentOwnerStays(): void {
        $agentOwner = $this->members->ensureAgentOwner('telegram', '1', 'Владелец');
        $anna = $this->person('ws', 'w1', 'Анна');

        $this->links->redeem('ws', 'w1', null, $this->code($agentOwner));
        $this->links->handleCallback(new IncomingCallback('telegram', 'cb', 'owners', '1', null, '5', AccountLinks::PREFIX . ':1:y', 'u1'));

        self::assertSame([[$anna->id, $agentOwner->id]], $this->merge->merged);
        self::assertTrue($this->members->find($agentOwner->id)?->isAgentOwner());
        self::assertSame(['telegram' => '1', 'ws' => 'w1'], $this->members->messengerAccounts($agentOwner->id));
    }

    public function testAnAgentOwnerAccountDoesNotTakeAnotherCode(): void {
        $this->members->ensureAgentOwner('telegram', '1', 'Владелец');
        $anna = $this->person('ws', 'w1', 'Анна');

        self::assertSame(t('link.owner_issues'), $this->links->redeem('telegram', '1', null, $this->code($anna)));
        self::assertSame([], $this->merge->merged);
        self::assertSame([], array_filter($this->messenger->log, static fn(array $e): bool => $e[1] === 'owners'), 'no card either');
    }

    public function testTheConfiguredAgentOwnerStays(): void {
        $links = $this->configured();
        $configured = $this->members->ensureAgentOwner('telegram', '1', 'Владелец');
        $second = $this->person('ws', 'w2', 'Второй владелец', Role::admin());

        $links->redeem('telegram', '1', null, $this->codeOf($links, $second));
        $links->handleCallback(new IncomingCallback('telegram', 'cb', 'owners', '1', null, '5', AccountLinks::PREFIX . ':1:y', 'u1'));

        self::assertSame([[$second->id, $configured->id]], $this->merge->merged, 'the owner from .env is never merged away');
    }

    public function testOfTwoConfiguredAgentOwnersTheFirstAccountStays(): void {
        HomeMessenger::usePrefixes(['ws' => 'ws:', 'slack' => 'slack:']);
        $links = new AccountLinks($this->members, $this->store, $this->merge, $this->messenger, 'owners', configured: new \OpenCCK\App\Service\AgentOwnerAccounts(['telegram' => '1', 'slack' => 'U1']));
        $telegram = $this->members->ensureAgentOwner('telegram', '1', 'Владелец');
        $slack = $this->members->ensureAgentOwner('slack', 'U1', 'Владелец в Slack');

        // the code is issued in Slack and entered in Telegram: the member of the first account still stays
        $links->redeem('telegram', '1', null, $this->codeOf($links, $slack));
        $links->handleCallback(new IncomingCallback('telegram', 'cb', 'owners', '1', null, '5', AccountLinks::PREFIX . ':1:y', 'u1'));

        self::assertSame([[$slack->id, $telegram->id]], $this->merge->merged);
        self::assertSame(['slack' => 'U1', 'telegram' => '1'], $this->members->messengerAccounts($telegram->id));
    }

    public function testOneAccountPerMessenger(): void {
        $anna = $this->person('telegram', '10', 'Анна');

        self::assertSame(sprintf(t('link.same_messenger'), 'Telegram', 'telegram'), $this->links->redeem('telegram', '11', null, $this->code($anna)));
        self::assertNull($this->members->findByMessengerAccount('telegram', '11'));
    }

    public function testTheConfiguredAccountIsNotUnlinked(): void {
        $links = $this->configured();
        $agentOwner = $this->members->ensureAgentOwner('telegram', '1', 'Владелец');
        $this->members->moveMessengerAccount('ws', 'w1', $agentOwner->id);

        self::assertSame(sprintf(t('link.unlink_config'), 'Telegram'), $links->unlink($agentOwner, 'telegram'));
        self::assertSame('1', $this->members->messengerAccounts($agentOwner->id)['telegram'] ?? null);
    }

    public function testARejectedAccountIsNotLinked(): void {
        $anna = $this->person('telegram', '10', 'Анна');
        $banned = $this->members->createVisitor('ws', 'w1', 'Чужой');
        $this->members->decideVisitor($banned->id, Role::reader(), MemberStatus::Rejected);

        self::assertSame(t('link.rejected'), $this->links->redeem('ws', 'w1', null, $this->code($anna)));
        self::assertSame([], $this->merge->merged);
    }

    public function testABurnedCodeDoesNotWork(): void {
        $anna = $this->person('telegram', '10', 'Анна');
        $code = $this->code($anna);

        $this->links->burn($code);

        self::assertSame(t('link.bad_code'), $this->links->redeem('ws', 'w1', null, $code));
    }

    private function configured(): AccountLinks {
        return new AccountLinks($this->members, $this->store, $this->merge, $this->messenger, 'owners', configured: new \OpenCCK\App\Service\AgentOwnerAccounts(['telegram' => '1']));
    }

    private function codeOf(AccountLinks $links, Member $sender): string {
        preg_match('/[' . AccountLinks::ALPHABET . ']{8}/', $links->issue($sender), $m);
        return $m[0] ?? '';
    }

    public function testAgentsAreNotLinked(): void {
        $agent = $this->members->createAgent('peer', Role::user());

        self::assertSame(t('link.agent'), $this->links->issue($agent));
        $anna = $this->person('telegram', '10', 'Анна');
        self::assertSame(t('link.agent'), $this->links->redeem('a2a', 'peer', null, $this->code($anna)));
    }

    public function testAFailedMergeChangesNothing(): void {
        $anna = $this->person('telegram', '10', 'Анна');
        $other = $this->person('ws', 'w1', 'Другая');
        $this->merge->fail = true;

        self::assertSame(t('link.failed'), $this->links->redeem('ws', 'w1', null, $this->code($anna)));
        self::assertSame($other->id, $this->members->findByMessengerAccount('ws', 'w1')?->id);
    }

    public function testTheLastMessengerAccountStays(): void {
        $anna = $this->person('telegram', '10', 'Анна');
        $this->links->redeem('ws', 'w1', null, $this->code($anna));

        self::assertSame(sprintf(t('link.unlink_none'), 'Slack'), $this->links->unlink($anna, 'slack'));
        self::assertSame(sprintf(t('link.unlinked'), 'WebSocket API'), $this->links->unlink($anna, 'WS'));
        self::assertSame(t('link.unlink_last'), $this->links->unlink($anna, 'telegram'));
        self::assertSame('unlink', $this->store->journal[1][1]);
    }

    public function testHigherRole(): void {
        self::assertSame('admin', AccountLinks::higher(Role::user(), Role::admin())->value);
        self::assertSame('user', AccountLinks::higher(Role::user(), Role::reader())->value);
    }
}
