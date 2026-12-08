<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\IncomingMessage;
use OpenCCK\App\Service\VisitorService;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryMemberRepository;

/**
 * In a big group the owner gets one card of visitors instead of a card per visitor: the first visitors of a group
 * get their own cards, the next ones are gathered on one card that is edited, with buttons for all of them at once.
 */
final class VisitorGroupSummaryTest extends AsyncTestCase {
    private InMemoryMemberRepository $members;
    private FakeMessenger $messenger;
    private VisitorService $visitors;

    protected function setUp(): void {
        parent::setUp();
        $this->members = new InMemoryMemberRepository();
        $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->messenger = new FakeMessenger(4096);
        $this->visitors = new VisitorService($this->members, $this->messenger, '42', retryDelays: []);
    }

    private function visitor(string $id, string $name, string $chat = '-100500'): void {
        $this->visitors->admit(new IncomingMessage('telegram', $chat, $id, null, $name, 'всем привет', '1' . $id, null, false, new DateTimeImmutable(), 'u' . $id), 'Клуб', $chat);
    }

    public function testVisitorsAfterTheFirstOnesShareOneEditedCard(): void {
        foreach (['101' => 'Аня', '102' => 'Боря', '103' => 'Вера', '104' => 'Гоша', '105' => 'Дина'] as $id => $name) {
            $this->visitor((string) $id, $name);
        }

        $sent = $this->messenger->texts('send');
        self::assertCount(VisitorService::GROUP_SINGLE_CARDS + 1, $sent, 'two own cards and one summary');
        $summary = (array_slice($this->messenger->log, -1)[0] ?? ["", "", ""]);
        self::assertSame('edit', $summary[0], 'the summary is edited, not sent again');
        self::assertStringContainsString('Вера', $summary[2]);
        self::assertStringContainsString('Дина', $summary[2]);
        self::assertStringContainsString('3', $summary[2]);
        $buttons = $this->messenger->buttons[$summary[1]];
        $data = array_map(static fn($b) => $b->data, array_merge(...$buttons));
        self::assertSame(['pv:g1:t', 'pv:g1:r'], $data);
    }

    public function testOneButtonDecidesEveryoneOnTheSummary(): void {
        foreach (['101', '102', '103', '104'] as $id) {
            $this->visitor($id, 'Гость ' . $id);
        }
        $summaryId = (array_slice($this->messenger->log, -1)[0] ?? ["", "", ""])[1];

        $this->visitors->handleCallback(new IncomingCallback('telegram', 'cb', '42', '42', 'Owner', $summaryId, 'pv:g1:t', 'u1'));

        $third = $this->members->findByMessengerAccount('telegram', '103');
        $fourth = $this->members->findByMessengerAccount('telegram', '104');
        $first = $this->members->findByMessengerAccount('telegram', '101');
        self::assertNotNull($third);
        self::assertSame(MemberStatus::Active, $third->status);
        self::assertSame(Role::reader(), $third->role);
        self::assertSame(MemberStatus::Active, $fourth?->status);
        self::assertSame(MemberStatus::Pending, $first?->status, 'a visitor with an own card waits for that card');
        self::assertSame([], $this->messenger->buttons[$summaryId], 'the decided summary has no buttons left');
    }

    public function testAnotherGroupHasItsOwnCount(): void {
        $this->visitor('101', 'Аня');
        $this->visitor('102', 'Боря');
        $this->visitor('201', 'Женя', '-100600');

        self::assertCount(3, $this->messenger->texts('send'), 'the first visitor of another group gets an own card');
        self::assertSame([], $this->messenger->texts('edit'));
    }

    public function testAnOldSummaryButtonAnswersThatItIsGone(): void {
        $this->visitors->handleCallback(new IncomingCallback('telegram', 'cb', '42', '42', 'Owner', '9', 'pv:g7:r', 'u1'));

        self::assertNotSame([], $this->messenger->answers);
    }
}
