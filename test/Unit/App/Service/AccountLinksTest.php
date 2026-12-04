<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Mercurius\Messenger\IncomingCallback;
use OpenCCK\App\Service\AccountLinks;
use OpenCCK\App\Service\HomeChannel;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeChannel;
use OpenCCK\Test\Support\InMemoryAccountLinkRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryPrincipalMerge;
use PHPUnit\Framework\TestCase;

use function Mercurius\I18n\t;

/**
 * spec: brief/participants.md#связь-учётных-записей
 */
final class AccountLinksTest extends TestCase {
    private InMemoryMemberRepository $members;
    private InMemoryAccountLinkRepository $store;
    private InMemoryPrincipalMerge $merge;
    private FakeChannel $channel;
    private AccountLinks $links;
    /** @var array<int, string> */
    private array $memory = [];

    protected function setUp(): void {
        HomeChannel::usePrefixes(['ws' => 'ws:']);
        $this->members = new InMemoryMemberRepository();
        $this->store = new InMemoryAccountLinkRepository();
        $this->merge = new InMemoryPrincipalMerge($this->members);
        $this->channel = new FakeChannel();
        $this->links = new AccountLinks(
            $this->members, $this->store, $this->merge, $this->channel, 'owners',
            fn(int $id): string => $this->memory[$id] ?? '',
            function (int $id, string $text): void {
                $this->memory[$id] = ($this->memory[$id] ?? '') . $text;
            },
        );
    }

    protected function tearDown(): void {
        HomeChannel::usePrefixes([]);
    }

    private function person(string $channel, string $id, string $name, ?Role $role = null): Member {
        $visitor = $this->members->createVisitor($channel, $id, $name);
        return $this->members->setRole($visitor->id, $role ?? Role::user(), MemberStatus::Active) ?? $visitor;
    }

    private function code(Member $who): string {
        $text = $this->links->issue($who);
        self::assertSame(1, preg_match('/[' . AccountLinks::ALPHABET . ']{8}/', $text, $m), $text);
        return $m[0] ?? '';
    }

    public function testACodeLinksANewIdentity(): void {
        $anna = $this->person('telegram', '10', 'Анна');

        $answer = $this->links->redeem('ws', 'w1', 'Анна', strtolower($this->code($anna)));

        self::assertSame(sprintf(t('link.linked'), 'WebSocket API'), $answer);
        self::assertSame(['telegram' => '10', 'ws' => 'w1'], $this->members->identities($anna->id));
        self::assertContains(['send', '10', $answer], $this->channel->log, 'told in the other messenger');
        self::assertSame('link', $this->store->journal[0][1]);
    }

    public function testACodeMergesAnotherParticipant(): void {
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
        self::assertNull($this->members->findByIdentity('ws', 'w1'));
    }

    public function testOwnIdentityIsAlreadyLinked(): void {
        $anna = $this->person('telegram', '10', 'Анна');

        self::assertSame(t('link.already'), $this->links->redeem('telegram', '10', null, $this->code($anna)));
        self::assertSame([], $this->merge->merged);
    }

    public function testAnOwnersCodeWaitsForTheCard(): void {
        $owner = $this->members->ensureOwner('telegram', '1', 'Владелец');

        $answer = $this->links->redeem('ws', 'w9', null, $this->code($owner));

        self::assertSame(t('link.wait_owner'), $answer);
        self::assertNull($this->members->findByIdentity('ws', 'w9'), 'nothing linked before the press');
        $card = array_values(array_filter($this->channel->log, static fn(array $e): bool => $e[1] === 'owners'));
        self::assertCount(1, $card);

        $this->links->handleCallback(new IncomingCallback('telegram', 'cb', 'owners', '1', null, '5', AccountLinks::PREFIX . ':1:y', 'u1'));

        self::assertSame($owner->id, $this->members->findByIdentity('ws', 'w9')?->id);
        self::assertContains(['send', 'ws:w9', sprintf(t('link.linked'), 'WebSocket API')], $this->channel->log);
    }

    public function testADeclinedCardBurnsTheCode(): void {
        $owner = $this->members->ensureOwner('telegram', '1', 'Владелец');
        $code = $this->code($owner);
        $this->links->redeem('ws', 'w9', null, $code);

        $this->links->handleCallback(new IncomingCallback('telegram', 'cb', 'owners', '1', null, '5', AccountLinks::PREFIX . ':1:n', 'u1'));

        self::assertNull($this->members->findByIdentity('ws', 'w9'));
        self::assertContains(['send', 'ws:w9', t('link.owner_declined')], $this->channel->log);
        self::assertSame(t('link.bad_code'), $this->links->redeem('ws', 'w9', null, $code));
        $this->links->handleCallback(new IncomingCallback('telegram', 'cb2', 'owners', '1', null, '5', AccountLinks::PREFIX . ':1:y', 'u2'));
        self::assertNull($this->members->findByIdentity('ws', 'w9'), 'a decided card is not pressed twice');
    }

    public function testTheOwnerStays(): void {
        $owner = $this->members->ensureOwner('telegram', '1', 'Владелец');
        $anna = $this->person('ws', 'w1', 'Анна');

        $this->links->redeem('telegram', '1', null, $this->code($anna));
        $this->links->handleCallback(new IncomingCallback('telegram', 'cb', 'owners', '1', null, '5', AccountLinks::PREFIX . ':1:y', 'u1'));

        self::assertSame([[$anna->id, $owner->id]], $this->merge->merged);
        self::assertTrue($this->members->find($owner->id)?->isOwner());
        self::assertSame(['telegram' => '1', 'ws' => 'w1'], $this->members->identities($owner->id));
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
        self::assertSame($other->id, $this->members->findByIdentity('ws', 'w1')?->id);
    }

    public function testTheLastIdentityStays(): void {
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
