<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Domain\Agent\ChangeNotice;
use OpenCCK\Domain\Repository\ChangeNoticeRepository;

/** The same checks for the in-memory and the PostgreSQL store. */
abstract class ChangeNoticeStoreContract extends AsyncTestCase {
    protected ChangeNoticeRepository $notices;
    protected int $memberId = 1;
    protected int $conversationId = 1;

    public function testANoticeIsKeptByKindAndReplaced(): void {
        self::assertNull($this->notices->find($this->conversationId, $this->memberId, ChangeNotice::SKILLS));
        $this->notices->save($this->conversationId, $this->memberId, new ChangeNotice(ChangeNotice::MACHINES, ['#2' => 'ab «ноут»', '#1' => 'cd x'], 7));
        $this->notices->save($this->conversationId, $this->memberId, new ChangeNotice(ChangeNotice::SKILLS, ['a' => '1'], 7));
        $this->notices->save($this->conversationId, $this->memberId, new ChangeNotice(ChangeNotice::SKILLS, [], 9));
        $machines = $this->notices->find($this->conversationId, $this->memberId, ChangeNotice::MACHINES);
        self::assertEqualsCanonicalizing(['#1' => 'cd x', '#2' => 'ab «ноут»'], $machines?->told);
        $skills = $this->notices->find($this->conversationId, $this->memberId, ChangeNotice::SKILLS);
        self::assertSame([[], 9], [$skills?->told, $skills?->messageId]);
        self::assertNull($this->notices->find($this->conversationId + 1, $this->memberId, ChangeNotice::SKILLS));
    }
}
